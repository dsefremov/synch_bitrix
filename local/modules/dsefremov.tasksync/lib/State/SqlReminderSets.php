<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\State;

use Dsefremov\Tasksync\Db\Db;

/**
 * Набор напоминаний пары (задача, пользователь) как сущность модуля (ADR-034): у ядра нет своего ID набора,
 * локальный ID — строка b_tasksync_reminder_set; HASH — последний виденный набор (ReminderWatch).
 */
final class SqlReminderSets
{
    public function __construct(private readonly Db $db) {}

    public function ensure(int $taskId, int $userId): int
    {
        $row = $this->db->fetchOne('SELECT ID FROM b_tasksync_reminder_set WHERE TASK_ID = ? AND USER_ID = ?', [$taskId, $userId]);
        if ($row !== null) {
            return (int) $row['ID'];
        }
        try {
            $this->db->execute('INSERT INTO b_tasksync_reminder_set (TASK_ID, USER_ID, HASH) VALUES (?, ?, NULL)', [$taskId, $userId]);

            return $this->db->lastInsertId();
        } catch (\Throwable $e) {
            if (!$this->db->isDuplicateKey($e)) {
                throw $e;
            }

            return (int) ($this->db->fetchOne('SELECT ID FROM b_tasksync_reminder_set WHERE TASK_ID = ? AND USER_ID = ?', [$taskId, $userId])['ID'] ?? 0);
        }
    }

    /** @return array{TASK_ID: int, USER_ID: int, HASH: ?string}|null */
    public function get(int $id): ?array
    {
        $row = $this->db->fetchOne('SELECT TASK_ID, USER_ID, HASH FROM b_tasksync_reminder_set WHERE ID = ?', [$id]);

        return $row === null ? null : ['TASK_ID' => (int) $row['TASK_ID'], 'USER_ID' => (int) $row['USER_ID'], 'HASH' => $row['HASH'] === null ? null : (string) $row['HASH']];
    }

    public function setHash(int $id, string $hash): void
    {
        $this->db->execute('UPDATE b_tasksync_reminder_set SET HASH = ? WHERE ID = ?', [$hash, $id]);
    }

    /** @return array<string, array{ID: int, HASH: ?string}> «задача:пользователь» → строка */
    public function all(): array
    {
        $out = [];
        foreach ($this->db->fetchAll('SELECT ID, TASK_ID, USER_ID, HASH FROM b_tasksync_reminder_set') as $row) {
            $out[$row['TASK_ID'] . ':' . $row['USER_ID']] = ['ID' => (int) $row['ID'], 'HASH' => $row['HASH'] === null ? null : (string) $row['HASH']];
        }

        return $out;
    }
}
