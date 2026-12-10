<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Admin;

use Dsefremov\Tasksync\Clock\Hlc;
use Dsefremov\Tasksync\Db\Db;
use Dsefremov\Tasksync\Guid\Uuid;
use Dsefremov\Tasksync\Registry\SqlGuidRegistry;

/**
 * Журналы для админки и CLI (#31): события синхронизации (исходящие — outbox, входящие — inbox) с фильтрами по типу,
 * GUID, статусу, направлению и периоду; журнал конфликтов (поле, правило, победитель и проигравший с HLC и стендом,
 * проигравшее значение); журнал сигналов. Только чтение; фильтры — параметрами запроса, без подстановки в SQL.
 *
 * Фильтр: type, guid, status, direction (out|in), from, to (unix-время), code (сигналы), field (конфликты).
 */
final class Journal
{
    public const OUT = 'out';
    public const IN = 'in';

    public function __construct(private readonly Db $db) {}

    /**
     * @param array<string, mixed> $filter
     *
     * @return array{total: int, rows: list<array{direction: string, id: int, seq: int|null, event_id: string|null, entity_type: string, guid: string, local_id: int|null, op: string, status: string, attempts: int|null, info: string|null, at: int}>}
     */
    public function events(array $filter, int $offset = 0, int $limit = 50): array
    {
        $direction = \in_array($filter['direction'] ?? null, [self::OUT, self::IN], true) ? $filter['direction'] : null;
        $parts = [];
        if ($direction !== self::IN) {
            [$w, $p] = $this->where($filter, 'o', 'o.UPDATED_AT');
            $parts[self::OUT] = [
                'SELECT o.ID, o.SEQ, o.EVENT_ID, o.ENTITY_TYPE, LOWER(HEX(o.GUID)) AS G, o.OP, o.STATUS, o.ATTEMPTS, o.LAST_ERROR AS INFO, o.UPDATED_AT AS AT, r.LOCAL_ID'
                . ' FROM b_tasksync_outbox o LEFT JOIN b_tasksync_guid r ON r.GUID = o.GUID' . $w,
                'SELECT COUNT(*) AS N FROM b_tasksync_outbox o' . $w,
                $p,
                'o.ID',
            ];
        }
        if ($direction !== self::OUT) {
            [$w, $p] = $this->where($filter, 'i', 'i.RECEIVED_AT');
            $parts[self::IN] = [
                "SELECT i.ID, i.SEQ, i.EVENT_ID, i.ENTITY_TYPE, LOWER(HEX(i.GUID)) AS G, '' AS OP, i.STATUS, NULL AS ATTEMPTS, i.RESULT AS INFO, i.RECEIVED_AT AS AT, r.LOCAL_ID"
                . ' FROM b_tasksync_inbox i LEFT JOIN b_tasksync_guid r ON r.GUID = i.GUID' . $w,
                'SELECT COUNT(*) AS N FROM b_tasksync_inbox i' . $w,
                $p,
                'i.ID',
            ];
        }
        $total = 0;
        $rows = [];
        $take = max(1, $offset + $limit);
        foreach ($parts as $dir => [$sql, $count, $params, $idColumn]) {
            $total += (int) ($this->db->fetchOne($count, $params)['N'] ?? 0);
            foreach ($this->db->fetchAll($sql . ' ORDER BY AT DESC, ' . $idColumn . ' DESC LIMIT ' . $take, $params) as $r) {
                $rows[] = [
                    'direction' => $dir,
                    'id' => (int) $r['ID'],
                    'seq' => $r['SEQ'] === null ? null : (int) $r['SEQ'],
                    'event_id' => $r['EVENT_ID'] === null ? null : (string) $r['EVENT_ID'],
                    'entity_type' => (string) $r['ENTITY_TYPE'],
                    'guid' => Uuid::fromBinary((string) hex2bin((string) $r['G'])),
                    'local_id' => $r['LOCAL_ID'] === null ? null : (int) $r['LOCAL_ID'],
                    'op' => (string) $r['OP'],
                    'status' => (string) $r['STATUS'],
                    'attempts' => $r['ATTEMPTS'] === null ? null : (int) $r['ATTEMPTS'],
                    'info' => $r['INFO'] === null || $r['INFO'] === '' || $r['INFO'] === '[]' ? null : mb_substr((string) $r['INFO'], 0, 500),
                    'at' => (int) $r['AT'],
                ];
            }
        }
        usort($rows, static fn(array $a, array $b): int => [$b['at'], $b['id']] <=> [$a['at'], $a['id']]);

        return ['total' => $total, 'rows' => \array_slice($rows, $offset, $limit)];
    }

