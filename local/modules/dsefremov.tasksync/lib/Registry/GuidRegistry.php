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

    /**
     * Надгробие: запись остаётся, STATE=deleted, метка удаления сохраняется. Удаление не новее
     * последнего восстановления (HLC_RESTORED) устарело и ничего не меняет (ADR-011).
     */
    public function markDeleted(string $guid, Hlc $hlc, ?string $entityType = null, ?string $originNode = null): GuidRecord;

    /**
     * Снять надгробие операцией restore со своей меткой (ADR-011): только если $hlc новее HLC_DELETED.
     * HLC_DELETED остаётся для истории, HLC_RESTORED = $hlc. Возвращает false, если удаление новее.
     */
    public function restore(string $guid, Hlc $hlc): bool;

    /** Перепривязать GUID к новой локальной сущности (старая исчезла физически, восстановлена заново) */
    public function relink(string $guid, int $localId): GuidRecord;

    /** Слияние дубля: $aliasGuid отныне указывает на $mainGuid */
    public function addAlias(string $aliasGuid, string $mainGuid): void;

    /** Основной GUID для псевдонима (сам GUID, если он не псевдоним), ADR-017 */
    public function canonical(string $guid): string;

    /** Локальный GUID уступает каноническому: ключ записи меняется, прежний GUID — псевдоним (ADR-017) */
    public function rekey(string $oldGuid, string $canonicalGuid): GuidRecord;
}
