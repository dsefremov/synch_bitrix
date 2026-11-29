<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Sync;

use Dsefremov\Tasksync\Envelope\Envelope;
use Dsefremov\Tasksync\Guid\Uuid;
use Dsefremov\Tasksync\Queue\OutboxEntry;
use Dsefremov\Tasksync\State\SyncState;

/**
 * «Заморозка» записи outbox: текущий снимок сущности → конверт с SEQ направления (#14, #15).
 * SEQ берётся из курсора out_seq в той же транзакции — номера идут без дыр.
 */
final class EnvelopeFactory
{
    public function __construct(private readonly Node $node) {}

    public function freeze(OutboxEntry $entry): OutboxEntry
    {
        if ($entry->isFrozen()) {
            return $entry;
        }
        $node = $this->node;

        return $node->db->transaction(function () use ($entry, $node): OutboxEntry {
            $handler = $node->handlers->get($entry->entityType);
            $record = $node->registry->findByGuid($entry->guid) ?? throw new \LogicException('GUID из outbox не найден в реестре');
            $op = $entry->op;
            $snapshot = null;
            if ($op === Envelope::OP_UPSERT) {
                $snapshot = $record->localId === null || $record->isDeleted() ? null : $handler->snapshot($record->localId);
                if ($snapshot === null) {
                    // сущности уже нет: отправляем удаление
                    $op = Envelope::OP_DELETE;
                    if (!$record->isDeleted()) {
                        $record = $node->registry->markDeleted($record->guid, $node->clock->now());
                    }
                }
            }
            $state = $node->state->get($record->guid);
            $fields = [];
            if ($snapshot !== null) {
                // правки мимо событий (прямые записи) тоже получают метку
                ChangeRecorder::stampChangedFields($node, $record->guid, $snapshot);
                $versions = $node->state->fields($record->guid);
                ksort($snapshot);
                foreach ($snapshot as $field => $value) {
                    $fields[$field] = ['v' => $value, 'hlc' => $versions[$field]->hlc];
                }
                $hlc = $node->clock->now();
            } else {
                $hlc = $record->hlcDeleted ?? $node->clock->now();
            }
            $version = $state->localVersion + 1;
            $node->state->save($record->guid, new SyncState(
                $version,
                $state->peerVersionSeen,
                $snapshot === null ? $state->lastSyncedHash : ChangeRecorder::fingerprint($snapshot),
            ));
            $seq = $node->cursors->next('out_seq');
            $envelope = new Envelope(
                Uuid::v4(),
                Envelope::opKey($entry->entityType, $record->guid, $op, $state->peerVersionSeen, $fields),
                $node->nodeId,
                $seq,
                $entry->entityType,
                $handler->schemaVersion(),
                $record->guid,
                $op,
                $state->peerVersionSeen,
                $version,
                $hlc,
                $fields,
                $snapshot === null ? [] : $handler->dependencies($snapshot),
            );

            return $node->outbox->freeze($entry->id, $seq, $envelope, $node->now());
        });
    }
}
