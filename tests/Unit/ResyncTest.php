<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Tests\Unit;

use Dsefremov\Tasksync\Install\Migrator;
use Dsefremov\Tasksync\Observe\SqlSignalLog;
use Dsefremov\Tasksync\Sync\Node;
use Dsefremov\Tasksync\Sync\RestoreEpoch;
use Dsefremov\Tasksync\Sync\Resync;
use Dsefremov\Tasksync\Tests\Support\ArrayEpochMarker;
use Dsefremov\Tasksync\Tests\Support\DbSnapshot;
use Dsefremov\Tasksync\Tests\Support\Pair;
use PHPUnit\Framework\TestCase;

/** #29: restore_epoch и полная пересинхронизация по 256 корзинам хэшей (уровень 2, ARCH 3.13.2, 3.13.3, 3.13.7) */
final class ResyncTest extends TestCase
{
    public function testEpochIsRandomPerInstallAndManualResetRequiresResyncAndInvalidatesAcks(): void
    {
        $p = new Pair();
        $ea = $p->a->node->cursors->get(RestoreEpoch::CURSOR);
        $eb = $p->b->node->cursors->get(RestoreEpoch::CURSOR);
        self::assertGreaterThan(0, $ea, 'эпоха задаётся при установке (миграция схемы ' . Migrator::SCHEMA . ')');
        self::assertNotSame($ea, $eb, 'случайная на каждом стенде');

        $p->a->notes->add('до сброса');
        $p->sync();
        self::assertSame(1, $p->a->node->cursors->get(Node::cursor('peer_acked_seq', 'b24b')));

        RestoreEpoch::reset($p->b->node, 'ручной сброс администратором');
        self::assertNotSame($eb, $p->b->node->cursors->get(RestoreEpoch::CURSOR));
        $p->b->node->cursors->set(Node::cursor('applied_seq', 'b24a'), 0); // как после отката: подтверждения B недействительны
        $p->advance(61);
        $p->workerA->runOnce(); // hello: A видит новую эпоху B

        self::assertTrue(RestoreEpoch::required($p->a->node), 'пара в resync_required');
        self::assertTrue(RestoreEpoch::required($p->b->node));
        self::assertSame(0, $p->a->node->cursors->get(Node::cursor('peer_acked_seq', 'b24b')), 'старые ack инвалидированы');
        self::assertCount(1, $p->a->node->signalLog->recent(10, SqlSignalLog::RESTORE_EPOCH));
        self::assertCount(1, $p->a->node->signalLog->recent(10, SqlSignalLog::RESYNC_REQUIRED));

        // пока пара в resync_required, живой поток стоит (hello идёт)
        $calls = $p->toB->calls;
        $p->a->notes->add('после сброса');
        $p->advance(61);
        $r = $p->workerA->runOnce();
        self::assertTrue($r['paused']);
        self::assertSame($calls, $p->toB->calls, 'receive не вызывался');
        self::assertContains('hello', $p->toB->actions);
    }

