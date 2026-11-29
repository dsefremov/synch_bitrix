<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Clock;

final class SystemTimeSource implements TimeSource
{
    public function nowMs(): int
    {
        return (int) floor(microtime(true) * 1000);
    }
}
