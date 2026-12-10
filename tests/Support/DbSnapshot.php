<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Tests\Support;

use Dsefremov\Tasksync\Db\PdoDb;

/** «Бэкап» и «восстановление из бэкапа» БД тестового стенда (SQLite в памяти): VACUUM INTO и обратное копирование */
final class DbSnapshot
{
    public static function take(PdoDb $db): string
    {
        $file = tempnam(sys_get_temp_dir(), 'tasksync-snap-');
        unlink($file);
        $db->pdo()->exec('VACUUM INTO ' . $db->pdo()->quote($file));

        return $file;
    }

    public static function restore(PdoDb $db, string $file): void
    {
        $pdo = $db->pdo();
        $pdo->exec('ATTACH DATABASE ' . $pdo->quote($file) . ' AS snap');
        $stmt = $pdo->query("SELECT name FROM snap.sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%'");
        self::assertStatement($stmt);
        foreach ($stmt->fetchAll(\PDO::FETCH_COLUMN) as $t) {
            $t = \is_string($t) ? $t : throw new \RuntimeException('снимок БД: имя таблицы');
            $pdo->exec('DELETE FROM main."' . $t . '"');
            $pdo->exec('INSERT INTO main."' . $t . '" SELECT * FROM snap."' . $t . '"');
        }
        $pdo->exec('DETACH DATABASE snap');
        unlink($file);
    }

    /** @phpstan-assert \PDOStatement $stmt */
    private static function assertStatement(\PDOStatement|false $stmt): void
    {
        if ($stmt === false) {
            throw new \RuntimeException('снимок БД: запрос списка таблиц не выполнен');
        }
    }
}
