<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Clock;

/**
 * Часы узла. now() — метка локальной правки; receive() — учёт входящей метки:
 * отклоняет метки дальше maxFutureMs (по умолчанию 10 мин) и сообщает о расхождении больше skewAlertMs (5 с).
 * Метка события может быть сколь угодно старой (повтор доставки, ручной replay) — это не расхождение часов,
 * поэтому по меткам событий сигналит только «пир впереди»; «пир отстаёт» видно лишь по текущему времени
 * пира (hello, $peerNow = true).
 */
final class HlcClock
{
    private int $lastWall = 0;
    private int $lastCounter = 0;
    /** @var (callable(int): void)|null */
    private $onSkew;

    public function __construct(
        private readonly string $node,
        private readonly TimeSource $time,
        private readonly int $maxFutureMs = 600_000,
        private readonly int $skewAlertMs = 5_000,
        ?callable $onSkew = null,
    ) {
        $this->onSkew = $onSkew;
    }

    public function node(): string
    {
        return $this->node;
    }

    public function now(): Hlc
    {
        $wall = $this->time->nowMs();
        if ($wall > $this->lastWall) {
            $this->lastWall = $wall;
            $this->lastCounter = 0;
        } else {
            ++$this->lastCounter;
        }

        return new Hlc($this->lastWall, $this->lastCounter, $this->node);
    }

    /**
     * Учесть метку другого узла; возвращает новую локальную метку (после неё).
     *
     * @param bool $peerNow метка — текущее время пира (hello), а не время события
     */
    public function receive(Hlc $remote, bool $peerNow = false): Hlc
    {
        $wall = $this->time->nowMs();
        $ahead = $remote->wallMs - $wall;
        if ($ahead > $this->maxFutureMs) {
            throw new FutureEventException(sprintf('Метка %s опережает часы узла на %d мс', $remote, $ahead));
        }
        if ($this->onSkew !== null && ($ahead > $this->skewAlertMs || ($peerNow && -$ahead > $this->skewAlertMs))) {
            ($this->onSkew)($ahead);
        }
        $maxWall = max($wall, $this->lastWall, $remote->wallMs);
        if ($maxWall === $this->lastWall && $maxWall === $remote->wallMs) {
            $counter = max($this->lastCounter, $remote->counter) + 1;
        } elseif ($maxWall === $this->lastWall) {
            $counter = $this->lastCounter + 1;
        } elseif ($maxWall === $remote->wallMs) {
            $counter = $remote->counter + 1;
        } else {
            $counter = 0;
        }
        $this->lastWall = $maxWall;
        $this->lastCounter = $counter;

        return new Hlc($maxWall, $counter, $this->node);
    }
}
