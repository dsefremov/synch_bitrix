<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Tests\Unit;

use Dsefremov\Tasksync\Entity\Checklist\ChecklistHandler;
use Dsefremov\Tasksync\Entity\Checklist\ChecklistRevisionWatch;
use Dsefremov\Tasksync\Entity\Task\TaskHandler;
use Dsefremov\Tasksync\Tests\Support\Pair;
use Dsefremov\Tasksync\Tests\Support\TestNode;
use PHPUnit\Framework\TestCase;

/** #23: чек-листы (ADR-001) — быстрый путь по событиям пунктов, удаления — сверкой по активности задачи */
final class ChecklistSyncTest extends TestCase
{
    private Pair $p;
    private int $taskA;
    private int $taskB;

    protected function setUp(): void
    {
        $this->p = new Pair();
        $this->taskA = $this->p->a->tasks->add(['TITLE' => 'с чек-листом', 'CREATED_BY' => 1, 'RESPONSIBLE_ID' => 1]);
        $this->p->sync();
        $this->taskB = (int) $this->p->b->localIdOf($this->p->a->guidOf($this->taskA, TaskHandler::TYPE));
    }

    public function testTreeIsCopiedWithTitlesMarksAndOrder(): void
    {
        $a = $this->p->a->checklists;
        $root = $a->add($this->taskA, 0, self::item('Чек-лист 1', sort: 0));
        $a->add($this->taskA, $root, self::item('купить', sort: 1));
        $done = $a->add($this->taskA, $root, self::item('позвонить', sort: 2, important: true));
        $a->update($done, ['IS_COMPLETE' => true]);
        $this->p->sync();

        self::assertSame([
            ['Чек-лист 1', null, false, false, 0],
            ['купить', 'Чек-лист 1', false, false, 1],
            ['позвонить', 'Чек-лист 1', true, true, 2],
        ], self::tree($this->p->b, $this->taskB));
        self::assertSame(self::tree($this->p->a, $this->taskA), self::tree($this->p->b, $this->taskB));
    }

    public function testEditOnOtherSideComesBackWithoutLoopAndIdsStayStable(): void
    {
        $root = $this->p->a->checklists->add($this->taskA, 0, self::item('Чек-лист', sort: 0));
        $item = $this->p->a->checklists->add($this->taskA, $root, self::item('пункт', sort: 1));
        $this->p->sync();
        $itemB = (int) $this->p->b->localIdOf($this->p->a->guidOf($item, ChecklistHandler::TYPE));

        $this->p->advance(5);
        $this->p->b->checklists->update($itemB, ['TITLE' => 'пункт (B)', 'IS_COMPLETE' => true]);
        $this->p->sync();
        self::assertSame('пункт (B)', $this->p->a->checklists->get($item)['TITLE'] ?? null);
        self::assertTrue($this->p->a->checklists->rows[$item]['IS_COMPLETE']);
        self::assertSame($itemB, $this->p->b->localIdOf($this->p->a->guidOf($item, ChecklistHandler::TYPE)), 'ID пункта прежний');
        $calls = $this->p->toB->calls + $this->p->toA->calls;
        $this->p->sync();
        self::assertSame($calls, $this->p->toB->calls + $this->p->toA->calls, 'без петли');
        self::assertCount(2, $this->p->a->checklists->rows, 'без дублей');
        self::assertCount(2, $this->p->b->checklists->rows);
    }

