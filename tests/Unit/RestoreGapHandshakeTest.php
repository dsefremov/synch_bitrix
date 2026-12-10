<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Tests\Unit;

use Dsefremov\Tasksync\Clock\Hlc;
use Dsefremov\Tasksync\Envelope\Capabilities;
use Dsefremov\Tasksync\Envelope\Envelope;
use Dsefremov\Tasksync\Guid\Uuid;
use Dsefremov\Tasksync\Observe\SqlSignalLog;
use Dsefremov\Tasksync\Queue\Backoff;
use Dsefremov\Tasksync\Queue\SqlDirtyList;
use Dsefremov\Tasksync\Sync\Hello;
use Dsefremov\Tasksync\Sync\Node;
use Dsefremov\Tasksync\Sync\Receiver;
use Dsefremov\Tasksync\Tests\Support\Json;
use Dsefremov\Tasksync\Tests\Support\Pair;
use PHPUnit\Framework\TestCase;

/** Решения Alfred по этапу 2: restore (ADR-011), gap (ADR-012), primary_node (ADR-013) */
final class RestoreGapHandshakeTest extends TestCase
{
    public function testRestoreAfterDeleteRemovesTombstoneOnPeer(): void
    {
        $p = new Pair();
        $idA = $p->a->notes->add('Из корзины', 'текст', ['t']);
        $p->sync();
        $guid = $p->a->guidOf($idA);
        $idB = (int) $p->b->localIdOf($guid);
        $p->advance(5);
        $p->a->notes->delete($idA);
        $p->sync();
        self::assertNull($p->b->notes->get($idB));

        $p->advance(5);
        self::assertTrue($p->a->notes->restore($idA));
        $p->sync();

        self::assertSame('Из корзины', $p->b->notes->get($idB)['TITLE'] ?? null, 'та же заметка вернулась из корзины B');
        $recB = $p->b->node->registry->findByGuid($guid);
        self::assertNotNull($recB);
        self::assertFalse($recB->isDeleted());
        self::assertNotNull($recB->hlcRestored);
        self::assertTrue($recB->hlcRestored->compare($recB->hlcDeleted ?? $recB->hlcRestored) > 0);
        self::assertSame([], $p->b->node->conflicts->forGuid($guid));
        self::assertSame(['sent' => 3], $p->a->outboxStats());
        self::assertSame([], $p->b->outboxStats(), 'restore на B не вызвал эха');

        // после restore правки снова синхронизируются
        $p->advance(5);
        $p->b->notes->update($idB, ['BODY' => 'после восстановления']);
        $p->sync();
        self::assertSame('после восстановления', $p->a->notes->get($idA)['BODY'] ?? null);
    }

    public function testNewerDeleteBeatsOlderRestore(): void
    {
        $p = new Pair();
        $idA = $p->a->notes->add('Спор');
        $p->sync();
        $guid = $p->a->guidOf($idA);
        $idB = (int) $p->b->localIdOf($guid);
        $p->advance(5);
        $p->a->notes->delete($idA);
        $p->sync();
        // B восстановил, но восстановление ещё не доехало; A тем временем… не может удалить снова (уже удалено),
        // поэтому параллель такая: A восстановил (t1), B восстановил и сразу удалил (t2 > t1)
        $p->advance(5);
        $p->a->notes->restore($idA);
        $p->timeB->advanceSeconds(2);
        $p->b->notes->restore($idB);
        $p->timeB->advanceSeconds(1);
        $p->b->notes->delete($idB);
        $p->sync();

        self::assertNull($p->a->notes->get($idA), 'более позднее удаление B победило restore A');
        self::assertNull($p->b->notes->get($idB));
        self::assertTrue($p->a->node->registry->findByGuid($guid)?->isDeleted());
        self::assertTrue($p->b->node->registry->findByGuid($guid)?->isDeleted());
        $log = $p->b->node->conflicts->forGuid($guid);
        self::assertSame([Receiver::RESTORE_FIELD], array_column($log, 'field'), 'restore A отклонён на B и записан');
        self::assertSame(['delete_wins'], array_column($log, 'rule'));
    }

    public function testEditOfDeletedEntityWithoutRestoreIsIgnoredAndLogged(): void
    {
        $p = new Pair();
        $idA = $p->a->notes->add('Удалена');
        $p->sync();
        $guid = $p->a->guidOf($idA);
        $idB = (int) $p->b->localIdOf($guid);
        $p->advance(5);
        $p->a->notes->delete($idA);
        $p->sync();
        // опоздавшая правка с A (метка позже удаления, но без restore) приходит на B
        $late = Hlc::parse((string) $p->a->node->clock->now());
        $fields = ['TITLE' => ['v' => 'правка без restore', 'hlc' => $late]];
        $e = new Envelope(Uuid::v4(), Envelope::opKey('stub_note', $guid, 'upsert', 1, $fields), 'b24a', 99, 'stub_note', 2, $guid, 'upsert', 1, 9, $late, $fields);
        $r = $p->b->receiver->receiveOne(Json::decode((string) json_encode($e->toArray())));
        self::assertSame('conflict', $r['status'], (string) json_encode($r, JSON_UNESCAPED_UNICODE));
        self::assertSame('ignored_deleted', $r['action']);
        self::assertNull($p->b->notes->get($idB), 'правка не воскресила заметку');
        self::assertTrue($p->b->node->registry->findByGuid($guid)?->isDeleted());
        $log = $p->b->node->conflicts->forGuid($guid);
        self::assertSame(['delete_wins'], array_column($log, 'rule'));
        self::assertSame(['правка без restore'], array_column($log, 'loser_value'));
    }

