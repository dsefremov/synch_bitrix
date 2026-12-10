<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Bitrix\Tasks;

use Bitrix\Tasks\V2\Internal\DI\Container;
use Bitrix\Tasks\V2\Internal\Entity\Task\Reminder;
use Bitrix\Tasks\V2\Internal\Entity\Task\ReminderCollection;
use Bitrix\Tasks\V2\Internal\Repository\Mapper\ReminderMapper;
use Bitrix\Tasks\V2\Internal\Repository\ReminderReadRepositoryInterface;
use Bitrix\Tasks\V2\Public\Command\Task\Reminder\SetRemindersCommand;
use Dsefremov\Tasksync\Entity\Reminder\ReminderGateway;
use Dsefremov\Tasksync\Entity\Reminder\ReminderItems;

/**
 * Напоминания через публичную команду tasks 26.1100 SetRemindersCommand (удалить набор пары и добавить заново,
 * ADR-034); чтение — репозиторием V2 и одним запросом к ORM ReminderTable для отпечатков. Ядро без V2 —
 * isAvailable() = false, обработчик не регистрируется.
 */
final class ReminderGatewayBitrix implements ReminderGateway
{
    public static function isAvailable(): bool
    {
        return class_exists(SetRemindersCommand::class) && class_exists(\Bitrix\Tasks\Internals\Task\ReminderTable::class);
    }

    public function items(int $taskId, int $userId): array
    {
        $out = [];
        foreach (Container::getInstance()->get(ReminderReadRepositoryInterface::class)->getByTaskId($taskId, $userId) as $r) {
            $out[] = $r->toArray();
        }

        return ReminderItems::normalize($out);
    }

    public function set(int $taskId, int $userId, array $items): bool
    {
        $status = (int) (\Bitrix\Tasks\Internals\TaskTable::getList(['select' => ['STATUS'], 'filter' => ['=ID' => $taskId]])->fetch()['STATUS'] ?? 0);
        if ($status === 0 || ($items !== [] && $status === \CTasks::STATE_COMPLETED)) {
            return false; // ядро не принимает напоминания закрытой задачи («Task not found or closed»)
        }
        $entities = [];
        foreach ($items as $item) {
            $entities[] = Reminder::mapFromArray(array_filter($item, static fn(mixed $v): bool => $v !== null));
        }
        $result = (new SetRemindersCommand($userId, $taskId, new ReminderCollection(...$entities)))->run();
        if (!$result->isSuccess()) {
            // данные набора ядро не принимает (например, «за N до срока» без срока) — повтор не поможет
            throw new \Dsefremov\Tasksync\Entity\PermanentApplyException('reminder_rejected', 'SetRemindersCommand: ' . implode('; ', $result->getErrorMessages()));
        }

        return true;
    }

    public function fingerprints(): array
    {
        $mapper = Container::getInstance()->get(ReminderMapper::class);
        $pairs = [];
        $rows = \Bitrix\Tasks\Internals\Task\ReminderTable::getList(['select' => ['*'], 'order' => ['ID' => 'ASC']]);
        while ($row = $rows->fetch()) {
            $pairs[$row['TASK_ID'] . ':' . $row['USER_ID']][] = $mapper->mapToEntity($row)->toArray();
        }
        $out = [];
        foreach ($pairs as $pair => $items) {
            $out[(string) $pair] = ReminderItems::hash(ReminderItems::normalize($items));
        }

        return $out;
    }
}
