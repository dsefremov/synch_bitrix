<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Tests\Support;

use Dsefremov\Tasksync\Entity\Checklist\ChecklistGateway;

/**
 * Пункты чек-листов как на портале (прототип, prototypes/README): добавление и правка дают событие пункта,
 * удаление (сохранение карточки) — нет, только активность задачи.
 */
final class FakeChecklists implements ChecklistGateway
{
    /** @var array<int, array{TASK_ID: int, PARENT_ID: int, TITLE: string, IS_COMPLETE: bool, IS_IMPORTANT: bool, SORT_INDEX: int}> */
    public array $rows = [];
    private int $nextId = 500;
    /** @var list<callable(string, int): void> событие пункта (add/update) */
    private array $itemListeners = [];
    /** @var list<callable(int): void> активность задачи (ACTIVITY_DATE) */
    private array $activityListeners = [];

    public function listen(callable $onItem, callable $onActivity): void
    {
        $this->itemListeners[] = $onItem;
        $this->activityListeners[] = $onActivity;
    }

    public function get(int $itemId): ?array
    {
        return $this->rows[$itemId] ?? null;
    }

    public function items(int $taskId): array
    {
        $out = [];
        $walk = function (int $parent) use ($taskId, &$out, &$walk): void {
            foreach ($this->rows as $id => $row) {
                if ($row['TASK_ID'] === $taskId && $row['PARENT_ID'] === $parent) {
                    $out[] = $id;
                    $walk($id);
                }
            }
        };
        $walk(0);

        return $out;
    }

    public function add(int $taskId, int $parentId, array $fields): int
    {
        $id = $this->nextId++;
        $this->rows[$id] = ['TASK_ID' => $taskId, 'PARENT_ID' => $parentId] + $fields;
        $this->fire('add', $id, $taskId);

        return $id;
    }

    public function update(int $itemId, array $fields): void
    {
        $row = $this->rows[$itemId];
        foreach (['TITLE', 'IS_COMPLETE', 'IS_IMPORTANT', 'SORT_INDEX'] as $f) {
            if (\array_key_exists($f, $fields)) {
                $row[$f] = $fields[$f];
            }
        }
        /** @var array{TASK_ID: int, PARENT_ID: int, TITLE: string, IS_COMPLETE: bool, IS_IMPORTANT: bool, SORT_INDEX: int} $row */
        $this->rows[$itemId] = $row;
        $this->fire('update', $itemId, $row['TASK_ID']);
    }

    /** Удаление без события пункта и без активности задачи (ядро 26.1100: сохранение карточки V2) */
    public function silentDelete(int $itemId): void
    {
        foreach ($this->rows as $id => $row) {
            if ($row['PARENT_ID'] === $itemId) {
                $this->silentDelete($id);
            }
        }
        unset($this->rows[$itemId]);
    }

    public function delete(int $itemId): void
    {
        $taskId = $this->rows[$itemId]['TASK_ID'] ?? 0;
        foreach ($this->rows as $id => $row) {
            if ($row['PARENT_ID'] === $itemId) {
                $this->delete($id);
            }
        }
        unset($this->rows[$itemId]);
        foreach ($this->activityListeners as $l) {
            $l($taskId); // событий удаления пункта нет — только активность задачи
        }
    }

    /** Перенос пункта в другой чек-лист при сохранении карточки: события пункта нет, только активность задачи */
    public function move(int $itemId, int $newParentId): void
    {
        $row = $this->rows[$itemId];
        $row['PARENT_ID'] = $newParentId;
        $this->rows[$itemId] = $row;
        foreach ($this->activityListeners as $l) {
            $l($row['TASK_ID']);
        }
    }

    /** Правка мимо событий (прямая запись) — найдёт только ночная сверка */
    public function silentUpdate(int $itemId, string $title): void
    {
        $this->rows[$itemId]['TITLE'] = $title;
    }

    private function fire(string $op, int $id, int $taskId): void
    {
        foreach ($this->itemListeners as $l) {
            $l($op, $id);
        }
        foreach ($this->activityListeners as $l) {
            $l($taskId);
        }
    }
}
