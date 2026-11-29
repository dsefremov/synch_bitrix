<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Tests\Support;

use Dsefremov\Tasksync\Entity\Group\GroupGateway;

final class FakeGroups implements GroupGateway
{
    /** @var array<int, array{NAME: string, DESCRIPTION: string, OWNER_ID: int, VISIBLE: bool, OPENED: bool}> */
    public array $rows = [];
    private int $nextId = 1;

    public function get(int $id): ?array
    {
        return $this->rows[$id] ?? null;
    }

    public function findByName(string $name): array
    {
        $ids = [];
        foreach ($this->rows as $id => $g) {
            if ($g['NAME'] === $name) {
                $ids[] = $id;
            }
        }

        return $ids;
    }

    public function create(array $group): int
    {
        $id = $this->nextId++;
        $this->rows[$id] = $group;

        return $id;
    }
}
