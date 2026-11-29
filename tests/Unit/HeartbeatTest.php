<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Tests\Unit;

use Dsefremov\Tasksync\Observe\SqlSignalLog;
use Dsefremov\Tasksync\Sync\Heartbeat;
use Dsefremov\Tasksync\Tests\Support\FakeTime;
use Dsefremov\Tasksync\Tests\Support\TestNode;
use PHPUnit\Framework\TestCase;

/** Пульс воркера (ADR-014): нет пульса > 5 мин — один сигнал на провал; агент — запасной путь */
final class HeartbeatTest extends TestCase
{
    public function testMissingHeartbeatSignalsOncePerOutage(): void
    {
        $time = new FakeTime();
        $n = new TestNode('b24a', 'b24b', $time);
        $signals = static fn(): int => \count($n->node->signalLog->recent(50, SqlSignalLog::HEARTBEAT_MISSING));

        self::assertFalse(Heartbeat::check($n->node), 'воркер ни разу не запускался');
        self::assertFalse(Heartbeat::check($n->node));
        self::assertSame(1, $signals());

        Heartbeat::beat($n->node);
        $time->advanceSeconds(300);
        self::assertTrue(Heartbeat::check($n->node), '5 минут — ещё норма');
        $time->advanceSeconds(1);
        self::assertFalse(Heartbeat::check($n->node));
        self::assertFalse(Heartbeat::check($n->node));
        self::assertSame(2, $signals());

        Heartbeat::beat($n->node);
        self::assertTrue(Heartbeat::check($n->node));
        $time->advanceSeconds(400);
        self::assertFalse(Heartbeat::check($n->node));
        self::assertSame(3, $signals(), 'новый провал — новый сигнал');
    }

    public function testAgentTakesOverOnlyWhenCronWorkerIsSilent(): void
    {
        $time = new FakeTime();
        $n = new TestNode('b24a', 'b24b', $time);
        self::assertTrue(Heartbeat::agentShouldRun($n->node), 'cron-воркера не было');
        Heartbeat::beatCron($n->node);
        $time->advanceSeconds(60);
        self::assertFalse(Heartbeat::agentShouldRun($n->node));
        Heartbeat::beat($n->node); // прогон самого агента не считается пульсом cron
        $time->advanceSeconds(61);
        self::assertTrue(Heartbeat::agentShouldRun($n->node));
    }
}