    public function testDbRestoredFromBackupIsDetectedByMarkerDryRunShowsPlanAndApplyAligns(): void
    {
        $p = new Pair();
        $markerB = new ArrayEpochMarker();
        $p->b->node->epochMarker = $markerB;
        $n1 = $p->a->notes->add('общая 1');
        $n2 = $p->a->notes->add('общая 2');
        $p->sync();
        $epochB = $p->b->node->cursors->get(RestoreEpoch::CURSOR);
        $backup = DbSnapshot::take($p->b->db); // бэкап B

        $p->advance(10);
        $n3 = $p->a->notes->add('A после бэкапа');
        $p->a->notes->update($n1, ['TITLE' => 'общая 1 — правка A после бэкапа']);
        $n2b = (int) $p->b->localIdOf($p->a->guidOf($n2));
        $p->b->notes->update($n2b, ['BODY' => 'правка B после бэкапа']);
        $n4b = $p->b->notes->add('B после бэкапа');
        $p->sync();
        $g = ['n1' => $p->a->guidOf($n1), 'n2' => $p->a->guidOf($n2), 'n3' => $p->a->guidOf($n3), 'n4' => $p->b->guidOf($n4b)];

        DbSnapshot::restore($p->b->db, $backup); // B восстановлен из бэкапа: БД в прошлом, метка вне БД — нет
        self::assertSame($epochB, $p->b->node->cursors->get(RestoreEpoch::CURSOR));
        $p->advance(61);
        $p->workerB->runOnce(); // B сам видит откат: счётчики БД меньше метки → новая эпоха
        self::assertNotSame($epochB, $p->b->node->cursors->get(RestoreEpoch::CURSOR));
        self::assertTrue(RestoreEpoch::required($p->b->node));
        self::assertCount(1, $p->b->node->signalLog->recent(10, SqlSignalLog::RESTORE_DETECTED));
        $p->advance(61);
        $p->workerA->runOnce();
        self::assertTrue(RestoreEpoch::required($p->a->node), 'A узнал о смене эпохи B из hello');

        // dry-run: отчёт и ничего не применяется
        $before = [$p->a->notes->all(), $p->b->notes->all(), $p->a->outboxStats(), $p->b->outboxStats()];
        $resync = new Resync($p->a->node, $p->toB);
        $plan = $resync->plan();
        self::assertTrue($plan['dry_run']);
        $t = $plan['types']['stub_note'];
        self::assertSame(2, $t['create_on_peer'], 'n3 и n4 потеряны на B');
        self::assertSame(2, $t['update'], 'n1 и n2 различаются');
        self::assertSame(0, $t['create_here'] + $t['delete_here'] + $t['delete_on_peer']);
        self::assertSame([$p->a->notes->all(), $p->b->notes->all(), $p->a->outboxStats(), $p->b->outboxStats()], $before, 'dry-run ничего не изменил');
        self::assertTrue(RestoreEpoch::required($p->a->node));
        self::assertTrue(RestoreEpoch::required($p->b->node));

        // применение — только на стенде 1 и только после dry-run
        try {
            (new Resync($p->b->node, $p->toA))->plan();
            self::fail('на стенде 2 пересинхронизация не запускается');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('запускайте на стенде 1 (b24a)', $e->getMessage(), 'отказ говорит, где запускать');
            self::assertStringContainsString('здесь стенд 2 (b24b)', $e->getMessage());
        }
        $report = $resync->apply();
        self::assertFalse($report['dry_run']);
        self::assertFalse(RestoreEpoch::required($p->a->node));
        self::assertFalse(RestoreEpoch::required($p->b->node));
        for ($i = 0; $i < 5; ++$i) {
            $p->advance(61);
            $p->sync();
        }

        $title = fn(string $guid): ?string => $p->b->notes->get((int) $p->b->localIdOf($guid))['TITLE'] ?? null;
        self::assertSame('общая 1 — правка A после бэкапа', $title($g['n1']));
        self::assertSame('правка B после бэкапа', $p->b->notes->get((int) $p->b->localIdOf($g['n2']))['BODY'] ?? null, 'правка, которую B потерял, вернулась с A');
        self::assertSame('A после бэкапа', $title($g['n3']));
        self::assertSame('B после бэкапа', $title($g['n4']));
        self::assertSame($p->a->node->cursors->get('out_seq'), $p->b->node->cursors->get(Node::cursor('applied_seq', 'b24a')), 'водяной знак B догнал A');
        self::assertSame($p->b->node->cursors->get('out_seq'), $p->a->node->cursors->get(Node::cursor('applied_seq', 'b24b')), 'водяной знак A догнал B');
        self::assertSame(0, $resync->plan()['totals']['differ'], 'корзины хэшей совпали');

        // последующий поток не ломает результат
        $p->advance(10);
        $p->b->notes->update((int) $p->b->localIdOf($g['n3']), ['TITLE' => 'правка B после пересинхронизации']);
        $p->sync();
        self::assertSame('правка B после пересинхронизации', $p->a->notes->get($n3)['TITLE'] ?? null);
        self::assertSame(0, $resync->plan()['totals']['differ']);
    }

    public function testVmSnapshotRollbackWithoutMarkerIsDetectedBySeqAndApplyRequiresDryRun(): void
    {
        $p = new Pair();
        $p->a->notes->add('до снимка');
        $p->sync();
        $snap = DbSnapshot::take($p->b->db);
        $p->advance(10);
        $later = $p->a->notes->add('после снимка');
        $p->b->notes->add('B после снимка');
        $p->sync();
        DbSnapshot::restore($p->b->db, $snap); // снимок ВМ: эпоха и метка тоже в прошлом — B сам не видит
        $p->advance(61);
        $p->workerB->runOnce();
        $p->workerA->runOnce();
        self::assertTrue(RestoreEpoch::required($p->a->node), 'A: max_seq B меньше применённого — B в прошлом');
        $p->advance(61);
        $p->workerB->runOnce();
        self::assertTrue(RestoreEpoch::required($p->b->node), 'B узнал из hello A');
        self::assertCount(1, $p->a->node->signalLog->recent(10, SqlSignalLog::RESYNC_REQUIRED));

        $resync = new Resync($p->a->node, $p->toB);
        try {
            $resync->apply();
            self::fail('без dry-run не применяется');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('dry-run', $e->getMessage());
        }
        $resync->plan();
        $resync->apply();
        for ($i = 0; $i < 5; ++$i) {
            $p->advance(61);
            $p->sync();
        }
        self::assertNotNull($p->b->localIdOf($p->a->guidOf($later)));
        self::assertSame(0, $resync->plan()['totals']['differ']);
        self::assertFalse(RestoreEpoch::required($p->b->node));
    }

