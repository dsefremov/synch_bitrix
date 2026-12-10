<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Tests\Support;

use Dsefremov\Tasksync\Initial\UfProbe;

final class FakeUfProbe implements UfProbe
{
    /** @param array<string, array<int, string>> $values тип → локальный ID → значение UF_SYNC_UID */
    public function __construct(public array $values = []) {}

    public function exists(string $entityType): bool
    {
        return isset($this->values[$entityType]);
    }

    public function values(string $entityType): array
    {
        return $this->values[$entityType] ?? [];
    }
}
