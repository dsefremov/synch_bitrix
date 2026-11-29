<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Entity\Reminder;

/**
 * Напоминания пользователя в задаче (ADR-034): ядро tasks 26.1100 хранит их строками b_tasks_reminder на пару
 * (задача, пользователь) и меняет набор целиком (SetRemindersCommand). Элемент — как Reminder::toArray() без ID,
 * пользователя и задачи; нормализован ReminderItems::normalize.
 */
interface ReminderGateway
{
    /** @return list<array<string, mixed>> */
    public function items(int $taskId, int $userId): array;

    /**
     * Заменить набор напоминаний пары. Закрытая задача — ядро не принимает напоминания: false, ничего не менялось.
     *
     * @param list<array<string, mixed>> $items
     */
    public function set(int $taskId, int $userId, array $items): bool;

    /** @return array<string, string> «задача:пользователь» → ReminderItems::hash текущего набора (пары с напоминаниями) */
    public function fingerprints(): array;
}
