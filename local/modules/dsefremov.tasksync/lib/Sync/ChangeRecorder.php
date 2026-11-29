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

    public function __construct(private readonly Node $node) {}

    public function onLocalChange(string $entityType, int $localId, string $op = Envelope::OP_UPSERT): string
    {
        if (SyncContext::isApplying()) {
            return self::SUPPRESSED;
        }
        if (!$this->node->handlers->has($entityType)) {
            return self::IGNORED;
        }
        $handler = $this->node->handlers->get($entityType);
        $now = $this->node->now();

        return $this->node->db->transaction(function () use ($entityType, $localId, $op, $handler, $now): string {
            if ($op === Envelope::OP_DELETE) {
                $record = $this->node->registry->findByLocal($entityType, $localId);
                if ($record === null || $record->isDeleted()) {
                    return self::IGNORED;
                }
                $this->node->registry->markDeleted($record->guid, $this->node->clock->now());
                $this->node->outbox->enqueue($entityType, $record->guid, Envelope::OP_DELETE, $now);

                return self::RECORDED;
            }
            $snapshot = $handler->snapshot($localId);
            if ($snapshot === null) {
                return self::IGNORED;
            }
            $record = $this->node->registry->registerLocal($entityType, $localId, $this->node->nodeId);
            if ($record->isDeleted()) {
                // правка удалённой сущности не воскрешает её (удаление побеждает, ADR-003)
                return self::IGNORED;
            }
            if ($this->node->state->get($record->guid)->lastSyncedHash === self::fingerprint($snapshot)) {
                return self::ECHO;
            }
            self::stampChangedFields($this->node, $record->guid, $snapshot);
            $this->node->outbox->enqueue($entityType, $record->guid, Envelope::OP_UPSERT, $now);

            return self::RECORDED;
        });
    }

    /** @param array<string, mixed> $snapshot */
    public static function fingerprint(array $snapshot): string
    {
        ksort($snapshot);

        return FieldVersion::hash($snapshot);
    }

    /**
     * Новая метка HLC полям, значение которых отличается от FIELD_STATE.
     *
     * @param array<string, mixed> $snapshot
     */
    public static function stampChangedFields(Node $node, string $guid, array $snapshot): void
    {
        $known = $node->state->fields($guid);
        foreach ($snapshot as $field => $value) {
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
