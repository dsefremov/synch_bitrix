<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Tests\Support;

use Dsefremov\Tasksync\Clock\TimeSource;

final class FakeTime implements TimeSource
{
    public function __construct(public int $ms = 1_764_400_000_000) {}

    public function nowMs(): int
    {
        return $this->ms;
    }

    public function advanceSeconds(int $seconds): void
    {
        $this->ms += $seconds * 1000;
    }
}
