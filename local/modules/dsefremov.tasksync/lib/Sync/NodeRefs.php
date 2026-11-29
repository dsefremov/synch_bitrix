<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Sync;

use Dsefremov\Tasksync\Entity\ContentAddressedHandler;
use Dsefremov\Tasksync\Entity\RefResolver;
use Dsefremov\Tasksync\Envelope\Envelope;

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
        if ($handler instanceof ContentAddressedHandler) {
            // копия известного файла (вложение в чат копирует файл в папку чата) — GUID оригинала, без дубля
            foreach ($handler->sameContent($localId) as $other) {
                $known = $this->node->registry->findByLocal($entityType, $other);
                if ($known !== null && !$known->isDeleted()) {
                    return $known->guid;
                }
            }
        }
        if ($readOnly) {
            return self::localRef($entityType, $localId); // сопоставление: без GUID, ссылка «только этого стенда»
        }
        $record = $this->node->registry->registerLocal($entityType, $localId, $this->node->nodeId);
        $this->node->outbox->enqueue($entityType, $record->guid, Envelope::OP_UPSERT, $this->node->now());

        return $record->guid;
    }

    /** Ссылка на локальный элемент без GUID (только при сопоставлении): с GUID пира не совпадёт никогда */
    public static function localRef(string $entityType, int $localId): string
    {
        return 'local:' . $entityType . ':' . $localId;
    }

    public function localIdOf(string $guid): ?int
    {
        $record = $this->node->registry->findByGuid($guid);

        return $record === null || $record->isDeleted() ? null : $record->localId;
    }

    public function changed(string $entityType, int $localId): void
    {
        $record = $this->node->registry->findByLocal($entityType, $localId);
        if ($record !== null && !$record->isDeleted()) {
            $this->node->outbox->enqueue($entityType, $record->guid, Envelope::OP_UPSERT, $this->node->now());
        }
    }
}