    /**
     * @param array<string, mixed> $filter
     *
     * @return array{total: int, rows: list<array{id: int, entity_type: string, guid: string, local_id: int|null, field: string, rule: string, winner_hlc: string, winner_node: string, loser_hlc: string, loser_node: string, loser_value: mixed, at: int}>}
     */
    public function conflicts(array $filter, int $offset = 0, int $limit = 50): array
    {
        [$w, $p] = $this->where($filter, 'c', 'c.CREATED_AT');
        if (\is_string($filter['field'] ?? null) && $filter['field'] !== '') {
            $w .= ($w === '' ? ' WHERE ' : ' AND ') . 'c.FIELD = ?';
            $p[] = $filter['field'];
        }
        $total = (int) ($this->db->fetchOne('SELECT COUNT(*) AS N FROM b_tasksync_conflict_log c' . $w, $p)['N'] ?? 0);
        $rows = [];
        foreach ($this->db->fetchAll(
            'SELECT c.ID, c.ENTITY_TYPE, LOWER(HEX(c.GUID)) AS G, c.FIELD, c.RULE_CODE, c.WINNER_HLC, c.LOSER_HLC, c.LOSER_VALUE, c.CREATED_AT, r.LOCAL_ID'
            . ' FROM b_tasksync_conflict_log c LEFT JOIN b_tasksync_guid r ON r.GUID = c.GUID' . $w . ' ORDER BY c.ID DESC LIMIT ' . max(1, $limit) . ' OFFSET ' . max(0, $offset),
            $p,
        ) as $r) {
            $rows[] = [
                'id' => (int) $r['ID'],
                'entity_type' => (string) $r['ENTITY_TYPE'],
                'guid' => Uuid::fromBinary((string) hex2bin((string) $r['G'])),
                'local_id' => $r['LOCAL_ID'] === null ? null : (int) $r['LOCAL_ID'],
                'field' => (string) $r['FIELD'],
                'rule' => (string) $r['RULE_CODE'],
                'winner_hlc' => (string) $r['WINNER_HLC'],
                'winner_node' => self::hlcNode((string) $r['WINNER_HLC']),
                'loser_hlc' => (string) $r['LOSER_HLC'],
                'loser_node' => self::hlcNode((string) $r['LOSER_HLC']),
                'loser_value' => $r['LOSER_VALUE'] === null ? null : json_decode((string) $r['LOSER_VALUE'], true),
                'at' => (int) $r['CREATED_AT'],
            ];
        }

        return ['total' => $total, 'rows' => $rows];
    }

    /**
     * @param array<string, mixed> $filter code, level, from, to
     *
     * @return array{total: int, rows: list<array{id: int, code: string, level: string, message: string, at: int}>}
     */
    public function signals(array $filter, int $offset = 0, int $limit = 50): array
    {
        $w = [];
        /** @var list<int|string> $p */
        $p = [];
        foreach (['code' => 'CODE', 'level' => 'LEVEL'] as $key => $col) {
            if (\is_string($filter[$key] ?? null) && $filter[$key] !== '') {
                $w[] = $col . ' = ?';
                $p[] = $filter[$key];
            }
        }
        foreach (['from' => '>=', 'to' => '<='] as $key => $op) {
            if (\is_int($filter[$key] ?? null)) {
                $w[] = 'CREATED_AT ' . $op . ' ?';
                $p[] = $filter[$key];
            }
        }
        $where = $w === [] ? '' : ' WHERE ' . implode(' AND ', $w);
        $total = (int) ($this->db->fetchOne('SELECT COUNT(*) AS N FROM b_tasksync_signal' . $where, $p)['N'] ?? 0);
        $rows = [];
        foreach ($this->db->fetchAll('SELECT ID, CODE, LEVEL, MESSAGE, CREATED_AT FROM b_tasksync_signal' . $where . ' ORDER BY ID DESC LIMIT ' . max(1, $limit) . ' OFFSET ' . max(0, $offset), $p) as $r) {
            $rows[] = ['id' => (int) $r['ID'], 'code' => (string) $r['CODE'], 'level' => (string) $r['LEVEL'], 'message' => (string) $r['MESSAGE'], 'at' => (int) $r['CREATED_AT']];
        }

        return ['total' => $total, 'rows' => $rows];
    }

    /** @return list<string> коды сигналов, которые встречались (для фильтра) */
    public function signalCodes(): array
    {
        return array_map(static fn(array $r): string => (string) $r['CODE'], $this->db->fetchAll('SELECT DISTINCT CODE FROM b_tasksync_signal ORDER BY CODE'));
    }

    public static function hlcNode(string $hlc): string
    {
        try {
            return Hlc::parse($hlc)->node;
        } catch (\Throwable) {
            return '';
        }
    }

    /**
     * @param array<string, mixed> $filter
     *
     * @return array{0: string, 1: list<int|string>}
     */
    private function where(array $filter, string $alias, string $timeColumn): array
    {
        $w = [];
        /** @var list<int|string> $p */
        $p = [];
        if (\is_string($filter['type'] ?? null) && $filter['type'] !== '') {
            $w[] = $alias . '.ENTITY_TYPE = ?';
            $p[] = $filter['type'];
        }
        if (\is_string($filter['guid'] ?? null) && $filter['guid'] !== '') {
            $guid = strtolower(trim($filter['guid']));
            if (!Uuid::isValid($guid)) {
                throw new \InvalidArgumentException('GUID: ожидается UUID вида xxxxxxxx-xxxx-xxxx-xxxx-xxxxxxxxxxxx');
            }
            $w[] = $alias . '.GUID = UNHEX(?)';
            $p[] = SqlGuidRegistry::hex($guid);
        }
        if ($alias !== 'c' && \is_string($filter['status'] ?? null) && $filter['status'] !== '') {
            $w[] = $alias . '.STATUS = ?';
            $p[] = $filter['status'];
        }
        if (\is_int($filter['from'] ?? null)) {
            $w[] = $timeColumn . ' >= ?';
            $p[] = $filter['from'];
        }
        if (\is_int($filter['to'] ?? null)) {
            $w[] = $timeColumn . ' <= ?';
            $p[] = $filter['to'];
        }

        return [$w === [] ? '' : ' WHERE ' . implode(' AND ', $w), $p];
    }
}
