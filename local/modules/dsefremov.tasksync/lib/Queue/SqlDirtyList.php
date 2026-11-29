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
    /** отправитель: запись outbox сверх срока хранения или лимита (уровень 1, ARCH 3.13.3) — дозагрузка автоматически */
    public const REASON_OVERFLOW = 'overflow';
    /** отправитель: получатель запросил недостающую зависимость (parked дольше 10 минут, ARCH 3.13.4) */
    public const REASON_REQUESTED = 'requested';

    /** расхождение, найденное сверкой по хэшам (#30): текущее состояние уходит обычной догонкой */
    public const REASON_RECONCILE = 'reconcile';
    /** причины, по которым текущее состояние отправляется автоматически (dead — только вручную, через dead letter) */
    public const AUTO = [self::REASON_OVERFLOW, self::REASON_REQUESTED, self::REASON_RECONCILE];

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

    /** Снять GUID, только если он в списке по этой причине (gap у получателя закрыт приходом той же сущности) */
    public function removeIfReason(string $guid, string $reason): void
    {
        $this->db->execute('DELETE FROM b_tasksync_dirty WHERE GUID = UNHEX(?) AND REASON = ?', [SqlGuidRegistry::hex($guid), $reason]);
    }

    /**
     * @param list<string>|null $reasons
     *
     * @return list<array{guid: string, entity_type: string, reason: string, since: int}>
     */
    public function all(?array $reasons = null, int $limit = 0): array
    {
        $out = [];
        $where = $reasons === null || $reasons === [] ? '' : ' WHERE REASON IN (' . implode(', ', array_fill(0, \count($reasons), '?')) . ')';
        $sql = 'SELECT LOWER(HEX(GUID)) AS H, ENTITY_TYPE, REASON, SINCE FROM b_tasksync_dirty' . $where . ' ORDER BY SINCE' . ($limit > 0 ? ' LIMIT ' . $limit : '');
        foreach ($this->db->fetchAll($sql, $reasons ?? []) as $row) {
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