    public function testDeleteAfterSeenEditIsNotAConflict(): void
    {
        $p = new Pair();
        $idA = $p->a->notes->add('Последовательно');
        $p->sync();
        $guid = $p->a->guidOf($idA);
        $idB = (int) $p->b->localIdOf($guid);
        $p->advance(5);
        $p->b->notes->update($idB, ['BODY' => 'правка B доставлена']);
        $p->sync();
        self::assertSame('правка B доставлена', $p->a->notes->get($idA)['BODY'] ?? null);
        $p->advance(5);
        $p->a->notes->delete($idA);
        $p->sync();
        self::assertNull($p->b->notes->get($idB));
        self::assertSame([], $p->b->node->conflicts->forGuid($guid), 'удаление после увиденной правки — не конфликт');
    }

    public function testDeadInTheMiddleDoesNotBlockLaterSeqs(): void
    {
        // одна попытка — сразу dead (в проде 15)
        $p = new Pair(backoffA: new Backoff(maxAttempts: 1, random: static fn(): float => 0.5));
        $first = $p->a->notes->add('seq 1');
        $p->sync();
        $p->toB->down = true;
        $lost = $p->a->notes->add('seq 2 — не доедет');
        $r = $p->workerA->runOnce();
        self::assertSame(1, $r['dead']);
        $p->toB->down = false;
        $third = $p->a->notes->add('seq 3');
        $p->advance(1);
        $r = $p->workerA->runOnce();
        self::assertSame(1, $r['sent']);
        self::assertSame(1, $r['gaps']);

        $applied = $p->b->node->cursors->get(Node::cursor('applied_seq', 'b24a'));
        self::assertSame(3, $applied, 'водяной знак прошёл через закрытый gap seq 2');
        self::assertSame(3, $p->a->node->cursors->get(Node::cursor('peer_acked_seq', 'b24b')));
        self::assertNotNull($p->b->localIdOf($p->a->guidOf($third)));
        self::assertNull($p->b->localIdOf($p->a->guidOf($lost)));
        self::assertNotNull($p->b->localIdOf($p->a->guidOf($first)));

        $dirtyB = $p->b->node->dirty->all();
        self::assertSame([[$p->a->guidOf($lost), SqlDirtyList::REASON_GAP]], array_map(static fn(array $d): array => [$d['guid'], $d['reason']], $dirtyB));
        self::assertSame(SqlDirtyList::REASON_DEAD, $p->a->node->dirty->all()[0]['reason'] ?? null);
        self::assertCount(1, $p->b->node->signalLog->recent(10, SqlSignalLog::GAP_RECEIVED));
        self::assertCount(1, $p->a->node->signalLog->recent(10, SqlSignalLog::OUTBOX_DEAD));
        self::assertSame([], $p->a->node->outbox->pendingGaps(10), 'gap подтверждён');

        // повтор той же пачки (ответ потерялся) — gap дубликат, водяной знак на месте
        $p->workerA->runOnce();
        self::assertSame(3, $p->b->node->cursors->get(Node::cursor('applied_seq', 'b24a')));
    }

    public function testPrimaryNodeMismatchStopsSyncAndSignals(): void
    {
        $p = new Pair(primaryOnB: 'b24b');
        self::assertTrue(Hello::blocked($p->a->node), 'A получил 409 на hello');
        self::assertTrue(Hello::blocked($p->b->node), 'B увидел чужой primary_node в hello');
        $p->a->notes->add('не должна уехать');
        $p->b->notes->add('и эта тоже');
        $p->advance(61);
        $p->sync();
        self::assertSame(['и эта тоже'], array_column($p->b->notes->all(), 'TITLE'), 'на B только своя заметка');
        self::assertSame(['не должна уехать'], array_column($p->a->notes->all(), 'TITLE'));
        self::assertSame(0, $p->toB->calls, 'receive не вызывался');
        self::assertSame(0, $p->toA->calls);
        self::assertTrue($p->workerA->runOnce()['blocked']);
        self::assertNotEmpty($p->a->node->signalLog->recent(10, SqlSignalLog::PRIMARY_MISMATCH));
        self::assertNotEmpty($p->b->node->signalLog->recent(10, SqlSignalLog::PRIMARY_MISMATCH));

        // capabilities тоже показывают расхождение
        $capsB = Capabilities::describe('b24b', $p->b->node->handlers, 'b24b');
        self::assertArrayHasKey('*', Capabilities::incompatibilities($p->a->node->handlers, $capsB, 'b24a'));
        self::assertSame([], Capabilities::incompatibilities($p->a->node->handlers, Capabilities::describe('b24b', $p->b->node->handlers, 'b24a'), 'b24a'));
    }

    public function testMatchingPrimaryNodeHandshakeAllowsSync(): void
    {
        $p = new Pair();
        self::assertTrue(Hello::handshakeDone($p->a->node));
        self::assertTrue(Hello::handshakeDone($p->b->node));
        $p->a->notes->add('едет');
        $p->sync();
        self::assertCount(1, $p->b->notes->all());
    }
}
