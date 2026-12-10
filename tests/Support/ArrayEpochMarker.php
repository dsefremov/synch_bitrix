<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Tests\Support;

use Dsefremov\Tasksync\Sync\EpochMarker;

/** Метка эпохи «вне БД» (на портале — файл): переживает восстановление БД из бэкапа */
final class ArrayEpochMarker implements EpochMarker
{
    /** @var array{epoch: int, out_seq: int}|null */
    public ?array $data = null;

    public function read(): ?array
    {
        return $this->data;
    }

    public function write(array $data): void
    {
        $this->data = $data;
    }

    public function clear(): void
    {
        $this->data = null;
    }
}
