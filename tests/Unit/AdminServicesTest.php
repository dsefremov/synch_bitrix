<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Tests\Unit;

use Dsefremov\Tasksync\Admin\Alerts;
use Dsefremov\Tasksync\Admin\Journal;
use Dsefremov\Tasksync\Admin\PairStatus;
use Dsefremov\Tasksync\Entity\AutocreateLimit;
use Dsefremov\Tasksync\Entity\Stub\NoteHandler;
use Dsefremov\Tasksync\Observe\SqlSignalLog;
use Dsefremov\Tasksync\Queue\Backoff;
use Dsefremov\Tasksync\Queue\OutboxLimits;
use Dsefremov\Tasksync\Sync\Heartbeat;
use Dsefremov\Tasksync\Sync\Reconcile;
use Dsefremov\Tasksync\Sync\RestoreEpoch;
use Dsefremov\Tasksync\Sync\Resync;
use Dsefremov\Tasksync\Sync\RunLog;
use Dsefremov\Tasksync\Tests\Support\Pair;
use PHPUnit\Framework\TestCase;

/** Сервисы админки (#31, #32): те же, что у CLI; страницы только показывают их данные и вызывают действия */
final class AdminServicesTest extends TestCase
{
    public function testStatusGoesFromOfflineToCaughtUpOnlyAfterHashesMatch(): void
    {
        $p = new Pair();
        $s = (new PairStatus($p->a->node))->collect();
        self::assertSame(PairStatus::DEGRADED, $s['state'], 'воркер ещё не запускался — нет пульса');
        self::assertFalse($s['heartbeat_ok']);
        self::assertFalse($s['caught_up']);

        $p->a->notes->add('n1');
        $p->a->node->outbox->enqueue(NoteHandler::TYPE, $p->a->guidOf($p->a->notes->add('n2')), 'upsert', $p->a->node->now());
        $p->workerB->runOnce(); // hello B → A
        Heartbeat::beat($p->a->node); // воркер A жив, отправка ещё не прошла
        $s = (new PairStatus($p->a->node))->collect();
        self::assertSame(PairStatus::CATCHING_UP, $s['state']);
        self::assertGreaterThan(0, $s['outbox_unsent']);

        $p->sync();
        $s = (new PairStatus($p->a->node))->collect();
        self::assertSame(PairStatus::CONNECTED, $s['state']);
        self::assertSame(0, $s['lag_seq_out']);
        self::assertSame(0, $s['lag_seq_in']);
        self::assertFalse($s['caught_up'], 'без сверки хэшей «догнали» не утверждаем');
        (new Reconcile($p->a->node, $p->toB))->run();
        $s = (new PairStatus($p->a->node))->collect();
        self::assertTrue($s['caught_up'], 'отставание 0, очереди пусты, хэши совпали');
        self::assertSame('done', $s['last_reconcile']['status'] ?? null);
        self::assertSame([], Alerts::evaluate($s, $p->a->node->signalLog->since(0)), 'всё в порядке — алертов нет');
    }

    public function testDegradedStatesAndAlertsFollowArchSignals(): void
    {
        $p = new Pair(backoffA: new Backoff(maxAttempts: 1, random: static fn(): float => 0.5));
        $p->sync();
        $p->a->node->limits = new OutboxLimits(maxRows: 10);
        $p->toB->down = true;
        for ($i = 0; $i < 9; ++$i) {
            $p->a->notes->add('n' . $i);
        }
        $p->a->node->signal(SqlSignalLog::CLOCK_SKEW, 'расхождение часов 7 с');
        $p->a->node->signal(AutocreateLimit::SIGNAL, 'лимит автосоздания пользователей');
        $s = (new PairStatus($p->a->node))->collect(['метка эпохи в бэкапе']);
        self::assertSame(PairStatus::DEGRADED, $s['state'], 'outbox ≥ 80 % лимита');
        self::assertSame(90.0, $s['limits']['rows_pct']);
        $codes = array_column(Alerts::evaluate($s, $p->a->node->signalLog->since(0)), 'level', 'code');
        self::assertSame('warning', $codes[SqlSignalLog::OUTBOX_NEAR_LIMIT] ?? null);
        self::assertSame('warning', $codes[SqlSignalLog::CLOCK_SKEW] ?? null);
        self::assertSame('warning', $codes[AutocreateLimit::SIGNAL] ?? null);
        self::assertSame('warning', $codes['config'] ?? null, 'предупреждение окружения (путь метки эпохи)');

        $p->workerA->runOnce(); // попытка одна — dead
        $p->advance(10 * 60);
        $s = (new PairStatus($p->a->node))->collect();
        self::assertGreaterThan(0, $s['dead_letter']);
        $alerts = array_column(Alerts::evaluate($s, $p->a->node->signalLog->since(0)), 'level', 'code');
        self::assertSame('error', $alerts[SqlSignalLog::OUTBOX_DEAD] ?? null);
        self::assertSame('warning', $alerts['no_link'] ?? null, 'нет связи > 5 мин');
        self::assertSame(PairStatus::OFFLINE, $s['state']);
        $p->advance(3600);
        $alerts = array_column(Alerts::evaluate((new PairStatus($p->a->node))->collect(), []), 'level', 'code');
        self::assertSame('error', $alerts['no_link'] ?? null, 'нет связи > 1 ч');
        self::assertSame('error', $alerts[SqlSignalLog::HEARTBEAT_MISSING] ?? null);

        RestoreEpoch::markRequired($p->a->node, 'тест');
        $s = (new PairStatus($p->a->node))->collect();
        self::assertSame(PairStatus::RESYNC_REQUIRED, $s['state']);
        self::assertContains('resync_required', array_column(Alerts::evaluate($s, []), 'code'));
    }