    public function testDeleteWithoutEventIsFoundByActivityReconcile(): void
    {
        $root = $this->p->a->checklists->add($this->taskA, 0, self::item('Чек-лист', sort: 0));
        $keep = $this->p->a->checklists->add($this->taskA, $root, self::item('оставить', sort: 1));
        $drop = $this->p->a->checklists->add($this->taskA, $root, self::item('удалить', sort: 2));
        $this->p->sync();
        $dropGuid = $this->p->a->guidOf($drop, ChecklistHandler::TYPE);
        $dropB = (int) $this->p->b->localIdOf($dropGuid);

        $this->p->advance(5);
        $this->p->a->checklists->delete($drop); // нет события пункта — только ACTIVITY_DATE задачи
        $this->p->sync();
        self::assertNull($this->p->b->checklists->get($dropB), 'удаление дошло');
        self::assertNotNull($this->p->b->checklists->get((int) $this->p->b->localIdOf($this->p->a->guidOf($keep, ChecklistHandler::TYPE))));
        self::assertTrue((bool) $this->p->b->node->registry->findByGuid($dropGuid)?->isDeleted());

        // удаление всего чек-листа уносит вложенные пункты
        $this->p->advance(5);
        $this->p->a->checklists->delete($root);
        $this->p->sync();
        self::assertSame([], $this->p->b->checklists->rows);
        self::assertSame([], $this->p->b->node->signalLog->recent(10, 'outbox_dead'));
        self::assertSame([], $this->p->a->node->signalLog->recent(10, 'outbox_dead'));
    }

    public function testDeleteWithoutActivityIsFoundByChecklistRevisionWatch(): void
    {
        $root = $this->p->a->checklists->add($this->taskA, 0, self::item('Чек-лист', sort: 0));
        $drop = $this->p->a->checklists->add($this->taskA, $root, self::item('удалить', sort: 1));
        $this->p->sync();
        $dropB = (int) $this->p->b->localIdOf($this->p->a->guidOf($drop, ChecklistHandler::TYPE));
        $revisions = [];
        $watch = new ChecklistRevisionWatch($this->p->a->node, $this->p->a->checklistReconciler, static function () use (&$revisions): array {
            return $revisions;
        });
        self::assertSame(0, $watch->tick(), 'ревизий нет — сверять нечего');

        // ядро 26.1100: карточка V2 сохраняет список без пункта — ни события пункта, ни ACTIVITY_DATE, только ревизия
        $this->p->advance(5);
        $this->p->a->checklists->silentDelete($drop);
        $revisions = [$this->taskA => 1, 999999 => 3]; // 999999 — задача вне синхронизации: пропускается
        self::assertSame(1, $watch->tick(), 'первая ревизия задачи — сверка');
        $this->p->sync();
        self::assertNull($this->p->b->checklists->get($dropB), 'удаление дошло');
        self::assertSame(0, $watch->tick(), 'ревизия не менялась — без повторной сверки');

        $revisions[$this->taskA] = 2;
        self::assertSame(1, $watch->tick());
        self::assertSame(2, $this->p->a->node->cursors->get(ChecklistRevisionWatch::CURSOR_PREFIX . $this->taskA));
        self::assertSame(0, $this->p->a->node->cursors->get(ChecklistRevisionWatch::CURSOR_PREFIX . '999999'));
    }

    public function testNightlyReconcileCatchesSilentEdit(): void
    {
        $root = $this->p->a->checklists->add($this->taskA, 0, self::item('Чек-лист', sort: 0));
        $this->p->sync();
        $this->p->a->checklists->silentUpdate($root, 'переименован напрямую');
        $this->p->sync();
        self::assertSame(['Чек-лист'], array_column($this->p->b->checklists->rows, 'TITLE'), 'без события не замечено');

        $this->p->a->checklistReconciler->reconcile($this->taskA); // ночная сверка
        $this->p->sync();
        self::assertSame(['переименован напрямую'], array_column($this->p->b->checklists->rows, 'TITLE'));
    }

    public function testItemForTaskDeletedOnReceiverIsSkippedAsDeleteWins(): void
    {
        $this->p->a->checklists->add($this->taskA, 0, self::item('Чек-лист', sort: 0));
        $this->p->advance(1);
        $this->p->b->tasks->delete($this->taskB); // B удалил задачу, пока A добавлял чек-лист
        $this->p->sync();

        self::assertSame([], $this->p->b->checklists->rows);
        self::assertSame([], $this->p->a->node->db->fetchAll("SELECT ID FROM b_tasksync_outbox WHERE STATUS IN ('failed', 'dead', 'waiting_dep')"));
        self::assertNull($this->p->a->tasks->get($this->taskA), 'удаление задачи дошло до A');
    }

