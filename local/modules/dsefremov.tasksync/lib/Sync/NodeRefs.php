<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Sync;

use Dsefremov\Tasksync\Entity\ContentAddressedHandler;
use Dsefremov\Tasksync\Entity\LineageHandler;
use Dsefremov\Tasksync\Entity\RefResolver;
use Dsefremov\Tasksync\Envelope\Envelope;
use Dsefremov\Tasksync\Registry\GuidRecord;

/**
 * Ссылки по GUID через реестр узла. Неизвестная модулю сущность (пользователь, группа, родительская
 * задача) получает GUID и ставится в outbox сразу — раньше ссылающейся записи, поэтому её seq меньше
 * и получатель применяет её первой (иначе конверт задачи ждёт в parked).
 */
final class NodeRefs implements RefResolver
{
    public function __construct(private readonly Node $node) {}

    public function guidOf(string $entityType, int $localId): ?string
    {
        if ($localId <= 0 || !$this->node->handlers->has($entityType)) {
            return null;
        }
        $record = $this->node->registry->findByLocal($entityType, $localId);
        if ($record !== null) {
            $this->rememberLineage($record->guid, $entityType, $localId);

            return $record->guid;
        }
        $readOnly = SyncContext::refsReadOnly();
        if (!$readOnly && $this->node->initial->isPending($entityType, $localId)) {
            // кандидат нерешённой пары первичной выгрузки: GUID не выдаётся, зависящие ждут решения (ARCH 3.12.6)
            throw new PendingMatchException(sprintf('%s #%d ждёт решения по неоднозначной паре первичной выгрузки', $entityType, $localId));
        }
        $handler = $this->node->handlers->get($entityType);
        if ($handler->snapshot($localId) === null) {
            return null; // системный пользователь и т. п. — не синхронизируется
        }
        $copyOf = $readOnly ? null : $this->copyOf($entityType, $localId);
        if ($copyOf !== null) {
            return $copyOf;
        }
        if ($handler instanceof ContentAddressedHandler) {
            // копия известного файла (вложение в чат копирует файл в папку чата) — GUID оригинала, без дубля
            foreach ($handler->sameContent($localId) as $other) {
                $known = $this->node->registry->findByLocal($entityType, $other);
                if ($known !== null && !$known->isDeleted()) {
                    $this->rememberLineage($known->guid, $entityType, $localId);

                    return $known->guid;
                }
            }
        }
        if ($readOnly) {
            return self::localRef($entityType, $localId); // сопоставление: без GUID, ссылка «только этого стенда»
        }
        $record = $this->node->registry->registerLocal($entityType, $localId, $this->node->nodeId);
        $this->rememberLineage($record->guid, $entityType, $localId);
        $this->node->outbox->enqueue($entityType, $record->guid, Envelope::OP_UPSERT, $this->node->now());

        return $record->guid;
    }

    /**
     * ADR-032: копия, которую портал сделал сам (Диск 26.1800 копирует уже прикреплённый файл при прикреплении
     * к другой задаче и в папку чата), — по данным портала (b_file_duplicate), не по имени — получает GUID
     * исходника. Своей записи у копии нет; если исходник удалён физически, GUID переходит на живую копию
     * (relink, как у принятой сущности, ADR-017 «без перепривязки» — GUID тот же). Каноническим считается GUID,
     * выданный стендом 1 (primary_node), затем — раньше других попавший в линию.
     */
    public function copyOf(string $entityType, int $localId): ?string
    {
        $handler = $this->node->handlers->has($entityType) ? $this->node->handlers->get($entityType) : null;
        if (!$handler instanceof LineageHandler) {
            return null;
        }
        $keys = $handler->lineage($localId);
        $candidates = [];
        foreach ($this->node->fileLineage->guids($keys) as $guid) {
            $record = $this->node->registry->findByGuid($guid);
            if ($record !== null && !$record->isDeleted() && $record->entityType === $entityType && $record->localId !== $localId) {
                $candidates[] = $record;
            }
        }
        usort($candidates, fn(GuidRecord $x, GuidRecord $y): int => ($y->originNode === $this->node->primaryNode) <=> ($x->originNode === $this->node->primaryNode));
        foreach ($candidates as $record) {
            if ($record->localId === null || !$handler->exists($record->localId)) {
                $record = $this->node->registry->relink($record->guid, $localId); // исходник стёрт — GUID у живой копии
            }
            $this->node->fileLineage->remember($record->guid, $keys);

            return $record->guid;
        }

        return null;
    }

    /** Запомнить линию файла под его GUID (ADR-032): копия найдёт исходник и после его удаления */
    public function rememberLineage(string $guid, string $entityType, int $localId): void
    {
        $handler = $this->node->handlers->has($entityType) ? $this->node->handlers->get($entityType) : null;
        if ($handler instanceof LineageHandler) {
            $this->node->fileLineage->remember($guid, $handler->lineage($localId));
        }
    }

    /** Ссылка на локальный элемент без GUID (только при сопоставлении): с GUID пира не совпадёт никогда */
    public static function localRef(string $entityType, int $localId): string
    {
        return 'local:' . $entityType . ':' . $localId;
    }

    public function localIdOf(string $guid): ?int
    {
        $record = $this->node->registry->findByGuid($guid);
        if ($record === null || $record->isDeleted()) {
            return null;
        }
        $handler = $this->node->handlers->has($record->entityType) ? $this->node->handlers->get($record->entityType) : null;
        if ($handler instanceof LineageHandler && ($record->localId === null || !$handler->exists($record->localId))) {
            // ADR-032: исходник стёрт, живая копия той же линии — теперь локальная сущность этого GUID
            foreach ($handler->byLineage($this->node->fileLineage->keys($record->guid)) as $copy) {
                if ($this->node->registry->findByLocal($record->entityType, $copy) === null) {
                    return $this->node->registry->relink($record->guid, $copy)->localId;
                }
            }
        }

        return $record->localId;
    }

    public function changed(string $entityType, int $localId): void
    {
        $record = $this->node->registry->findByLocal($entityType, $localId);
        if ($record !== null && !$record->isDeleted()) {
            $this->node->outbox->enqueue($entityType, $record->guid, Envelope::OP_UPSERT, $this->node->now());
        }
    }
}
