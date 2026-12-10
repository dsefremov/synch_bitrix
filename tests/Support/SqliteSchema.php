<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Tests\Support;

use Dsefremov\Tasksync\Db\PdoDb;
use Dsefremov\Tasksync\Install\SchemaDefinition;

/**
 * Схема модуля для тестов: тот же install.sql, что ставит установщик, переведённый на диалект SQLite
 * (SchemaDefinition — тот же разбор, что у миграций). Так тесты ловят расхождение SQL хранилищ и DDL.
 */
final class SqliteSchema
{
    public const INSTALL_SQL = __DIR__ . '/../../local/modules/dsefremov.tasksync/install/db/mysql/install.sql';

    public static function create(?string $file = null): PdoDb
    {
        $db = PdoDb::sqliteMemory();
        foreach (self::statements($file) as $sql) {
            $db->pdo()->exec($sql);
        }

        return $db;
    }

    /** @return list<string> */
    public static function statements(?string $file = null): array
    {
        $schema = SchemaDefinition::fromFile($file ?? self::INSTALL_SQL);
        $out = [];
        foreach (array_keys($schema->tables) as $table) {
            array_push($out, ...$schema->createStatements($table, 'sqlite'));
        }

        return $out;
    }
}
