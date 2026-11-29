<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Tests\Unit;

use Dsefremov\Tasksync\Entity\Stub\NoteHandler;
use Dsefremov\Tasksync\Observe\SqlSignalLog;
use Dsefremov\Tasksync\Queue\Backoff;
use Dsefremov\Tasksync\Queue\SqlDirtyList;
use Dsefremov\Tasksync\Sync\Reconcile;
use Dsefremov\Tasksync\Tests\Support\Pair;
use PHPUnit\Framework\TestCase;

final class ReconcileTest extends TestCase
{
    public function testDivergenceBypassingEventsIsFoundAndFixedThroughDirtyQueue(): void
    {
        $p = new Pair();
        $n1 = $p->a->notes->add('общая 1');
        $n2 = $p->a->notes->add('общая 2');
        $p->sync();
        $g1 = (string) $p->a->guidOf($n1);
        // правка в обход события (прямая запись в таблицу), события нет — поток её не увидит
        $p->b->db->execute('UPDATE b_tasksync_stub_note SET TITLE = ? WHERE ID = ?', ['правка B в обход события', (int) $p->b->localIdOf($g1)]);
        $p->advance(5);

        $dry = (new Reconcile($p->a->node, $p->toB))->run(dryRun: true);
        self::assertTrue($dry['dry_run']);
        self::assertSame(1, $dry['types'][NoteHandler::TYPE]['update']);
        self::assertSame(1, $dry['totals']['differ']);
        self::assertSame([], $p->a->node->dirty->all(), 'dry-run ничего не ставит');
        self::assertSame([], $p->b->node->dirty->all());

        $report = (new Reconcile($p->a->node, $p->toB))->run();
        self::assertFalse($report['dry_run']);
        self::assertSame([SqlDirtyList::REASON_RECONCILE], array_column($p->a->node->dirty->all(), 'reason'), 'расхождение — в «грязные», догонка обычным путём');
        self::assertSame([SqlDirtyList::REASON_REQUESTED], array_column($p->b->node->dirty->all(), 'reason'), 'пир тоже шлёт своё состояние (различаются — шлют обе стороны)');
        for ($i = 0; $i < 3; ++$i) {
            $p->advance(61);
            $p->sync();
        }
        self::assertSame($p->a->notes->get($n1)['TITLE'] ?? null, $p->b->notes->get((int) $p->b->localIdOf($g1))['TITLE'] ?? null, 'выровнено по LWW');
        self::assertSame(0, (new Reconcile($p->a->node, $p->toB))->run()['totals']['differ'], 'после догонки корзины совпали');
        self::assertSame([], $p->a->node->dirty->all());
        self::assertNotNull($p->b->localIdOf((string) $p->a->guidOf($n2)));
        $runs = $p->a->node->db->fetchAll('SELECT KIND, DRY_RUN, STATUS, DIFFER FROM b_tasksync_run ORDER BY ID');
        self::assertSame([['reconcile', 1, 'done', 1], ['reconcile', 0, 'done', 1], ['reconcile', 0, 'done', 0]], array_map(static fn(array $r): array => [$r['KIND'], (int) $r['DRY_RUN'], $r['STATUS'], (int) $r['DIFFER']], $runs), 'журнал прогонов');
    }

    public function testMatchingBucketsCauseNoItemOrStateTraffic(): void
    {
        $p = new Pair();
        for ($i = 0; $i < 5; ++$i) {
            $p->a->notes->add('n' . $i);
        }
        $p->sync();
        $p->toB->actions = [];
        $report = (new Reconcile($p->a->node, $p->toB))->run();
        self::assertSame(0, $report['totals']['differ']);
        self::assertSame(['buckets'], $p->toB->actions, 'только дайджесты корзин — ни items, ни request');
        self::assertSame(0, $p->a->outboxStats()['pending'] ?? 0);
    }

    public function testDeadEventIsHealedAndReconcileRunsFromEitherStand(): void
    {
        $p = new Pair();
        $p->toB->down = true;
        $lost = $p->a->notes->add('потеряна (dead)');
        $p->workerA->runOnce();
        foreach ($p->a->db->fetchAll("SELECT ID FROM b_tasksync_outbox WHERE STATUS = 'pending'") as $r) {
            $p->a->node->outbox->markRetry((int) $r['ID'], 'имитация', $p->a->node->now(), new Backoff(maxAttempts: 1));
        }
        $p->toB->down = false;
        $p->sync();
        $guid = (string) $p->a->guidOf($lost);
        self::assertNull($p->b->localIdOf($guid), 'dead — до B не дошло');

        // со стенда 2: у пира есть, здесь нет — пир шлёт (запрос в его «грязные»)
        $report = (new Reconcile($p->b->node, $p->toA))->run();
        self::assertSame(1, $report['types'][NoteHandler::TYPE]['create_here']);
        for ($i = 0; $i < 3; ++$i) {
            $p->advance(61);
            $p->sync();
        }
        self::assertNotNull($p->b->localIdOf($guid), 'сверка — страховка после dead');
        self::assertCount(1, $p->b->node->signalLog->recent(10, SqlSignalLog::RECONCILE_DIFF));
    }

    public function testScheduleIsDueOncePerDayAfterConfiguredTimeAndOffWhenEmpty(): void
    {
        $tz = new \DateTimeZone('Europe/Moscow');
        $at = static fn(string $s): int => (new \DateTimeImmutable($s, $tz))->getTimestamp();
        self::assertFalse(Reconcile::due('03:30', $at('2026-11-29 03:00'), 0, $tz), 'до времени');
        self::assertTrue(Reconcile::due('03:30', $at('2026-11-29 03:31'), 0, $tz));
        self::assertFalse(Reconcile::due('03:30', $at('2026-11-29 05:00'), $at('2026-11-29 03:31'), $tz), 'сегодня уже был');
        self::assertTrue(Reconcile::due('03:30', $at('2026-11-30 03:40'), $at('2026-11-29 03:31'), $tz), 'на следующий день');
        self::assertTrue(Reconcile::due('03:30', $at('2026-11-30 12:00'), $at('2026-11-28 03:31'), $tz), 'пропущенный день догоняется');
        self::assertFalse(Reconcile::due('', $at('2026-11-29 04:00'), 0, $tz), 'пусто — расписание выключено');
        self::assertFalse(Reconcile::due('25:99', $at('2026-11-29 04:00'), 0, $tz), 'неверное время — выключено');
    }
}
