<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Entity;

/**
 * Сущность с происхождением по данным портала (ADR-032, файл Диска): копия, которую портал делает сам
 * (Диск при прикреплении уже прикреплённого файла), — та же сущность, что исходник, и получает его GUID.
 */
interface LineageHandler extends EntityHandler
{
    /** @return list<int> ключи линии локальной сущности (пусто — происхождение неизвестно) */
    public function lineage(int $localId): array;

    /**
     * @param list<int> $keys
     *
     * @return list<int> живые локальные сущности этих линий
     */
    public function byLineage(array $keys): array;

    /** Локальная сущность ещё есть (не удалена физически и не в корзине) */
    public function exists(int $localId): bool;

    /** Имя локальной сущности (наследник GUID выбирается с тем же именем, без лишнего переименования у пира) */
    public function name(int $localId): ?string;
}