    public function testDeletionLostByRestoredPeerIsResentAsTombstoneAndDeletionOnRestoredSideComesBack(): void
    {
        $p = new Pair();
        $gone = $p->a->notes->add('удалят на A');
        $back = $p->a->notes->add('удалят на B');
        $p->sync();
        $snap = DbSnapshot::take($p->b->db);
        $p->advance(10);
        $p->a->notes->delete($gone);
        $p->sync();
        $guidGone = (string) $p->a->guidOf($gone);
        self::assertNull($p->b->notes->get((int) $p->b->localIdOf($guidGone)), 'удаление дошло до B');
        DbSnapshot::restore($p->b->db, $snap); // снимок ВМ: B не знает об удалении
        $p->advance(10);
        $p->b->notes->delete((int) $p->b->localIdOf((string) $p->a->guidOf($back))); // а это удаление — уже после отката
        $p->advance(61);
        $p->workerB->runOnce();
        $p->workerA->runOnce();
        $p->advance(61);
        $p->workerB->runOnce();
        self::assertTrue(RestoreEpoch::required($p->b->node));

        $resync = new Resync($p->a->node, $p->toB);
        $t = $resync->plan()['types']['stub_note'];
        self::assertSame(1, $t['delete_on_peer'], 'удалено на A, живо на B');
        self::assertSame(1, $t['delete_here'], 'удалено на B после отката');
        $resync->apply();
        for ($i = 0; $i < 5; ++$i) {
            $p->advance(61);
            $p->sync();
        }
        self::assertNull($p->b->notes->get((int) $p->b->localIdOf($guidGone)), 'надгробие A доставлено');
        self::assertNull($p->a->notes->get($back), 'удаление на B дошло до A');
        self::assertSame(0, $resync->plan()['totals']['differ']);
    }

    public function testApplyBeforePeerHelloArrivedDoesNotRetriggerOnLateHello(): void
    {
        $p = new Pair();
        $p->a->notes->add('общая');
        $p->sync();
        RestoreEpoch::reset($p->b->node, 'ручной сброс');
        self::assertFalse(RestoreEpoch::required($p->a->node), 'hello B ещё не дошёл до A');
        $resync = new Resync($p->a->node, $p->toB);
        $resync->plan();
        $resync->apply();
        self::assertFalse(RestoreEpoch::required($p->b->node));
        for ($i = 0; $i < 3; ++$i) {
            $p->advance(61);
            $p->sync();
        }
        self::assertFalse(RestoreEpoch::required($p->a->node), 'запоздавший hello с новой эпохой B — уже учтён пересинхронизацией');
        self::assertFalse(RestoreEpoch::required($p->b->node));
        $p->b->notes->add('после');
        $p->sync();
        self::assertCount(2, $p->a->notes->all());
    }

    public function testWipedModuleTablesWithStaleMarkerAreAFreshStartNotARestore(): void
    {
        $p = new Pair();
        $marker = new ArrayEpochMarker();
        $p->b->node->epochMarker = $marker;
        $p->b->notes->add('x');
        $p->sync();
        self::assertNotNull($marker->data);
        // сброс обоих тестовых стендов: таблицы модуля очищены, метка B вне БД осталась
        foreach (['b_tasksync_cursor', 'b_tasksync_inbox', 'b_tasksync_outbox'] as $t) {
            $p->a->db->execute('DELETE FROM ' . $t);
            $p->b->db->execute('DELETE FROM ' . $t);
        }
        $p->advance(61);
        $p->workerB->runOnce();
        self::assertFalse(RestoreEpoch::required($p->b->node), 'эпохи в БД не было — это новый старт, а не восстановление');
        self::assertCount(0, $p->b->node->signalLog->recent(10, SqlSignalLog::RESTORE_DETECTED));
        self::assertSame($p->b->node->cursors->get(RestoreEpoch::CURSOR), $marker->read()['epoch'] ?? null, 'метка переписана под новую эпоху');
    }
}
