<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Install;

/**
 * Целевая схема модуля — install.sql (единственный источник DDL): таблицы, колонки и индексы.
 * Миграции (ADR-023) сравнивают с ней фактическую БД и добавляют недостающее; тесты строят по ней SQLite.
 */
final class SchemaDefinition
{
    /**
     * @param array<string, array{create: string, columns: array<string, string>, indexes: array<string, array{unique: bool, cols: string}>, primary: string|null, autoIncrement: string|null}> $tables
     */
    private function __construct(public readonly array $tables) {}

    public static function fromFile(string $file): self
    {
        return self::fromSql((string) file_get_contents($file));
    }

    public static function fromSql(string $sql): self
    {
        $sql = (string) preg_replace('/^\s*--.*$/m', '', $sql);
        $tables = [];
        foreach (array_filter(array_map('trim', explode(';', $sql))) as $stmt) {
            if (preg_match('/^CREATE TABLE IF NOT EXISTS (\w+) \((.*)\)$/s', $stmt, $m) !== 1) {
                throw new \RuntimeException('Не разобран оператор install.sql: ' . substr($stmt, 0, 60));
            }
            $columns = [];
            $indexes = [];
            $primary = null;
            $autoIncrement = null;
            foreach (preg_split('/,\s*\n/', $m[2]) ?: [] as $line) {
                $line = trim($line);
                if (preg_match('/^(UNIQUE )?KEY (\w+) \(([^)]+)\)$/', $line, $k) === 1) {
                    $indexes[$k[2]] = ['unique' => $k[1] !== '', 'cols' => $k[3]];
                } elseif (preg_match('/^PRIMARY KEY \(([^)]+)\)$/', $line, $k) === 1) {
                    $primary = $k[1];
                } else {
                    $name = (string) strtok($line, ' ');
                    $columns[$name] = $line;
                    if (str_contains($line, 'AUTO_INCREMENT')) {
                        $autoIncrement = $name;
                    }
                }
            }
            $tables[$m[1]] = ['create' => $stmt, 'columns' => $columns, 'indexes' => $indexes, 'primary' => $primary, 'autoIncrement' => $autoIncrement];
        }

        return new self($tables);
    }

    /** @return list<string> DDL таблицы с индексами для диалекта */
    public function createStatements(string $table, string $dialect): array
    {
        $t = $this->tables[$table] ?? throw new \InvalidArgumentException('Нет таблицы ' . $table);
        if ($dialect === 'mysql') {
            return [$t['create']];
        }
        $columns = [];
        foreach ($t['columns'] as $name => $ddl) {
            $columns[] = $name === $t['autoIncrement'] ? $name . ' INTEGER PRIMARY KEY AUTOINCREMENT' : self::sqliteColumn($ddl);
        }
        if ($t['primary'] !== null && $t['autoIncrement'] === null) {
            $columns[] = 'PRIMARY KEY (' . $t['primary'] . ')';
        }
        $out = [sprintf("CREATE TABLE %s (\n  %s\n)", $table, implode(",\n  ", $columns))];
        foreach (array_keys($t['indexes']) as $index) {
            $out[] = $this->createIndex($table, $index);
        }

        return $out;
    }

    public function addColumn(string $table, string $column, string $dialect): string
    {
        $ddl = $this->tables[$table]['columns'][$column] ?? throw new \InvalidArgumentException($table . '.' . $column);

        return sprintf('ALTER TABLE %s ADD COLUMN %s', $table, $dialect === 'mysql' ? $ddl : self::sqliteColumn($ddl));
    }

    public function createIndex(string $table, string $index): string
    {
        $i = $this->tables[$table]['indexes'][$index] ?? throw new \InvalidArgumentException($table . '.' . $index);

        return sprintf('CREATE %sINDEX %s ON %s (%s)', $i['unique'] ? 'UNIQUE ' : '', $index, $table, $i['cols']);
    }

    private static function sqliteColumn(string $ddl): string
    {
        return str_replace([' UNSIGNED', ' ON UPDATE CURRENT_TIMESTAMP'], '', $ddl);
    }
}
