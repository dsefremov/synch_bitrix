<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Bitrix\Initial;

use Dsefremov\Tasksync\Db\Db;
use Dsefremov\Tasksync\Entity\Chat\ChatMessageHandler;
use Dsefremov\Tasksync\Entity\Checklist\ChecklistHandler;
use Dsefremov\Tasksync\Entity\File\FileHandler;
use Dsefremov\Tasksync\Entity\Group\GroupHandler;
use Dsefremov\Tasksync\Entity\Task\TaskHandler;
use Dsefremov\Tasksync\Entity\User\UserHandler;
use Dsefremov\Tasksync\Initial\LocalInventory;

/**
 * Существующие сущности портала (#26): ID из таблиц Битрикс, по возрастанию. Что из них синхронизируется
 * (боты, системные сообщения, задачи в корзине), решает снимок обработчика — здесь только перечень.
 * Файлы — вложения задач (b_disk_attached_object коннектора задач) и сообщений чата задач (FILE_ID).
 */
final class BitrixLocalInventory implements LocalInventory
{
    /** коннектор Диска для вложений задач (как в ClassicTaskGateway::attached) */
    private const TASK_CONNECTOR = 'Bitrix\\Tasks\\Integration\\Disk\\Connector\\Task';

    public function __construct(private readonly Db $db) {}

    public function ids(string $entityType, int $afterId, int $limit): array
    {
        $limit = max(1, $limit);
        $sql = match ($entityType) {
            UserHandler::TYPE => 'SELECT ID FROM b_user WHERE ID > ? ORDER BY ID LIMIT ' . $limit,
            GroupHandler::TYPE => 'SELECT ID FROM b_sonet_group WHERE ID > ? ORDER BY ID LIMIT ' . $limit,
            TaskHandler::TYPE => 'SELECT ID FROM b_tasks WHERE ID > ? ORDER BY ID LIMIT ' . $limit,
            ChecklistHandler::TYPE => 'SELECT ID FROM b_tasks_checklist_items WHERE ID > ? ORDER BY ID LIMIT ' . $limit,
            ChatMessageHandler::TYPE => "SELECT m.ID FROM b_im_message m JOIN b_im_chat c ON c.ID = m.CHAT_ID AND c.ENTITY_TYPE = 'TASKS_TASK'"
                . ' WHERE m.ID > ? AND m.AUTHOR_ID > 0 ORDER BY m.ID LIMIT ' . $limit,
            FileHandler::TYPE => 'SELECT ID FROM ('
                . " SELECT a.OBJECT_ID AS ID FROM b_disk_attached_object a WHERE a.MODULE_ID = 'tasks' AND a.ENTITY_TYPE = ?"
                . ' UNION SELECT CAST(p.PARAM_VALUE AS UNSIGNED) AS ID FROM b_im_message_param p JOIN b_im_message m ON m.ID = p.MESSAGE_ID'
                . " JOIN b_im_chat c ON c.ID = m.CHAT_ID AND c.ENTITY_TYPE = 'TASKS_TASK' WHERE p.PARAM_NAME = 'FILE_ID'"
                . ') f WHERE ID > ? ORDER BY ID LIMIT ' . $limit,
            default => null,
        };
        if ($sql === null) {
            return [];
        }

        $params = $entityType === FileHandler::TYPE ? [self::TASK_CONNECTOR, $afterId] : [$afterId];

        return array_map(static fn(array $r): int => (int) $r['ID'], $this->db->fetchAll($sql, $params));
    }
}
