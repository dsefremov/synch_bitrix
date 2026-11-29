<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Tests\Support;

use Dsefremov\Tasksync\Entity\Reminder\ReminderGateway;
use Dsefremov\Tasksync\Entity\Reminder\ReminderItems;

/** Напоминания как b_tasks_reminder: набор на пару (задача, пользователь), правка — без событий */
final class FakeReminders implements ReminderGateway
{
    /** @var array<string, list<array<string, mixed>>> «задача:пользователь» → набор */
    public array $rows = [];
    /** @var array<int, true> закрытые задачи: ядро не принимает напоминания */
    public array $closed = [];

    public function items(int $taskId, int $userId): array
    {
        return ReminderItems::normalize($this->rows[$taskId . ':' . $userId] ?? []);
    }

    public function set(int $taskId, int $userId, array $items): bool
    {
        if ($items !== [] && isset($this->closed[$taskId])) {
            return false;
        }
        if ($items === []) {
            unset($this->rows[$taskId . ':' . $userId]);
        } else {
            $this->rows[$taskId . ':' . $userId] = $items;
        }

        return true;
    }

    public function fingerprints(): array
    {
        $out = [];
        foreach ($this->rows as $pair => $items) {
            $out[$pair] = ReminderItems::hash(ReminderItems::normalize($items));
        }

        return $out;
    }
}
