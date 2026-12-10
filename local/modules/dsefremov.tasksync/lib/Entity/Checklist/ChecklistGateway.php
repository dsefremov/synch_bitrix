<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Entity\Checklist;

/**
 * Пункты чек-листов задачи. Корневой пункт (PARENT_ID = 0) — сам чек-лист, его дети — пункты (ADR-001).
 * ID пунктов стабильны; удаление при сохранении карточки события не даёт.
 */
interface ChecklistGateway
{
    /** @return array{TASK_ID: int, PARENT_ID: int, TITLE: string, IS_COMPLETE: bool, IS_IMPORTANT: bool, SORT_INDEX: int}|null */
    public function get(int $itemId): ?array;

    /** @return list<int> ID пунктов задачи: родители раньше детей */
    public function items(int $taskId): array;

    /** @param array{TITLE: string, IS_COMPLETE: bool, IS_IMPORTANT: bool, SORT_INDEX: int} $fields */
    public function add(int $taskId, int $parentId, array $fields): int;

    /** @param array<string, mixed> $fields TITLE, IS_COMPLETE, IS_IMPORTANT, SORT_INDEX */
    public function update(int $itemId, array $fields): void;

    /** Вместе с вложенными пунктами */
    public function delete(int $itemId): void;
}
