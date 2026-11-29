<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Tests\Unit;

use Dsefremov\Tasksync\Entity\Group\GroupHandler;
use Dsefremov\Tasksync\Entity\Task\TaskHandler;
use Dsefremov\Tasksync\Entity\User\UserHandler;
use Dsefremov\Tasksync\Tests\Support\Pair;
use PHPUnit\Framework\TestCase;

/** Участники и видимость рабочих групп (ADR-033) */
final class GroupSyncTest extends TestCase
{
    public function testPrivateGroupArrivesWithMembersAndRolesByGuid(): void
    {
        $p = new Pair();
        $owner = $p->a->users->add('owner', 'owner@corp.test');
        $mod = $p->a->users->add('mod', 'mod@corp.test');
        $mem = $p->a->users->add('mem', 'mem@corp.test');
        $g = $p->a->groups->create(['NAME' => 'Закрытая', 'DESCRIPTION' => '', 'OWNER_ID' => $owner, 'VISIBLE' => false, 'OPENED' => false]);
        $p->a->groups->roles[$g] = [$mod => 'E', $mem => 'K', $owner => 'E'];
        $t = $p->a->tasks->add(['TITLE' => 'секрет', 'CREATED_BY' => $owner, 'RESPONSIBLE_ID' => $owner, 'GROUP_ID' => $g]);
        $p->sync();

        $gB = $this->groupOnB($p, $g);
        self::assertSame($gB, $p->b->tasks->get((int) $p->b->localIdOf($p->a->guidOf($t, TaskHandler::TYPE)))['GROUP_ID'] ?? null);
        self::assertFalse($p->b->groups->rows[$gB]['VISIBLE']);
        self::assertFalse($p->b->groups->rows[$gB]['OPENED']);
        self::assertSame($this->userOnB($p, $owner), $p->b->groups->rows[$gB]['OWNER_ID']);
        self::assertSame(['MODERATORS' => [$this->userOnB($p, $mod)], 'MEMBERS' => [$this->userOnB($p, $mem)]], $p->b->groups->members($gB), 'владелец — не в списках; роли по GUID');
        self::assertSame([], $p->b->outboxStats(), 'применение не породило отправку');
    }

    public function testMembersAddRemoveRoleBothWaysMergeLikeSets(): void
    {
        $p = new Pair();
        [$g, $gB, $u] = $this->groupWithUsers($p);
        // A: u2 модератор (смена роли), u3 убран; B параллельно: u4 добавлен
        $p->advance(5);
        $p->a->groups->setRole($g, $u[2], 'E');
        $p->a->groups->setRole($g, $u[3], null);
        $p->b->groups->setRole($gB, $this->userOnB($p, $u[4]), 'K');
        $p->sync();

        $want = ['MODERATORS' => [$u[2]], 'MEMBERS' => [$u[1], $u[4]]];
        self::assertSame($want, $p->a->groups->members($g));
        self::assertSame($this->onB($p, $want), $p->b->groups->members($gB), 'разные элементы — не конфликт, слились');
        self::assertSame([], $p->a->node->conflicts->forGuid($p->a->guidOf($g, GroupHandler::TYPE)));

        // B: u2 обратно участник, u1 убран
        $p->advance(5);
        $p->b->groups->setRole($gB, $this->userOnB($p, $u[2]), 'K');
        $p->b->groups->setRole($gB, $this->userOnB($p, $u[1]), null);
        $p->sync();
        self::assertSame(['MODERATORS' => [], 'MEMBERS' => [$u[2], $u[4]]], $p->a->groups->members($g));
        self::assertSame($this->onB($p, ['MODERATORS' => [], 'MEMBERS' => [$u[2], $u[4]]]), $p->b->groups->members($gB));
        self::assertSame([], array_diff(array_keys($p->a->outboxStats() + $p->b->outboxStats()), ['sent']), 'без failed/dead');
    }

    public function testVisibleAndOpenedChangesSyncBothWays(): void
    {
        $p = new Pair();
        [$g, $gB] = $this->groupWithUsers($p);
        $p->advance(5);
        $p->b->groups->update($gB, ['VISIBLE' => true]);
        $p->sync();
        self::assertTrue($p->a->groups->rows[$g]['VISIBLE']);
        $p->advance(5);
        $p->a->groups->update($g, ['OPENED' => true, 'DESCRIPTION' => 'теперь открыта']);
        $p->sync();
        self::assertTrue($p->b->groups->rows[$gB]['OPENED']);
        self::assertTrue($p->b->groups->rows[$gB]['VISIBLE']);
        self::assertSame('теперь открыта', $p->b->groups->rows[$gB]['DESCRIPTION']);
    }

