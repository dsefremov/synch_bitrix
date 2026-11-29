<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Initial;

/**
 * Поле UF_SYNC_UID на сущностях портала (TZ 3.1.2, #26). Модуль хранит GUID только в реестре (ADR-004):
 * поле не пишется, а его наличие и значения — аномалии в отчёте простановки.
 */
interface UfProbe
{
    public function exists(string $entityType): bool;

    /** @return array<int, string> локальный ID → непустое значение поля */
    public function values(string $entityType): array;
}
