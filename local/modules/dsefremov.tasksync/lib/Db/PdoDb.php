<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Db;

final class PdoDb implements Db
{
    private int $txDepth = 0;

    public function __construct(private readonly \PDO $pdo)
    {
        $this->pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $this->pdo->setAttribute(\PDO::ATTR_DEFAULT_FETCH_MODE, \PDO::FETCH_ASSOC);
    }

    public static function sqliteMemory(): self
    {
        return new self(new \PDO('sqlite::memory:'));
    }

    public function pdo(): \PDO
    {
        return $this->pdo;
    }

    public function fetchAll(string $sql, array $params = []): array
    {
        $st = $this->pdo->prepare($sql);
        $st->execute($params);
        /** @var list<array<string, scalar|null>> $rows */
        $rows = $st->fetchAll(\PDO::FETCH_ASSOC);

        return $rows;
    }

    public function fetchOne(string $sql, array $params = []): ?array
    {
        return $this->fetchAll($sql, $params)[0] ?? null;
    }

    public function execute(string $sql, array $params = []): int
    {
        $st = $this->pdo->prepare($sql);
        $st->execute($params);

        return $st->rowCount();
    }

    public function lastInsertId(): int
    {
        return (int) $this->pdo->lastInsertId();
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
        $this->pdo->beginTransaction();
        $this->txDepth = 1;
        try {
            $result = $fn();
            $this->pdo->commit();

            return $result;
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        } finally {
            $this->txDepth = 0;
        }
    }

    public function isDuplicateKey(\Throwable $e): bool
    {
        // SQLSTATE 23000: integrity constraint violation (MySQL 1062, SQLite UNIQUE)
        return $e instanceof \PDOException && $e->getCode() === '23000';
    }
}
