<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Sync;

use Dsefremov\Tasksync\Conflict\FieldVersion;
use Dsefremov\Tasksync\Envelope\Envelope;

/**
 * Точка входа обработчиков событий портала: «локальная сущность изменилась» → запись в outbox (#15, #17).
 * Петли нет на двух уровнях (ARCH.md 3.2): флаг SyncContext (идёт применение входящего) и хеш состояния
 * (снимок совпадает с последним синхронизированным — это эхо, а не правка).
 * Изменившиеся поля сразу получают метку HLC: время правки фиксируется в момент события, а не отправки.
 */
final class ChangeRecorder
{
    public const RECORDED = 'recorded';
    public const SUPPRESSED = 'suppressed';
    public const ECHO = 'echo';
    public const IGNORED = 'ignored';
    public const PENDING_MATCH = 'pending_match';

    public function __construct(private readonly Node $node) {}

    /** @param int|null $actorId локальный ID автора изменения (ADR-018): на пире изменение применится от его имени */
    public function onLocalChange(string $entityType, int $localId, string $op = Envelope::OP_UPSERT, ?int $actorId = null): string
    {
        if (SyncContext::isApplying()) {
            return self::SUPPRESSED;
        }
        if (!$this->node->handlers->has($entityType)) {
            return self::IGNORED;
        }
        $handler = $this->node->handlers->get($entityType);
        $now = $this->node->now();
        if ($op !== Envelope::OP_DELETE && $this->node->registry->findByLocal($entityType, $localId) === null && $this->node->initial->isPending($entityType, $localId)) {
            return self::PENDING_MATCH; // кандидат нерешённой пары: не получает GUID и не отправляется (ARCH 3.12.6)
        }
        try {
            return $this->record($entityType, $localId, $op, $handler, $now, $actorId);
        } catch (PendingMatchException $e) {
            // ссылается на кандидата нерешённой пары: изменение отложено до решения (cli/initial.php resolve)
            $record = $this->node->registry->findByLocal($entityType, $localId);
            if ($record !== null) {
                $this->node->dirty->add($record->guid, $entityType, self::PENDING_MATCH, $now);
            }

            return self::PENDING_MATCH;
        }
    }

    private function record(string $entityType, int $localId, string $op, \Dsefremov\Tasksync\Entity\EntityHandler $handler, int $now, ?int $actorId): string
    {
        return $this->node->db->transaction(function () use ($entityType, $localId, $op, $handler, $now, $actorId): string {
            if ($op === Envelope::OP_DELETE) {
                $record = $this->node->registry->findByLocal($entityType, $localId);
                if ($record === null || $record->isDeleted()) {
                    return self::IGNORED;
                }
                $this->node->registry->markDeleted($record->guid, $this->node->clock->now());
                $this->node->outbox->enqueue($entityType, $record->guid, Envelope::OP_DELETE, $now, $actorId);

                return self::RECORDED;
            }
            $snapshot = $handler->snapshot($localId);
            if ($snapshot === null) {
                return self::IGNORED;
            }
            if ($op === Envelope::OP_RESTORE) {
                return $this->recordRestore($entityType, $localId, $snapshot, $handler->setFields(), $now, $actorId);
            }
            $record = $this->node->registry->registerLocal($entityType, $localId, $this->node->nodeId);
            if ($record->isDeleted()) {
                // правка удалённой сущности без restore не воскрешает её (удаление побеждает, ADR-003, ADR-011)
                return self::IGNORED;
            }
            if ($this->node->state->get($record->guid)->lastSyncedHash === self::fingerprint($snapshot)) {
                return self::ECHO;
            }
            self::stampChangedFields($this->node, $record->guid, $snapshot, $handler->setFields());
            $this->node->outbox->enqueue($entityType, $record->guid, Envelope::OP_UPSERT, $now, $actorId);

            return self::RECORDED;
        });
    }

    /**
     * Восстановление из корзины (ADR-011): своя метка HLC, надгробие снимается, все поля получают
     * метку восстановления — состояние после restore утверждается заново, а не «устаревает».
     *
     * @param array<string, mixed> $snapshot
     * @param list<string>         $setFields
     */
    private function recordRestore(string $entityType, int $localId, array $snapshot, array $setFields, int $now, ?int $actorId = null): string
    {
        $record = $this->node->registry->findByLocal($entityType, $localId);
        if ($record === null || !$record->isDeleted()) {
            // не было надгробия — обычная правка
            $record = $this->node->registry->registerLocal($entityType, $localId, $this->node->nodeId);
            self::stampChangedFields($this->node, $record->guid, $snapshot, $setFields);
            $this->node->outbox->enqueue($entityType, $record->guid, Envelope::OP_UPSERT, $now, $actorId);

            return self::RECORDED;
        }
        $hlc = $this->node->clock->now();
        $this->node->registry->restore($record->guid, $hlc);
        $known = $this->node->state->fields($record->guid);
        foreach ($snapshot as $field => $value) {
            if (\in_array($field, $setFields, true)) {
                $value = SetMerge::normalize($value);
                SetMerge::stamp($this->node, $record->guid, $field, $value);
            }
            $this->node->state->saveField($record->guid, $field, new FieldVersion(FieldVersion::hash($value), $hlc, $known[$field]->hlc ?? null));
        }
        $this->node->outbox->enqueue($entityType, $record->guid, Envelope::OP_RESTORE, $now, $actorId);

        return self::RECORDED;
    }

    /** @param array<string, mixed> $snapshot */
    public static function fingerprint(array $snapshot): string
    {
        ksort($snapshot);

        return FieldVersion::hash($snapshot);
    }

    /**
     * Новая метка HLC полям, значение которых отличается от FIELD_STATE. Поля-множества дополнительно
     * получают «добавить»/«убрать» по элементам (ADR-015), их хеш считается по каноническому порядку.
     *
     * @param array<string, mixed> $snapshot
     * @param list<string>         $setFields
     */
    public static function stampChangedFields(Node $node, string $guid, array $snapshot, array $setFields = []): void
    {
        $known = $node->state->fields($guid);
        foreach ($snapshot as $field => $value) {
            if (\in_array($field, $setFields, true)) {
                $value = SetMerge::normalize($value);
                SetMerge::stamp($node, $guid, $field, $value);
            }
            $hash = FieldVersion::hash($value);
            $previous = $known[$field] ?? null;
            if ($previous?->valueHash !== $hash) {
                // база — версия до правки; если её саму ещё не отправили, база сохраняется прежней
                $base = $previous === null ? null : ($previous->hlc->node === $node->nodeId && $previous->base !== null ? $previous->base : $previous->hlc);
                $node->state->saveField($guid, $field, new FieldVersion($hash, $node->clock->now(), $base));
            }
        }
    }
}
