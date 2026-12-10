<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Install;

use Dsefremov\Tasksync\Db\Db;

/** Фактическая схема БД: таблицы, колонки, индексы (MySQL — information_schema, SQLite — PRAGMA) */
final class SchemaInspector
{
    public function __construct(private readonly Db $db, public readonly string $dialect) {}

    public function tableExists(string $table): bool
    {
        if ($this->dialect === 'sqlite') {
            return $this->db->fetchOne("SELECT 1 AS X FROM sqlite_master WHERE type = 'table' AND name = ?", [$table]) !== null;
        }

        return $this->db->fetchOne('SELECT 1 AS X FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?', [$table]) !== null;
    }

    /** @return list<string> */
    public function columns(string $table): array
    {
        if ($this->dialect === 'sqlite') {
            $rows = $this->db->fetchAll('PRAGMA table_info(' . self::ident($table) . ')');

            return array_map(static fn(array $r): string => (string) $r['name'], $rows);
        }
        $rows = $this->db->fetchAll('SELECT COLUMN_NAME AS N FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? ORDER BY ORDINAL_POSITION', [$table]);

        return array_map(static fn(array $r): string => (string) $r['N'], $rows);
    }

    /** @return list<string> имена индексов (без первичного ключа) */
    public function indexes(string $table): array
    {
        if ($this->dialect === 'sqlite') {
            $rows = $this->db->fetchAll("SELECT name AS N FROM sqlite_master WHERE type = 'index' AND tbl_name = ? AND sql IS NOT NULL", [$table]);
        } else {
            $rows = $this->db->fetchAll("SELECT DISTINCT INDEX_NAME AS N FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME <> 'PRIMARY'", [$table]);
        }

        return array_map(static fn(array $r): string => (string) $r['N'], $rows);
    }

    private static function ident(string $name): string
    {
        if (preg_match('/^\w+$/', $name) !== 1) {
            throw new \InvalidArgumentException($name);
        }

        return $name;
    }
}
