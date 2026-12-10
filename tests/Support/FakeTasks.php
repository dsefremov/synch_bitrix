<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Tests\Support;

use Dsefremov\Tasksync\Entity\Task\TaskGateway;

/** Задачи в памяти с корзиной; события add/update/delete/restore — как обработчики модуля на портале */
final class FakeTasks implements TaskGateway
{
    /** @var array<int, array<string, mixed>> */
    public array $rows = [];
    /** @var array<int, array<string, mixed>> */
    public array $bin = [];
    private int $nextId = 1;
    /** @var list<callable(string, int): void> */
    private array $listeners = [];

    public function listen(callable $listener): void
    {
        $this->listeners[] = $listener;
    }

    /** @var int|null пользователь, от имени которого идут изменения (как $USER на портале); null — нет пользователя (CLI) */
    public ?int $currentUser = null;
    /** @var array<int, int> владелец записи корзины: 0 — «<Без имени>» */
    public array $binOwner = [];
    /** @var list<array{0: string, 1: int, 2: int|null}> кто менял: операция, ID, пользователь */
    public array $changedBy = [];

    public function get(int $id): ?array
    {
        return $this->rows[$id] ?? null;
    }

    public function add(array $fields): int
    {
        $id = $this->nextId++;
        $this->rows[$id] = $this->merge([
            'TITLE' => '', 'DESCRIPTION' => '', 'PRIORITY' => 1, 'STATUS' => 2, 'DEADLINE' => null, 'START_DATE_PLAN' => null,
            'END_DATE_PLAN' => null, 'CREATED_BY' => 0, 'RESPONSIBLE_ID' => 0, 'GROUP_ID' => 0, 'PARENT_ID' => 0,
            'ACCOMPLICES' => [], 'AUDITORS' => [], 'TAGS' => [], 'FILES' => [], 'UF' => [], 'CREATED_DATE' => '2026-11-29T09:00:00+00:00',
        ], $fields);
        $this->fire('add', $id);

        return $id;
    }

    public function update(int $id, array $fields): void
    {
        $this->rows[$id] = $this->merge($this->rows[$id] ?? [], $fields);
        $this->fire('update', $id);
    }

    public function delete(int $id): void
    {
        if (isset($this->rows[$id])) {
            $this->bin[$id] = $this->rows[$id];
            $this->binOwner[$id] = $this->currentUser ?? 0;
            unset($this->rows[$id]);
            $this->fire('delete', $id);
        }
    }

    public function restore(int $id): bool
    {
        if (!isset($this->bin[$id])) {
            return false;
        }
        $this->rows[$id] = $this->bin[$id];
        unset($this->bin[$id]);
        $this->fire('restore', $id);

        return true;
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, mixed> $fields
     *
     * @return array<string, mixed>
     */
    private function merge(array $row, array $fields): array
    {
        if (isset($fields['UF']) && \is_array($fields['UF'])) {
            $fields['UF'] = $fields['UF'] + (\is_array($row['UF'] ?? null) ? $row['UF'] : []);
        }

        return array_merge($row, $fields);
    }

    private function fire(string $op, int $id): void
    {
        $this->changedBy[] = [$op, $id, $this->currentUser];
        foreach ($this->listeners as $listener) {
            $listener($op, $id);
        }
    }
}
