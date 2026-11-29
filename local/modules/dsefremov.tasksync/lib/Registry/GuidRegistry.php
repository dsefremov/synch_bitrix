<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Registry;

use Dsefremov\Tasksync\Clock\Hlc;

/**
 * Реестр GUID ↔ локальный ID (#13, ARCH.md 3.1). По ADR-004 это единственное место хранения GUID:
 * пользовательские поля UF_SYNC_UID не создаются и не читаются.
 */
interface GuidRegistry
{
    /** Поиск по GUID; GUID-псевдоним (после слияния дублей) разрешается в основной */
    public function findByGuid(string $guid): ?GuidRecord;

    public function findByLocal(string $entityType, int $localId): ?GuidRecord;

    /**
     * Локальная сущность без GUID получает новый (идемпотентно: повторный вызов вернёт ту же запись).
     * Копия задачи — другой LOCAL_ID, значит новая запись и новый GUID (ADR-005).
     */
    public function registerLocal(string $entityType, int $localId, string $originNode): GuidRecord;

    /**
     * Связать GUID со стороны пира с локальной сущностью (после создания при применении).
     * Идемпотентно для той же пары; другая пара — RegistryConflictException.
     */
    public function bind(string $guid, string $entityType, int $localId, string $originNode): GuidRecord;

    /** Надгробие: запись остаётся, STATE=deleted, метка удаления сохраняется */
    public function markDeleted(string $guid, Hlc $hlc, ?string $entityType = null, ?string $originNode = null): GuidRecord;

    /** Восстановление из корзины (ADR-003) */
    public function restore(string $guid): void;

    /** Слияние дубля: $aliasGuid отныне указывает на $mainGuid */
    public function addAlias(string $aliasGuid, string $mainGuid): void;
}
