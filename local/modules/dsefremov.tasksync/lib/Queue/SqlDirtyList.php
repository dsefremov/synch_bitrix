<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Queue;

use Dsefremov\Tasksync\Db\Db;
use Dsefremov\Tasksync\Guid\Uuid;
use Dsefremov\Tasksync\Registry\SqlGuidRegistry;

/**
 * Список «грязных» GUID — уровень 1 восстановления (ARCH.md 3.13.3): по каждому GUID сверка
 * (этап 5) запрашивает или отправляет текущее состояние. Один GUID — одна строка, причина последняя.
 */
final class SqlDirtyList
{
    /** получатель: пришёл gap вместо события — нужна дозагрузка у отправителя */
    public const REASON_GAP = 'gap';
    /** отправитель: запись outbox стала dead — состояние нужно переслать сверкой */
    public const REASON_DEAD = 'dead';

    public function __construct(private readonly Db $db) {}

    public function add(string $guid, string $entityType, string $reason, int $now): void
    {
        $hex = SqlGuidRegistry::hex($guid);
        $updated = $this->db->execute(
            'UPDATE b_tasksync_dirty SET ENTITY_TYPE = ?, REASON = ?, UPDATED_AT = ? WHERE GUID = UNHEX(?)',
            [$entityType, $reason, $now, $hex],
        );
        if ($updated === 0) {
            $this->db->execute(
                'INSERT INTO b_tasksync_dirty (GUID, ENTITY_TYPE, REASON, SINCE, UPDATED_AT) VALUES (UNHEX(?), ?, ?, ?, ?)',
                [$hex, $entityType, $reason, $now, $now],
            );
        }
    }

    public function remove(string $guid): void
    {
        $this->db->execute('DELETE FROM b_tasksync_dirty WHERE GUID = UNHEX(?)', [SqlGuidRegistry::hex($guid)]);
    }

    /** @return list<array{guid: string, entity_type: string, reason: string, since: int}> */
    public function all(): array
    {
        $out = [];
        foreach ($this->db->fetchAll('SELECT LOWER(HEX(GUID)) AS H, ENTITY_TYPE, REASON, SINCE FROM b_tasksync_dirty ORDER BY SINCE') as $row) {
            $out[] = [
                'guid' => Uuid::fromBinary((string) hex2bin((string) $row['H'])),
                'entity_type' => (string) $row['ENTITY_TYPE'],
                'reason' => (string) $row['REASON'],
                'since' => (int) $row['SINCE'],
            ];
        }

        return $out;
    }
}
