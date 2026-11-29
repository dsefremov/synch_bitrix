<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Conflict;

use Dsefremov\Tasksync\Clock\Hlc;
use Dsefremov\Tasksync\Db\Db;
use Dsefremov\Tasksync\Registry\SqlGuidRegistry;

/** CONFLICT_LOG: проигравшее значение и правило (#18) */
final class SqlConflictLog
{
    public const RULE_LWW = 'lww';
    public const RULE_TIE_PRIMARY = 'tie_primary';
    public const RULE_DELETE_WINS = 'delete_wins';
    /** параллельные «добавить»/«убрать» одного элемента множества (ADR-015) */
    public const RULE_SET_ELEMENT = 'set_element';
    /** первичная выгрузка (#27): у связанной пары побеждает стенд 1, значение стенда 2 — сюда */
    public const RULE_INITIAL = 'initial_primary_wins';

    public function __construct(private readonly Db $db) {}

    public function record(string $guid, string $entityType, string $field, string $rule, Hlc $winner, Hlc $loser, mixed $loserValue): void
    {
        $this->db->execute(
            'INSERT INTO b_tasksync_conflict_log (GUID, ENTITY_TYPE, FIELD, RULE_CODE, WINNER_HLC, LOSER_HLC, LOSER_VALUE, CREATED_AT) VALUES (UNHEX(?), ?, ?, ?, ?, ?, ?, ?)',
            [
                SqlGuidRegistry::hex($guid), $entityType, $field, $rule, (string) $winner, (string) $loser,
                json_encode($loserValue, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), time(),
            ],
        );
    }

    /** @return list<array{field: string, rule: string, winner: string, loser: string, loser_value: mixed}> */
    public function forGuid(string $guid): array
    {
        $out = [];
        foreach ($this->db->fetchAll(
            'SELECT FIELD, RULE_CODE, WINNER_HLC, LOSER_HLC, LOSER_VALUE FROM b_tasksync_conflict_log WHERE GUID = UNHEX(?) ORDER BY ID',
            [SqlGuidRegistry::hex($guid)],
        ) as $row) {
            $out[] = [
                'field' => (string) $row['FIELD'],
                'rule' => (string) $row['RULE_CODE'],
                'winner' => (string) $row['WINNER_HLC'],
                'loser' => (string) $row['LOSER_HLC'],
                'loser_value' => json_decode((string) $row['LOSER_VALUE'], true),
            ];
        }

        return $out;
    }
}
