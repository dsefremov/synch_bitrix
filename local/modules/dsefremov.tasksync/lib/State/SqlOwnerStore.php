<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\State;

use Dsefremov\Tasksync\Db\Db;

/**
 * Чья это дочерняя сущность (пункт чек-листа, сообщение чата, файл → задача). Нужна сверке: удаление
 * пункта чек-листа не даёт события (ADR-001), удалённое ищется как «известно здесь, но в таблице нет».
 */
final class SqlOwnerStore
{
    public function __construct(private readonly Db $db) {}

    public function set(string $entityType, int $localId, int $ownerId): void
    {
        $this->db->transaction(function () use ($entityType, $localId, $ownerId): void {
            $row = $this->db->fetchOne('SELECT OWNER_ID FROM b_tasksync_owner WHERE ENTITY_TYPE = ? AND LOCAL_ID = ?', [$entityType, $localId]);
            if ($row === null) {
                $this->db->execute('INSERT INTO b_tasksync_owner (ENTITY_TYPE, LOCAL_ID, OWNER_ID) VALUES (?, ?, ?)', [$entityType, $localId, $ownerId]);
            } elseif ((int) $row['OWNER_ID'] !== $ownerId) {
                $this->db->execute('UPDATE b_tasksync_owner SET OWNER_ID = ? WHERE ENTITY_TYPE = ? AND LOCAL_ID = ?', [$ownerId, $entityType, $localId]);
            }
        });
    }

    public function owner(string $entityType, int $localId): ?int
    {
        $row = $this->db->fetchOne('SELECT OWNER_ID FROM b_tasksync_owner WHERE ENTITY_TYPE = ? AND LOCAL_ID = ?', [$entityType, $localId]);

        return $row === null ? null : (int) $row['OWNER_ID'];
    }

    /** @return list<int> */
    public function children(string $entityType, int $ownerId): array
    {
        $out = [];
        foreach ($this->db->fetchAll('SELECT LOCAL_ID FROM b_tasksync_owner WHERE ENTITY_TYPE = ? AND OWNER_ID = ? ORDER BY LOCAL_ID', [$entityType, $ownerId]) as $row) {
            $out[] = (int) $row['LOCAL_ID'];
        }

        return $out;
    }

    public function remove(string $entityType, int $localId): void
    {
        $this->db->execute('DELETE FROM b_tasksync_owner WHERE ENTITY_TYPE = ? AND LOCAL_ID = ?', [$entityType, $localId]);
    }
}
