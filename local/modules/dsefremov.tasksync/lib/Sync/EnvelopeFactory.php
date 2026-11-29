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
            $ref = [];
            if ($op === Envelope::OP_RESTORE && ($record->isDeleted() || $record->hlcRestored === null)) {
                $op = $record->isDeleted() ? Envelope::OP_DELETE : Envelope::OP_UPSERT; // после restore снова удалили
            }
            if ($op === Envelope::OP_UPSERT || $op === Envelope::OP_RESTORE) {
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
                $setFields = $handler->setFields();
                ChangeRecorder::stampChangedFields($node, $record->guid, $snapshot, $setFields);
                $versions = $node->state->fields($record->guid);
                ksort($snapshot);
                foreach ($snapshot as $field => $value) {
                    // множество уходит состояниями элементов, а не списком (ADR-015)
                    $fields[$field] = ['v' => \in_array($field, $setFields, true) ? SetMerge::states($node, $record->guid, $field) : $value, 'hlc' => $versions[$field]->hlc];
                }
                $hlc = $node->clock->now();
                if ($op === Envelope::OP_RESTORE) {
                    // метка restore — момент восстановления; ссылка — снимаемое надгробие (ADR-011)
                    $hlc = $record->hlcRestored;
                    $ref = ['deleted_hlc' => (string) ($record->hlcDeleted ?? $record->hlcRestored)];
                }
            } else {
                $hlc = $record->hlcDeleted ?? $node->clock->now();
                // метка удаления в op_key: повторное удаление после restore — новая операция, а не дубль
                $ref = ['deleted_hlc' => (string) $hlc];
            }
            $version = $state->localVersion + 1;
            $node->state->save($record->guid, new SyncState(
                $version,
                $state->peerVersionSeen,
                $snapshot === null ? $state->lastSyncedHash : ChangeRecorder::fingerprint($snapshot),
            ));
            // автор изменения (ADR-018): GUID пользователя; неизвестного пир заменит техническим пользователем
            $actor = $entry->actorId === null ? null : (new NodeRefs($node))->guidOf('user', $entry->actorId);
            $seq = $node->cursors->next('out_seq');
            $envelope = new Envelope(
                Uuid::v4(),
                Envelope::opKey($entry->entityType, $record->guid, $op, $state->peerVersionSeen, $fields, $ref),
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
                [],
                $ref,
                $actor,
            );

            return $node->outbox->freeze($entry->id, $seq, $envelope, $node->now());
        });
    }

    /**
     * Служебный конверт gap (ADR-012): тот же seq, свой event_id, ссылка на событие, которое не будет
     * доставлено. Получатель сдвигает applied_seq и ставит GUID в список «грязных» для сверки.
     */
    public function gap(OutboxEntry $entry, string $gapEventId, string $reason): Envelope
    {
        if ($entry->seq === null || $entry->eventId === null) {
            throw new \LogicException('gap только для замороженной записи');
        }
        $ref = ['event_id' => $entry->eventId, 'reason' => mb_substr($reason, 0, 200)];

        return new Envelope(
            $gapEventId,
            Envelope::opKey($entry->entityType, $entry->guid, Envelope::OP_GAP, 0, [], $ref),
            $this->node->nodeId,
            $entry->seq,
            $entry->entityType,
            1,
            $entry->guid,
            Envelope::OP_GAP,
            0,
            1,
            $this->node->clock->now(),
            [],
            [],
            [],
            $ref,
        );
    }
}
