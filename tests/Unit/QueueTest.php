<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Tests\Unit;

use Dsefremov\Tasksync\Clock\Hlc;
use Dsefremov\Tasksync\Envelope\Envelope;
use Dsefremov\Tasksync\Guid\Uuid;
use Dsefremov\Tasksync\Queue\Backoff;
use Dsefremov\Tasksync\Queue\SqlInbox;
use Dsefremov\Tasksync\Queue\SqlOutbox;
use Dsefremov\Tasksync\Queue\Watermark;
use Dsefremov\Tasksync\Tests\Support\SqliteSchema;
use PHPUnit\Framework\TestCase;

final class QueueTest extends TestCase
{
    public function testBackoffDoublesWithJitterAndCap(): void
    {
        $exact = new Backoff(random: static fn(): float => 0.5);
        self::assertSame([30, 60, 120, 240, 480, 960, 1920, 3600, 3600], array_map($exact->delaySeconds(...), range(1, 9)));
        $low = new Backoff(random: static fn(): float => 0.0);
        $high = new Backoff(random: static fn(): float => 0.999999);
        self::assertSame(24, $low->delaySeconds(1));
        self::assertSame(36, $high->delaySeconds(1));
        self::assertSame(3600, $high->delaySeconds(12), 'потолок 1 ч и с разбросом');
        self::assertFalse($exact->exhausted(14));
        self::assertTrue($exact->exhausted(15));
    }

    public function testWatermarkMovesOnlyOverContiguousPrefix(): void
    {
        self::assertSame(0, Watermark::advance(0, [2, 3]));
        self::assertSame(3, Watermark::advance(0, [3, 1, 2, 5]));
        self::assertSame(5, Watermark::advance(3, [5, 4, 4, 2]));
        self::assertSame(7, Watermark::advance(7, []));
    }

    public function testCoalescingUntilFrozen(): void
    {
        $outbox = new SqlOutbox(SqliteSchema::create());
        $guid = Uuid::v4();
        $id = $outbox->enqueue('task', $guid, 'upsert', 100);
        self::assertSame($id, $outbox->enqueue('task', $guid, 'upsert', 101));
        self::assertSame($id, $outbox->enqueue('task', $guid, 'delete', 102), 'удаление поглощает правки');
        self::assertCount(1, $outbox->all());
        self::assertSame('delete', $outbox->get($id)?->op);

        [$claimed] = $outbox->claim(200, 10);
        $outbox->freeze($claimed->id, 1, self::envelope($guid, 1), 200);
        $outbox->markRetry($claimed->id, 'сеть', 200, new Backoff(random: static fn(): float => 0.5));
        $new = $outbox->enqueue('task', $guid, 'upsert', 201);
        self::assertNotSame($id, $new, 'замороженный конверт не меняется — новая запись');
    }

    public function testClaimOrderRetryAndDead(): void
    {
        $outbox = new SqlOutbox(SqliteSchema::create());
        $backoff = new Backoff(maxAttempts: 2, random: static fn(): float => 0.5);
        $g1 = Uuid::v4();
        $g2 = Uuid::v4();
        $id1 = $outbox->enqueue('task', $g1, 'upsert', 100);
        $id2 = $outbox->enqueue('task', $g2, 'upsert', 100);
        $claimed = $outbox->claim(100, 10);
        self::assertSame([$id1, $id2], array_map(static fn($e): int => $e->id, $claimed));
        self::assertSame([], $outbox->claim(100, 10), 'взятые не выдаются повторно');

        $outbox->freeze($id2, 1, self::envelope($g2, 1), 100);
        self::assertSame('pending', $outbox->markRetry($id2, 'timeout', 100, $backoff));
        self::assertSame('pending', $outbox->markRetry($id1, 'timeout', 100, $backoff));
        self::assertSame([], $outbox->claim(129, 10), 'пауза 30 с');
        $again = $outbox->claim(130, 10);
        self::assertSame([$id2, $id1], array_map(static fn($e): int => $e->id, $again), 'замороженные — первыми, по seq');
        self::assertSame('dead', $outbox->markRetry($id2, 'timeout', 130, $backoff));
        $outbox->markFailed($id1, '400', 130);
        self::assertSame(['dead' => 1, 'failed' => 1], $outbox->countByStatus());
    }

    public function testStuckSendingIsReleased(): void
    {
        $outbox = new SqlOutbox(SqliteSchema::create());
        $outbox->enqueue('task', Uuid::v4(), 'upsert', 100);
        $outbox->claim(100, 10);
        self::assertSame(0, $outbox->releaseStuck(50, 700));
        self::assertSame(1, $outbox->releaseStuck(101, 700));
        self::assertCount(1, $outbox->claim(700, 10));
    }

    public function testInboxDedupAndAppliedSeq(): void
    {
        $inbox = new SqlInbox(SqliteSchema::create());
        $e1 = self::envelope(Uuid::v4(), 1);
        $e2 = self::envelope(Uuid::v4(), 2);
        $e3 = self::envelope(Uuid::v4(), 3);
        $inbox->record($e1, SqlInbox::APPLIED, ['action' => 'created'], [], 100);
        $inbox->record($e3, SqlInbox::APPLIED, [], [], 100);
        $inbox->record($e2, SqlInbox::PARKED, [], [Uuid::v4()], 100);
        self::assertSame(1, $inbox->contiguousApplied('b24a', 0), 'parked держит водяной знак');
        $inbox->record($e2, SqlInbox::APPLIED, [], [], 101);
        self::assertSame(3, $inbox->contiguousApplied('b24a', 1));
        self::assertSame(['status' => 'applied', 'result' => ['action' => 'created']], $inbox->find($e1->eventId));
        self::assertTrue($inbox->opKeyApplied($e1->opKey));
        self::assertSame(3, $inbox->purge(102));
    }

    private static function envelope(string $guid, int $seq): Envelope
    {
        $fields = ['TITLE' => ['v' => 't' . $seq, 'hlc' => new Hlc(1000 + $seq, 0, 'b24a')]];

        return new Envelope(Uuid::v4(), Envelope::opKey('task', $guid, 'upsert', 0, $fields), 'b24a', $seq, 'task', 1, $guid, 'upsert', 0, 1, new Hlc(1000 + $seq, 1, 'b24a'), $fields);
    }
}
