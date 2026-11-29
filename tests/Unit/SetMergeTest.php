<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Tests\Unit;

use Dsefremov\Tasksync\Clock\Hlc;
use Dsefremov\Tasksync\Guid\Uuid;
use Dsefremov\Tasksync\Sync\SetMerge;
use Dsefremov\Tasksync\Tests\Support\Pair;
use PHPUnit\Framework\TestCase;

/** Поля-множества сливаются по «добавить»/«убрать», а не LWW всего списка (ARCH.md 3.3, ADR-015) */
final class SetMergeTest extends TestCase
{
    public function testConcurrentAddsOnBothSidesAreBothKept(): void
    {
        $p = new Pair();
        $idA = $p->a->notes->add('Теги', '', ['infra']);
        $p->sync();
        $idB = (int) $p->b->localIdOf($p->a->guidOf($idA));

        $p->advance(5);
        $p->a->notes->update($idA, ['TAGS' => ['infra', 'срочно']]);
        $p->timeB->advanceSeconds(2); // правка B позже: при LWW списка «срочно» потерялось бы
        $p->b->notes->update($idB, ['TAGS' => ['infra', 'q4']]);
        $p->sync();

        $expected = ['infra', 'q4', 'срочно'];
        self::assertSame($expected, $this->sorted($p->a->notes->get($idA)['TAGS'] ?? []));
        self::assertSame($expected, $this->sorted($p->b->notes->get($idB)['TAGS'] ?? []));
        self::assertSame([], array_column($p->b->node->conflicts->forGuid($p->a->guidOf($idA)), 'field'), 'разные элементы — не конфликт');
    }

    public function testRemoveOnOneSideAndAddOnOtherMerge(): void
    {
        $p = new Pair();
        $idA = $p->a->notes->add('Теги', '', ['a', 'b']);
        $p->sync();
        $idB = (int) $p->b->localIdOf($p->a->guidOf($idA));

        $p->advance(5);
        $p->a->notes->update($idA, ['TAGS' => ['b']]);          // A убрал «a»
        $p->timeB->advanceSeconds(1);
        $p->b->notes->update($idB, ['TAGS' => ['a', 'b', 'c']]); // B добавил «c», про «a» не знает
        $p->sync();

        self::assertSame(['b', 'c'], $this->sorted($p->a->notes->get($idA)['TAGS'] ?? []));
        self::assertSame(['b', 'c'], $this->sorted($p->b->notes->get($idB)['TAGS'] ?? []), 'убранное A не вернулось');
        $guid = $p->a->guidOf($idA);
        self::assertSame([], array_merge($p->a->node->conflicts->forGuid($guid), $p->b->node->conflicts->forGuid($guid)), 'уже известное состояние элемента — не конфликт');
    }

    public function testKnownOldStateOfElementIsNotAConflict(): void
    {
        $p = new Pair();
        $idA = $p->a->notes->add('Теги', '', ['infra', 'q4']);
        $p->sync();
        $guid = $p->a->guidOf($idA);
        $idB = (int) $p->b->localIdOf($guid);

        $p->advance(5);
        $p->a->notes->update($idA, ['TAGS' => ['infra', 'q4', 'срочно']]); // A: +срочно (infra@t0 едет в конверте)
        $p->b->notes->update($idB, ['TAGS' => ['q4']]);                     // B: −infra, ещё не доставлено
        $p->sync();

        self::assertSame(['q4', 'срочно'], $this->sorted($p->a->notes->get($idA)['TAGS'] ?? []));
        self::assertSame(['q4', 'срочно'], $this->sorted($p->b->notes->get($idB)['TAGS'] ?? []));
        self::assertSame([], array_merge($p->a->node->conflicts->forGuid($guid), $p->b->node->conflicts->forGuid($guid)), 'infra@t0 B уже видел — не параллельная правка');
    }

    public function testOppositeOpsOnSameElementLatestWinsAndLogged(): void
    {
        $p = new Pair();
        $idA = $p->a->notes->add('Теги', '', ['x']);
        $p->sync();
        $guid = $p->a->guidOf($idA);
        $idB = (int) $p->b->localIdOf($guid);

        $p->advance(5);
        $p->a->notes->update($idA, ['TAGS' => []]);   // A убрал x
        $p->timeB->advanceSeconds(2);
        $p->b->notes->update($idB, ['TAGS' => []]);   // B тоже убрал… и вернул позже
        $p->timeB->advanceSeconds(1);
        $p->b->notes->update($idB, ['TAGS' => ['x']]);
        $p->sync();

        self::assertSame(['x'], $p->a->notes->get($idA)['TAGS'] ?? null, 'позднейшее «добавить» B победило');
        self::assertSame(['x'], $p->b->notes->get($idB)['TAGS'] ?? null);
        $rules = array_column(array_merge($p->a->node->conflicts->forGuid($guid), $p->b->node->conflicts->forGuid($guid)), 'rule');
        self::assertContains('set_element', $rules);
    }

    public function testSetSyncDoesNotEcho(): void
    {
        $p = new Pair();
        $idA = $p->a->notes->add('Эхо множеств', '', ['q', 'w']);
        $p->sync();
        self::assertSame([], $p->b->outboxStats());
        $p->advance(3);
        $p->a->notes->update($idA, ['TAGS' => ['w']]);
        $p->sync();
        self::assertSame([], $p->b->outboxStats(), 'применение множества на B не породило отправку');
        self::assertSame(['sent' => 2], $p->a->outboxStats());
    }

    public function testPlainListFromOldPeerIsReadAsPresentAndRestRemoved(): void
    {
        $p = new Pair();
        $node = $p->b->node;
        $guid = Uuid::v4();
        $conflicts = 0;
        $t1 = new Hlc(1000000, 0, 'b24a');
        $t2 = new Hlc(2000000, 0, 'b24a');
        self::assertSame(['a', 'b'], $this->sorted(SetMerge::merge($node, $guid, 'stub_note', 'TAGS', ['b', 'a'], $t1, null, false, $conflicts)));
        self::assertSame(['b', 'c'], $this->sorted(SetMerge::merge($node, $guid, 'stub_note', 'TAGS', ['c', 'b'], $t2, ['a', 'b'], false, $conflicts)));
        self::assertSame(['b', 'c'], $this->sorted(SetMerge::merge($node, $guid, 'stub_note', 'TAGS', [], $t2, ['b', 'c'], false, $conflicts)), 'пустой список ничего не убирает');
        self::assertSame(['b', 'c'], $this->sorted(SetMerge::merge($node, $guid, 'stub_note', 'TAGS', ['a'], $t1, ['b', 'c'], false, $conflicts)), 'старая метка не возвращает убранное');
        self::assertSame(0, $conflicts);
    }

    /**
     * @param array<mixed> $list
     *
     * @return list<mixed>
     */
    private function sorted(array $list): array
    {
        $list = array_values($list);
        sort($list);

        return $list;
    }
}
