<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Entity\Reminder;

use Dsefremov\Tasksync\Entity\EntityHandler;
use Dsefremov\Tasksync\Entity\OwnerDeletedException;
use Dsefremov\Tasksync\Entity\RefResolver;
use Dsefremov\Tasksync\Entity\Task\TaskHandler;
use Dsefremov\Tasksync\Entity\User\UserHandler;
use Dsefremov\Tasksync\State\SqlReminderSets;

/**
 * Напоминания пользователя в задаче (ADR-034): одна сущность на пару (задача, пользователь), снимок — задача и
 * пользователь по GUID и набор ITEMS целиком (LWW: ядро тоже меняет набор целиком). Пустой набор — «напоминаний
 * нет» (удаление). Задача и пользователь — зависимости.
 */
final class ReminderHandler implements EntityHandler
{
    public const TYPE = 'reminder';

    public function __construct(
        private readonly ReminderGateway $reminders,
        private readonly SqlReminderSets $sets,
        private readonly RefResolver $refs,
    ) {}

    public function type(): string
    {
        return self::TYPE;
    }

    public function schemaVersion(): int
    {
        return 1;
    }

    public function supportedSchemaVersions(): array
    {
        return [1];
    }

    public function snapshot(int $localId): ?array
    {
        $set = $this->sets->get($localId);
        if ($set === null) {
            return null;
        }
        $task = $this->refs->guidOf(TaskHandler::TYPE, $set['TASK_ID']);
        if ($task === null) {
            return null; // задача не синхронизируется
        }
        $user = $this->refs->guidOf(UserHandler::TYPE, $set['USER_ID']);
        if ($user === null) {
            return null;
        }

        return ['TASK' => $task, 'USER' => $user, 'ITEMS' => ReminderItems::normalize($this->reminders->items($set['TASK_ID'], $set['USER_ID']))];
    }

    public function upgrade(int $fromVersion, array $fields): array
    {
        return $fields;
    }

    public function apply(?int $localId, array $fields): int
    {
        // правка известного набора приходит только изменившимися полями (ITEMS) — пара берётся из своей строки
        $known = $localId !== null ? $this->sets->get($localId) : null;
        if ($known !== null && !\array_key_exists('TASK', $fields) && !\array_key_exists('USER', $fields)) {
            return $this->applyItems($localId, $known['TASK_ID'], $known['USER_ID'], $fields);
        }
        $taskId = \is_string($fields['TASK'] ?? null) ? $this->refs->localIdOf($fields['TASK']) : null;
        if ($taskId === null) {
            throw new OwnerDeletedException('напоминания: задача удалена');
        }
        $userId = \is_string($fields['USER'] ?? null) ? $this->refs->localIdOf($fields['USER']) : null;
        if ($userId === null) {
            throw new \RuntimeException('напоминания: нет пользователя');
        }
        return $this->applyItems($this->sets->ensure($taskId, $userId), $taskId, $userId, $fields);
    }

    /** @param array<string, mixed> $fields */
    private function applyItems(int $id, int $taskId, int $userId, array $fields): int
    {
        if (\array_key_exists('ITEMS', $fields)) {
            $items = ReminderItems::normalize(\is_array($fields['ITEMS']) ? $fields['ITEMS'] : []);
            if (ReminderItems::normalize($this->reminders->items($taskId, $userId)) !== $items) {
                $this->reminders->set($taskId, $userId, $items);
            }
        }
        // своё применение — не локальная правка для ReminderWatch
        $this->sets->setHash($id, ReminderItems::hash(ReminderItems::normalize($this->reminders->items($taskId, $userId))));

        return $id;
    }

    public function setFields(): array
    {
        return [];
    }

    public function delete(int $localId): void
    {
        $set = $this->sets->get($localId);
        if ($set !== null && $this->reminders->items($set['TASK_ID'], $set['USER_ID']) !== []) {
            $this->reminders->set($set['TASK_ID'], $set['USER_ID'], []);
            $this->sets->setHash($localId, ReminderItems::hash([]));
        }
    }

    public function restore(int $localId): bool
    {
        return false; // набор возвращается вместе с задачей
    }

    public function dependencies(array $fields): array
    {
        $deps = [];
        foreach (['TASK', 'USER'] as $f) {
            if (\is_string($fields[$f] ?? null)) {
                $deps[] = $fields[$f];
            }
        }

        return $deps;
    }
}
