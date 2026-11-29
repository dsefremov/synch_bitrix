<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Clock;

interface TimeSource
{
    /** Текущее время в миллисекундах Unix */
    public function nowMs(): int;
}
