<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\State;

use Dsefremov\Tasksync\Clock\Hlc;
use Dsefremov\Tasksync\Db\Db;
use Dsefremov\Tasksync\Guid\Uuid;
use Dsefremov\Tasksync\Registry\SqlGuidRegistry;

/** Элементы полей-множеств: (GUID, поле, элемент) → есть/убран + метка HLC (ADR-015) */
final class SqlSetStore
{
    public function __construct(private readonly Db $db) {}

    /**
     * base — метка последнего состояния элемента, полученного от пира (по ней отличают параллельную правку
     * от уже известной).
     *
     * @return array<string, array{e: mixed, p: bool, hlc: Hlc, base: ?Hlc}> хеш элемента → состояние
     */
    public function elements(string $guid, string $field): array
    {
        $out = [];
        foreach ($this->db->fetchAll(
            'SELECT ELEM_HASH, ELEM, PRESENT, HLC, BASE_HLC FROM b_tasksync_set_state WHERE GUID = UNHEX(?) AND FIELD = ? ORDER BY ELEM_HASH',
            [SqlGuidRegistry::hex($guid), $field],
        ) as $row) {
            $out[(string) $row['ELEM_HASH']] = [
                'e' => json_decode((string) $row['ELEM'], true),
                'p' => (int) $row['PRESENT'] === 1,
                'hlc' => Hlc::parse((string) $row['HLC']),
                'base' => $row['BASE_HLC'] === null ? null : Hlc::parse((string) $row['BASE_HLC']),
            ];
        }

        return $out;
    }

    public function save(string $guid, string $field, mixed $element, bool $present, Hlc $hlc, ?Hlc $base): void
    {
        $hex = SqlGuidRegistry::hex($guid);
        $hash = self::hash($element);
        $params = [$present ? 1 : 0, (string) $hlc, $base === null ? null : (string) $base, $hex, $field, $hash];
        $this->db->transaction(function () use ($hex, $field, $hash, $element, $params): void {
            $exists = $this->db->fetchOne('SELECT 1 AS X FROM b_tasksync_set_state WHERE GUID = UNHEX(?) AND FIELD = ? AND ELEM_HASH = ?', [$hex, $field, $hash]);
            if ($exists !== null) {
                $this->db->execute('UPDATE b_tasksync_set_state SET PRESENT = ?, HLC = ?, BASE_HLC = ? WHERE GUID = UNHEX(?) AND FIELD = ? AND ELEM_HASH = ?', $params);

                return;
            }
            $params[] = json_encode($element, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            $this->db->execute('INSERT INTO b_tasksync_set_state (PRESENT, HLC, BASE_HLC, GUID, FIELD, ELEM_HASH, ELEM) VALUES (?, ?, ?, UNHEX(?), ?, ?, ?)', $params);
        });
    }

    /**
     * Чьи поля-множества содержат элемент (поздняя ссылка: файл доехал после задачи)
     *
     * @return list<array{guid: string, field: string}>
     */
    public function holders(mixed $element): array
    {
        $out = [];
        foreach ($this->db->fetchAll('SELECT LOWER(HEX(GUID)) AS G, FIELD FROM b_tasksync_set_state WHERE ELEM_HASH = ? AND PRESENT = 1', [self::hash($element)]) as $row) {
            $out[] = ['guid' => Uuid::fromBinary((string) hex2bin((string) $row['G'])), 'field' => (string) $row['FIELD']];
        }

        return $out;
    }

    public static function hash(mixed $element): string
    {
        return hash('sha256', json_encode($element, JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR));
    }
}