    public function testJournalFiltersEventsConflictsAndSignals(): void
    {
        $p = new Pair();
        $n = $p->a->notes->add('общая');
        $p->sync();
        $g = $p->a->guidOf($n);
        $p->b->notes->add('другая');
        $p->toB->down = true;
        $p->toA->down = true;
        $p->a->notes->update($n, ['TITLE' => 'A']);
        $p->advance(1);
        $p->b->notes->update((int) $p->b->localIdOf($g), ['TITLE' => 'B']);
        $p->toB->down = false;
        $p->toA->down = false;
        $p->sync();

        $j = new Journal($p->a->db);
        $all = $j->events([]);
        self::assertGreaterThan(2, $all['total']);
        $out = $j->events(['direction' => Journal::OUT, 'guid' => strtoupper($g)]);
        self::assertSame(2, $out['total'], 'по GUID (регистр не важен) и направлению');
        self::assertSame([$n, $n], array_column($out['rows'], 'local_id'));
        $in = $j->events(['direction' => Journal::IN, 'status' => 'applied', 'type' => NoteHandler::TYPE]);
        self::assertGreaterThan(0, $in['total']);
        self::assertSame(['in'], array_values(array_unique(array_column($in['rows'], 'direction'))));
        self::assertSame(0, $j->events(['from' => $p->a->node->now() + 10])['total'], 'период');
        self::assertCount(1, $j->events([], 1, 1)['rows'], 'страница');

        $conflicts = (new Journal($p->b->db))->conflicts(['type' => NoteHandler::TYPE]);
        self::assertGreaterThan(0, $conflicts['total']);
        $c = $conflicts['rows'][0];
        self::assertSame('TITLE', $c['field']);
        self::assertSame(['b24b', 'b24a'], [$c['winner_node'], $c['loser_node']], 'стенды победителя и проигравшего из HLC');
        self::assertSame('A', $c['loser_value']);
        self::assertSame(0, (new Journal($p->b->db))->conflicts(['field' => 'BODY'])['total']);

        $p->a->node->signal(SqlSignalLog::CLOCK_SKEW, 'тест');
        self::assertSame(1, $j->signals(['code' => SqlSignalLog::CLOCK_SKEW])['total']);
        self::assertContains(SqlSignalLog::CLOCK_SKEW, $j->signalCodes());
        $this->expectException(\InvalidArgumentException::class);
        $j->events(['guid' => 'не-guid']);
    }

    public function testResyncPlanAndApplyAreLoggedAndStandTwoIsRefusedWithHint(): void
    {
        $p = new Pair();
        $p->a->notes->add('n');
        $p->sync();
        $resync = new Resync($p->a->node, $p->toB);
        $resync->plan('admin');
        $resync->apply(false, 'admin');
        $runs = (new RunLog($p->a->db))->recent(5, RunLog::KIND_RESYNC);
        self::assertSame([[false, 'admin', 'done'], [true, 'admin', 'done']], array_map(static fn(array $r): array => [$r['dry_run'], $r['triggered_by'], $r['status']], $runs));
        try {
            (new Resync($p->b->node, $p->toA))->plan('admin');
            self::fail('стенд 2 — отказ');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('стенд 2', $e->getMessage());
            self::assertStringContainsString('стенде 1 (b24a)', $e->getMessage());
        }
        self::assertSame([], (new RunLog($p->b->db))->recent(5), 'отказ стенда 2 в журнал прогонов не пишется');
    }
}
