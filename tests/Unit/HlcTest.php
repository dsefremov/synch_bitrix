<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Tests\Unit;

use Dsefremov\Tasksync\Clock\FutureEventException;
use Dsefremov\Tasksync\Clock\Hlc;
use Dsefremov\Tasksync\Clock\HlcClock;
use Dsefremov\Tasksync\Tests\Support\FakeTime;
use PHPUnit\Framework\TestCase;

final class HlcTest extends TestCase
{
    public function testParseAndFormatRoundTrip(): void
    {
        $hlc = Hlc::parse('1764400000123-7-b24a');
        self::assertSame(1764400000123, $hlc->wallMs);
        self::assertSame(7, $hlc->counter);
        self::assertSame('b24a', $hlc->node);
        self::assertSame('1764400000123-7-b24a', (string) $hlc);
    }

    public function testRejectsMalformed(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Hlc::parse('1764400000123-b24a');
    }

    public function testOrderingByTimeThenCounterThenNode(): void
    {
        self::assertLessThan(0, Hlc::parse('100-5-b24b')->compare(Hlc::parse('101-0-b24a')));
        self::assertLessThan(0, Hlc::parse('100-1-b24b')->compare(Hlc::parse('100-2-b24a')));
        self::assertSame(0, Hlc::parse('100-1-b24a')->compareTime(Hlc::parse('100-1-b24b')));
        self::assertLessThan(0, Hlc::parse('100-1-b24a')->compare(Hlc::parse('100-1-b24b')));
    }

    public function testNowIsMonotonicEvenIfWallClockStandsStillOrGoesBack(): void
    {
        $time = new FakeTime(1000);
        $clock = new HlcClock('b24a', $time);
        $first = $clock->now();
        $second = $clock->now();
        $time->ms = 900; // часы отвели назад
        $third = $clock->now();
        self::assertSame('1000-0-b24a', (string) $first);
        self::assertSame('1000-1-b24a', (string) $second);
        self::assertSame('1000-2-b24a', (string) $third);
    }

    public function testReceiveMovesPastRemote(): void
    {
        $time = new FakeTime(1000);
        $clock = new HlcClock('b24a', $time);
        $after = $clock->receive(Hlc::parse('3000-4-b24b'));
        self::assertSame('3000-5-b24a', (string) $after);
        self::assertGreaterThan(0, $clock->now()->compare(Hlc::parse('3000-4-b24b')));
    }

    public function testRejectsEventsMoreThanTenMinutesAhead(): void
    {
        $time = new FakeTime(1_000_000);
        $clock = new HlcClock('b24a', $time);
        $clock->receive(new Hlc(1_000_000 + 600_000, 0, 'b24b')); // ровно 10 мин — ещё можно
        $this->expectException(FutureEventException::class);
        $clock->receive(new Hlc(1_000_000 + 600_001, 0, 'b24b'));
    }

    public function testSignalsSkewOverFiveSeconds(): void
    {
        $signals = [];
        $time = new FakeTime(1_000_000);
        $clock = new HlcClock('b24a', $time, onSkew: static function (int $ms) use (&$signals): void {
            $signals[] = $ms;
        });
        $clock->receive(new Hlc(1_005_000, 0, 'b24b'));
        $clock->receive(new Hlc(1_005_001, 0, 'b24b'));
        $clock->receive(new Hlc(994_000, 0, 'b24b'), peerNow: true); // текущее время пира (hello): отстаёт на 6 с
        self::assertSame([5001, -6000], $signals);
    }

    /** Ручной replay / повтор доставки: старая метка события — не расхождение часов (раньше «впереди на -27867 мс») */
    public function testOldEventStampIsNotClockSkew(): void
    {
        $signals = [];
        $time = new FakeTime(100_000_000);
        $clock = new HlcClock('b24a', $time, onSkew: static function (int $ms) use (&$signals): void {
            $signals[] = $ms;
        });
        $clock->receive(new Hlc(100_000_000 - 27_867, 0, 'b24b'));
        $clock->receive(new Hlc(100_000_000 - 86_400_000, 0, 'b24b'));
        self::assertSame([], $signals);
    }
}
