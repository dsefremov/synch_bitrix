<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Bitrix;

use Bitrix\Main\Application;
use Bitrix\Main\DB\Connection;
use Bitrix\Main\DB\SqlQueryException;
use Dsefremov\Tasksync\Db\Db;

/**
 * Db поверх соединения портала (D7). Плейсхолдеры `?` подставляются экранированными литералами
 * (SqlHelper::forSql); в SQL хранилищ модуля `?` внутри строковых литералов не встречается.
 */
final class BitrixDb implements Db
{
    private int $txDepth = 0;

    public function __construct(private readonly Connection $connection) {}

    public static function portal(): self
    {
        return new self(Application::getConnection());
    }

    public function fetchAll(string $sql, array $params = []): array
    {
        $out = [];
        $result = $this->connection->query($this->bind($sql, $params));
        while ($row = $result->fetch()) {
            $out[] = $row;
        }

        return $out;
    }

    public function fetchOne(string $sql, array $params = []): ?array
    {
        return $this->fetchAll($sql, $params)[0] ?? null;
    }

    public function execute(string $sql, array $params = []): int
    {
        $this->connection->queryExecute($this->bind($sql, $params));

        return $this->connection->getAffectedRowsCount();
    }

    public function lastInsertId(): int
    {
        return (int) $this->connection->getInsertedId();
    }

    public function transaction(callable $fn): mixed
    {
        if ($this->txDepth > 0) {
            ++$this->txDepth;
            try {
                return $fn();
            } finally {
                --$this->txDepth;
            }
        }
        $this->connection->startTransaction();
        $this->txDepth = 1;
        try {
            $result = $fn();
            $this->connection->commitTransaction();

            return $result;
        } catch (\Throwable $e) {
            $this->connection->rollbackTransaction();
            throw $e;
        } finally {
            $this->txDepth = 0;
        }
    }

    public function isDuplicateKey(\Throwable $e): bool
    {
        return $e instanceof SqlQueryException
            && (str_contains($e->getMessage(), 'Duplicate entry') || str_contains($e->getDatabaseMessage(), '1062'));
    }

    /** @param list<scalar|null> $params */
    private function bind(string $sql, array $params): string
    {
        if ($params === []) {
            return $sql;
        }
        $helper = $this->connection->getSqlHelper();
        $parts = explode('?', $sql);
        if (\count($parts) - 1 !== \count($params)) {
            throw new \InvalidArgumentException('Число параметров не совпадает с плейсхолдерами');
        }
        $out = array_shift($parts);
        foreach ($params as $i => $value) {
            $out .= match (true) {
                $value === null => 'NULL',
                \is_bool($value) => $value ? '1' : '0',
                \is_int($value) => (string) $value,
                \is_float($value) => (string) $value,
                default => "'" . $helper->forSql((string) $value) . "'",
            } . $parts[$i];
        }

        return $out;
    }
}
