<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\State;

use Dsefremov\Tasksync\Clock\Hlc;
use Dsefremov\Tasksync\Db\Db;
use Dsefremov\Tasksync\Registry\SqlGuidRegistry;

/** Элементы полей-множеств: (GUID, поле, элемент) → есть/убран + метка HLC (ADR-015) */
final class SqlSetStore
{
    public function __construct(private readonly Db $db) {}

    /** @return array<string, array{e: mixed, p: bool, hlc: Hlc}> хеш элемента → состояние */
    public function elements(string $guid, string $field): array
    {
        $out = [];
        foreach ($this->db->fetchAll(
            'SELECT ELEM_HASH, ELEM, PRESENT, HLC FROM b_tasksync_set_state WHERE GUID = UNHEX(?) AND FIELD = ? ORDER BY ELEM_HASH',
            [SqlGuidRegistry::hex($guid), $field],
        ) as $row) {
            $out[(string) $row['ELEM_HASH']] = [
                'e' => json_decode((string) $row['ELEM'], true),
                'p' => (int) $row['PRESENT'] === 1,
                'hlc' => Hlc::parse((string) $row['HLC']),
            ];
        }

        return $out;
    }

    public function save(string $guid, string $field, mixed $element, bool $present, Hlc $hlc): void
    {
        $hex = SqlGuidRegistry::hex($guid);
        $hash = self::hash($element);
        $updated = $this->db->execute(
            'UPDATE b_tasksync_set_state SET PRESENT = ?, HLC = ? WHERE GUID = UNHEX(?) AND FIELD = ? AND ELEM_HASH = ?',
            [$present ? 1 : 0, (string) $hlc, $hex, $field, $hash],
        );
        if ($updated === 0) {
            $this->db->execute(
                'INSERT INTO b_tasksync_set_state (GUID, FIELD, ELEM_HASH, ELEM, PRESENT, HLC) VALUES (UNHEX(?), ?, ?, ?, ?, ?)',
                [$hex, $field, $hash, json_encode($element, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), $present ? 1 : 0, (string) $hlc],
            );
        }
    }

    public static function hash(mixed $element): string
    {
        return hash('sha256', json_encode($element, JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR));
    }
}