    public function testMatchedGroupKeepsOwnFieldsAndMembersUnite(): void
    {
        $p = new Pair();
        $x = $p->a->users->add('x', 'x@corp.test');
        $yB = $p->b->users->add('y', 'y@corp.test');
        $g = $p->a->groups->create(['NAME' => 'Общая', 'DESCRIPTION' => 'с A', 'OWNER_ID' => 1, 'VISIBLE' => false, 'OPENED' => false]);
        $p->a->groups->roles[$g] = [$x => 'K'];
        $gB = $p->b->groups->create(['NAME' => 'Общая', 'DESCRIPTION' => 'с B', 'OWNER_ID' => 1, 'VISIBLE' => true, 'OPENED' => true]);
        $p->b->groups->roles[$gB] = [$yB => 'K'];
        $p->a->tasks->add(['TITLE' => 'в общей', 'CREATED_BY' => 1, 'RESPONSIBLE_ID' => 1, 'GROUP_ID' => $g]);
        $p->sync();

        self::assertSame('с B', $p->b->groups->rows[$gB]['DESCRIPTION'], 'найденная группа при первой встрече не меняется');
        self::assertTrue($p->b->groups->rows[$gB]['VISIBLE']);
        $xB = $this->userOnB($p, $x);
        self::assertSame(['MODERATORS' => [], 'MEMBERS' => [$yB, $xB]], $p->b->groups->members($gB), 'участники — объединением');
        // первая правка на B уносит её участников на A, но не затирает поля A
        $p->advance(5);
        $p->b->groups->setRole($gB, $yB, 'E');
        $p->sync();
        self::assertSame('с A', $p->a->groups->rows[$g]['DESCRIPTION']);
        $yA = (int) $p->a->localIdOf($p->b->guidOf($yB, UserHandler::TYPE));
        self::assertSame(['MODERATORS' => [$yA], 'MEMBERS' => [$x]], $p->a->groups->members($g));
    }

    /** @return array{0: int, 1: int, 2: array<int, int>} группа на A и B, пользователи A u1..u4 (u1, u3 — участники) */
    private function groupWithUsers(Pair $p): array
    {
        $u = [];
        foreach ([1, 2, 3, 4] as $i) {
            $u[$i] = $p->a->users->add('u' . $i, 'u' . $i . '@corp.test');
        }
        $g = $p->a->groups->create(['NAME' => 'Закрытая', 'DESCRIPTION' => '', 'OWNER_ID' => 1, 'VISIBLE' => false, 'OPENED' => false]);
        $p->a->groups->roles[$g] = [$u[1] => 'K', $u[2] => 'K', $u[3] => 'K'];
        // u4 известен B (наблюдатель другой задачи)
        $p->a->tasks->add(['TITLE' => 'в группе', 'CREATED_BY' => 1, 'RESPONSIBLE_ID' => 1, 'GROUP_ID' => $g, 'AUDITORS' => [$u[4]]]);
        $p->sync();

        return [$g, $this->groupOnB($p, $g), $u];
    }

    private function groupOnB(Pair $p, int $g): int
    {
        return (int) $p->b->localIdOf($p->a->guidOf($g, GroupHandler::TYPE));
    }

    private function userOnB(Pair $p, int $user): int
    {
        return (int) $p->b->localIdOf($p->a->guidOf($user, UserHandler::TYPE));
    }

    /**
     * @param array{MODERATORS: list<int>, MEMBERS: list<int>} $m
     *
     * @return array{MODERATORS: list<int>, MEMBERS: list<int>}
     */
    private function onB(Pair $p, array $m): array
    {
        return ['MODERATORS' => $this->idsOnB($p, $m['MODERATORS']), 'MEMBERS' => $this->idsOnB($p, $m['MEMBERS'])];
    }

    /**
     * @param list<int> $ids
     *
     * @return list<int>
     */
    private function idsOnB(Pair $p, array $ids): array
    {
        $out = [];
        foreach ($ids as $id) {
            $out[] = $this->userOnB($p, $id);
        }
        sort($out);

        return $out;
    }
}
