<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Entity\Reminder;

use Dsefremov\Tasksync\Entity\Task\TaskHandler;
use Dsefremov\Tasksync\State\SqlReminderSets;
use Dsefremov\Tasksync\Sync\ChangeRecorder;
use Dsefremov\Tasksync\Sync\Node;

/**
 * tasks 26.1100: событие есть только у добавления напоминания (OnTaskReminderAdd), правка и удаление идут мимо
 * событий (deleteByFilter). Воркер на каждом проходе сравнивает отпечатки наборов (задача, пользователь) с
 * запомненными в b_tasksync_reminder_set и записывает изменившиеся наборы задач, которые синхронизируются (ADR-034).
 * Автор правки — владелец напоминаний (сам пользователь). Эхо своего применения отсекает HASH, повтор — снимок.
 */
final class ReminderWatch
{
    public function __construct(
        private readonly Node $node,
        private readonly ChangeRecorder $recorder,
        private readonly ReminderGateway $reminders,
        private readonly SqlReminderSets $sets,
    ) {}

    /** @return int сколько наборов записано */
    public function tick(): int
    {
        $current = $this->reminders->fingerprints();
        $known = $this->sets->all();
        $empty = ReminderItems::hash([]);
        $recorded = 0;
        foreach (array_keys($current + $known) as $pair) {
            $hash = $current[$pair] ?? $empty;
            $row = $known[$pair] ?? null;
            if ($row !== null && $row['HASH'] === $hash) {
                continue;
            }
            if ($row === null && $hash === $empty) {
                continue;
            }
            [$taskId, $userId] = array_map('intval', explode(':', (string) $pair));
            $task = $this->node->registry->findByLocal(TaskHandler::TYPE, $taskId);
            if ($task === null || $task->isDeleted()) {
                continue;
            }
            $id = $row['ID'] ?? $this->sets->ensure($taskId, $userId);
            $this->recorder->onLocalChange(ReminderHandler::TYPE, $id, 'upsert', $userId);
            $this->sets->setHash($id, $hash);
            ++$recorded;
        }

        return $recorded;
    }
}
