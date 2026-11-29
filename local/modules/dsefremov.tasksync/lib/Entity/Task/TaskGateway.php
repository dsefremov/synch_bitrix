<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Entity\Task;

/**
 * Слой адаптера к модулю tasks (риск R1). Реализация на портале — Bitrix\TaskGatewayClassic (CTaskItem:
 * штатные события, права и корзина). Ссылки здесь — локальные ID; даты — ISO 8601 (UTC) или null;
 * UF — только переносимые поля (скалярные пользовательские; файлы, CRM и почта — не здесь).
 *
 * Запись задачи:
 *   TITLE, DESCRIPTION: string; PRIORITY, STATUS: int; DEADLINE, START_DATE_PLAN, END_DATE_PLAN: ?string;
 *   CREATED_BY, RESPONSIBLE_ID, GROUP_ID, PARENT_ID: int (0 — нет); ACCOMPLICES, AUDITORS: list<int>;
 *   TAGS: list<string>; UF: array<string, mixed>; CREATED_DATE: ?string (только чтение — сопоставление #27)
 */
interface TaskGateway
{
    /** @return array<string, mixed>|null null — задачи нет (стёрта или в корзине) */
    public function get(int $id): ?array;

    /** @param array<string, mixed> $fields */
    public function add(array $fields): int;

    /** @param array<string, mixed> $fields только изменяемые поля */
    public function update(int $id, array $fields): void;

    /** Штатное удаление (в корзину) */
    public function delete(int $id): void;

    /** Восстановить из корзины; false — в корзине нет */
    public function restore(int $id): bool;
}