    /** Ревью этапа 3, п. 5: перенос пункта в другой чек-лист v1 не переносит, но и не молчит */
    public function testParentChangeIsDetectedBySignalNotSilentDivergence(): void
    {
        $a = $this->p->a->checklists;
        $root1 = $a->add($this->taskA, 0, self::item('Чек-лист 1', sort: 0));
        $root2 = $a->add($this->taskA, 0, self::item('Чек-лист 2', sort: 1));
        $item = $a->add($this->taskA, $root1, self::item('пункт', sort: 2));
        $this->p->sync();
        $itemB = (int) $this->p->b->localIdOf($this->p->a->guidOf($item, ChecklistHandler::TYPE));

        $this->p->advance(5);
        $a->move($item, $root2); // сохранение карточки: только активность задачи → сверка
        $this->p->sync();

        $onA = $this->p->a->node->signalLog->recent(10, ChecklistHandler::SIGNAL_PARENT_CHANGED);
        self::assertCount(1, $onA, 'сверка на источнике заметила смену родителя');
        self::assertStringContainsString('«пункт»', $onA[0]['message']);
        self::assertStringContainsString('Ограничения v1', $onA[0]['message']);
        $onB = $this->p->b->node->signalLog->recent(10, ChecklistHandler::SIGNAL_PARENT_CHANGED);
        self::assertCount(1, $onB, 'получатель тоже сообщает, а не расходится молча');
        self::assertSame('Чек-лист 1', $this->p->b->checklists->rows[$this->p->b->checklists->rows[$itemB]['PARENT_ID']]['TITLE'], 'v1: родитель на B прежний');

        // повторные сверки и правки того же пункта не плодят сигналы и не зацикливаются
        $this->p->a->checklistReconciler->reconcile($this->taskA);
        $this->p->advance(5);
        $a->update($item, ['TITLE' => 'пункт (правка)']);
        $this->p->sync();
        self::assertSame('пункт (правка)', $this->p->b->checklists->rows[$itemB]['TITLE'], 'прочие поля синхронизируются');
        self::assertCount(1, $this->p->a->node->signalLog->recent(10, ChecklistHandler::SIGNAL_PARENT_CHANGED));
        self::assertCount(1, $this->p->b->node->signalLog->recent(10, ChecklistHandler::SIGNAL_PARENT_CHANGED));
        $calls = $this->p->toA->calls + $this->p->toB->calls;
        $this->p->sync();
        self::assertSame($calls, $this->p->toA->calls + $this->p->toB->calls, 'без петли');
    }

    /** @return array{TITLE: string, IS_COMPLETE: bool, IS_IMPORTANT: bool, SORT_INDEX: int} */
    private static function item(string $title, int $sort, bool $important = false): array
    {
        return ['TITLE' => $title, 'IS_COMPLETE' => false, 'IS_IMPORTANT' => $important, 'SORT_INDEX' => $sort];
    }

    /** @return list<array{0: string, 1: string|null, 2: bool, 3: bool, 4: int}> */
    private static function tree(TestNode $node, int $taskId): array
    {
        $out = [];
        foreach ($node->checklists->items($taskId) as $id) {
            $row = $node->checklists->rows[$id];
            $parent = $row['PARENT_ID'] > 0 ? $node->checklists->rows[$row['PARENT_ID']]['TITLE'] : null;
            $out[] = [$row['TITLE'], $parent, $row['IS_COMPLETE'], $row['IS_IMPORTANT'], $row['SORT_INDEX']];
        }

        return $out;
    }
}
