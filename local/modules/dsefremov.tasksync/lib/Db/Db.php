<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Db;

/**
 * Минимальный доступ к БД для хранилищ модуля. Плейсхолдеры `?`; параметры — скаляры или null.
 * Реализации: PdoDb (тесты на SQLite, CLI) и Bitrix\BitrixDb (соединение портала).
 * SQL хранилищ переносимый (MySQL 8 и SQLite 3.41+): без ON DUPLICATE KEY и без LIMIT в UPDATE.
 */
interface Db
{
    /**
     * @param list<scalar|null> $params
     *
     * @return list<array<string, scalar|null>>
     */
    public function fetchAll(string $sql, array $params = []): array;

    /**
     * @param list<scalar|null> $params
     *
     * @return array<string, scalar|null>|null
     */
    public function fetchOne(string $sql, array $params = []): ?array;

    /**
     * @param list<scalar|null> $params
     *
     * @return int число затронутых строк
     */
    public function execute(string $sql, array $params = []): int;

    public function lastInsertId(): int;

    /**
     * @template T
     *
     * @param callable(): T $fn
     *
     * @return T
     */
    public function transaction(callable $fn): mixed;

    /** Нарушение уникального ключа в последнем исключении execute() */
    public function isDuplicateKey(\Throwable $e): bool;
}
