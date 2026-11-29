<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Tests\Support;

use Dsefremov\Tasksync\Db\PdoDb;

/**
 * Схема модуля для тестов: тот же install.sql, что ставит установщик, переведённый на диалект SQLite
 * (AUTO_INCREMENT, KEY/UNIQUE KEY → индексы, без ON UPDATE). Так тесты ловят расхождение SQL хранилищ и DDL.
 */
final class SqliteSchema
{
    public static function create(): PdoDb
    {
        $db = PdoDb::sqliteMemory();
        foreach (self::statements() as $sql) {
            $db->pdo()->exec($sql);
        }

        return $db;
    }

    /** @return list<string> */
    public static function statements(): array
    {
        $file = \dirname(__DIR__, 2) . '/local/modules/dsefremov.tasksync/install/db/mysql/install.sql';
        $sql = (string) file_get_contents($file);
        $sql = (string) preg_replace('/^\s*--.*$/m', '', $sql);
        $out = [];
        foreach (array_filter(array_map('trim', explode(';', $sql))) as $stmt) {
            if (preg_match('/^CREATE TABLE IF NOT EXISTS (\w+) \((.*)\)$/s', $stmt, $m) !== 1) {
                throw new \RuntimeException('Не разобран оператор install.sql: ' . substr($stmt, 0, 60));
            }
            [$table, $body] = [$m[1], $m[2]];
            $columns = [];
            $indexes = [];
            $autoIncrement = null;
            foreach (preg_split('/,\s*\n/', $body) ?: [] as $line) {
                $line = trim($line);
                if (preg_match('/^(UNIQUE )?KEY (\w+) \(([^)]+)\)$/', $line, $k) === 1) {
                    $indexes[] = sprintf('CREATE %sINDEX %s ON %s (%s)', $k[1] !== '' ? 'UNIQUE ' : '', $k[2], $table, $k[3]);
                    continue;
                }
                if (preg_match('/^PRIMARY KEY \(([^)]+)\)$/', $line, $k) === 1) {
                    if ($autoIncrement === null) {
                        $columns[] = 'PRIMARY KEY (' . $k[1] . ')';
                    }
                    continue;
                }
                if (str_contains($line, 'AUTO_INCREMENT')) {
                    $autoIncrement = (string) strtok($line, ' ');
                    $columns[] = $autoIncrement . ' INTEGER PRIMARY KEY AUTOINCREMENT';
                    continue;
                }
                $line = str_replace([' UNSIGNED', ' ON UPDATE CURRENT_TIMESTAMP'], '', $line);
                $columns[] = $line;
            }
            $out[] = sprintf("CREATE TABLE %s (\n  %s\n)", $table, implode(",\n  ", $columns));
            array_push($out, ...$indexes);
        }

        return $out;
    }
}
