<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Sync;

use Dsefremov\Tasksync\Clock\FutureEventException;
use Dsefremov\Tasksync\Clock\Hlc;
use Dsefremov\Tasksync\Conflict\FieldVersion;
use Dsefremov\Tasksync\Conflict\Resolution;
use Dsefremov\Tasksync\Conflict\SqlConflictLog;
use Dsefremov\Tasksync\Entity\DeferredContentHandler;
use Dsefremov\Tasksync\Entity\DependencyUnavailableException;
use Dsefremov\Tasksync\Entity\EntityHandler;
use Dsefremov\Tasksync\Entity\GuidAwareHandler;
use Dsefremov\Tasksync\Entity\MatchingHandler;
use Dsefremov\Tasksync\Entity\OwnerDeletedException;
use Dsefremov\Tasksync\Entity\PermanentApplyException;
use Dsefremov\Tasksync\Entity\PreservedOnMatch;
use Dsefremov\Tasksync\Entity\UnknownEntityTypeException;
use Dsefremov\Tasksync\Envelope\Envelope;
use Dsefremov\Tasksync\Envelope\EnvelopeException;
use Dsefremov\Tasksync\Guid\Uuid;
use Dsefremov\Tasksync\Observe\SqlSignalLog;
use Dsefremov\Tasksync\Queue\SqlDirtyList;
use Dsefremov\Tasksync\Queue\SqlInbox;
use Dsefremov\Tasksync\Registry\GuidRecord;
use Dsefremov\Tasksync\Registry\RegistryConflictException;
use Dsefremov\Tasksync\Registry\SqlGuidRegistry;
use Dsefremov\Tasksync\State\SyncState;

/**
 * Приём пакета со второго стенда (#14, #15, #17, #18). Для каждого конверта:
 * дедупликация по event_id и op_key → проверка схемы и часов → зависимости → пополевой LWW,
 * «удаление побеждает» (для параллельных правок), restore по метке (ADR-011), gap (ADR-012) →
 * применение под флагом подавления → запись в inbox → сдвиг applied_seq.
 */
final class Receiver
{
    public const SIGNAL_GUID_COLLISION = 'guid_collision';
    /** Ошибка, которую стоит повторить (не пишется в inbox, отправитель повторит доставку) */
    public const RETRY = 'retry';
    /** «поле» журнала конфликтов для отклонённого восстановления */
    public const RESTORE_FIELD = '_restore';

    /** @var list<string> журнал приёма (неизвестные поля и т.п.) */
    public array $log = [];

    public function __construct(private readonly Node $node) {}

    /**
     * @param array<mixed> $request {envelopes: list<конверт>}
     *
     * @return array{node: string, applied_seq: int, results: list<array<string, mixed>>}
     */
    public function receive(array $request): array
    {
        $results = [];
        $envelopes = $request['envelopes'] ?? null;
        if (!\is_array($envelopes) || !array_is_list($envelopes)) {
            throw new EnvelopeException('envelopes: ожидается список');
        }
        foreach ($envelopes as $i => $raw) {
            if (!\is_array($raw)) {
                $results[] = ['index' => $i, 'status' => SqlInbox::FAILED, 'error' => 'конверт не объект'];
                continue;
            }
            $results[] = $this->receiveOne($raw);
        }
        // зависимость пришла в той же пачке позже ждущего её события (догонка ставит её с бо́льшим SEQ):
        // повторить parked сразу, а не через паузу отправителя; пока есть продвижение
        do {
            $progress = false;
            foreach ($results as $i => $r) {
                if (($r['status'] ?? null) === SqlInbox::PARKED && \is_array($envelopes[$i] ?? null)) {
                    $again = $this->receiveOne($envelopes[$i]);
                    if (($again['status'] ?? null) !== SqlInbox::PARKED) {
                        $results[$i] = $again;
                        $progress = true;
                    }
                }
            }
        } while ($progress);

        return [
            'node' => $this->node->nodeId,
            'applied_seq' => $this->node->cursors->get(Node::cursor('applied_seq', $this->node->peerNodeId)),
            'results' => $results,
        ];
    }

    /**
     * @param array<mixed> $raw
     *
     * @return array<string, mixed>
     */
    public function receiveOne(array $raw): array
    {
        $unknown = [];
        try {
            $e = Envelope::fromArray($raw, $unknown);
        } catch (EnvelopeException $ex) {
            $eventId = \is_string($raw['event_id'] ?? null) ? $raw['event_id'] : null;

            return ['event_id' => $eventId, 'status' => SqlInbox::FAILED, 'error' => $ex->getMessage()];
        }
        if ($unknown !== []) {
            $this->log[] = sprintf('%s: неизвестные поля конверта проигнорированы: %s', $e->eventId, implode(', ', $unknown));
        }
        $base = ['event_id' => $e->eventId, 'seq' => $e->seq];
        if ($e->originNode !== $this->node->peerNodeId) {
            return $base + ['status' => SqlInbox::FAILED, 'error' => 'origin_node не совпадает с пиром'];
        }
        $seen = $this->node->inbox->find($e->eventId);
        if ($seen !== null && \in_array($seen['status'], SqlInbox::FINAL, true)) {
            $stored = [];
            foreach ($seen['result'] as $k => $v) {
                $stored[(string) $k] = $v;
            }

            return $base + ['status' => $seen['status'], 'duplicate' => true] + $stored;
        }
        $now = $this->node->now();
        try {
            $outcome = $this->node->db->transaction(function () use ($e, $now): array {
                if ($e->op === Envelope::OP_GAP) {
                    $outcome = $this->applyGap($e, $now);
                    $this->node->inbox->record($e, SqlInbox::SKIPPED, array_diff_key($outcome, ['status' => 1]), [], $now);
                    $cursor = Node::cursor('applied_seq', $this->node->peerNodeId);
                    $this->node->cursors->advance($cursor, $this->node->inbox->contiguousApplied($e->originNode, $this->node->cursors->get($cursor)));

                    return $outcome;
                }
                $handler = $this->node->handlers->get($e->entityType);
                if (!\in_array($e->entitySchemaVersion, $handler->supportedSchemaVersions(), true)) {
                    throw new EnvelopeException(sprintf('entity_schema_version %d не поддерживается для %s', $e->entitySchemaVersion, $e->entityType));
                }
                if ($this->node->inbox->opKeyApplied($e->opKey)) {
                    $outcome = ['status' => SqlInbox::SKIPPED, 'reason' => 'op_key уже применён'];
                } else {
                    $outcome = $this->apply($e);
                }
                /** @var list<string> $waiting */
                $waiting = $outcome['waiting_for'] ?? [];
                $status = \is_string($outcome['status'] ?? null) ? $outcome['status'] : SqlInbox::FAILED;
                $this->node->inbox->record($e, $status, array_diff_key($outcome, ['status' => 1, 'waiting_for' => 1]), $waiting, $now);
                if (\in_array($status, [SqlInbox::APPLIED, SqlInbox::SKIPPED, SqlInbox::CONFLICT], true)) {
                    // сущность пришла после gap — дозагрузка состоялась, из списка сверки её можно снять (#28)
                    $this->node->dirty->removeIfReason($e->guid, SqlDirtyList::REASON_GAP);
                }
                $cursor = Node::cursor('applied_seq', $this->node->peerNodeId);
                $this->node->cursors->advance($cursor, $this->node->inbox->contiguousApplied($e->originNode, $this->node->cursors->get($cursor)));

                return $outcome;
            });
        } catch (OwnerDeletedException $ex) {
            // удаление владельца побеждает (ADR-003): правка дочерней сущности — в журнал, конверт закрыт
            $outcome = ['status' => SqlInbox::SKIPPED, 'action' => 'ignored_deleted', 'reason' => $ex->getMessage()];
            $this->node->db->transaction(function () use ($e, $ex, $now): void {
                foreach ($e->fields as $name => $f) {
                    $this->node->conflicts->record($e->guid, $e->entityType, $name, SqlConflictLog::RULE_DELETE_WINS, $e->hlc, $f['hlc'], $f['v']);
                }
                $this->node->inbox->record($e, SqlInbox::SKIPPED, ['action' => 'ignored_deleted', 'reason' => $ex->getMessage()], [], $now);
                $cursor = Node::cursor('applied_seq', $this->node->peerNodeId);
                $this->node->cursors->advance($cursor, $this->node->inbox->contiguousApplied($e->originNode, $this->node->cursors->get($cursor)));
            });

            return $base + $outcome;
        } catch (DependencyUnavailableException $ex) {
            // зависимость сейчас не создать (лимит…): отправитель подождёт без расхода попыток (ADR-019)
            $first = $seen === null || $seen['status'] !== SqlInbox::WAITING_DEP;
            if ($first) {
                $this->node->signal($ex->signalCode, $ex->getMessage());
            }
            $this->node->db->transaction(function () use ($e, $ex, $now): void {
                $this->node->inbox->record($e, SqlInbox::WAITING_DEP, ['error' => $ex->getMessage()], [], $now);
            });

            return $base + ['status' => SqlInbox::WAITING_DEP, 'error' => $ex->getMessage()];
        } catch (EnvelopeException|UnknownEntityTypeException|RegistryConflictException|FutureEventException|PermanentApplyException $ex) {
            $outcome = ['status' => SqlInbox::FAILED, 'error' => $ex->getMessage()];
            if ($ex instanceof PermanentApplyException) {
                $this->node->signal($ex->signalCode, $ex->getMessage());
            }
            // код и имя — для пометки зависящих сообщений («вложение не синхронизировано», этап 4, п. 1)
            $result = ['error' => $outcome['error']];
            if ($ex instanceof PermanentApplyException) {
                $result['code'] = $ex->signalCode;
            }
            if (\is_string($e->fields['NAME']['v'] ?? null)) {
                $result['title'] = $e->fields['NAME']['v'];
            }
            $this->node->db->transaction(function () use ($e, $result, $now): void {
                $this->node->inbox->record($e, SqlInbox::FAILED, $result, [], $now);
                $cursor = Node::cursor('applied_seq', $this->node->peerNodeId);
                $this->node->cursors->advance($cursor, $this->node->inbox->contiguousApplied($e->originNode, $this->node->cursors->get($cursor)));
            });
        } catch (\Throwable $ex) {
            $this->log[] = sprintf('%s: временная ошибка: %s', $e->eventId, $ex->getMessage());

            return $base + ['status' => self::RETRY, 'error' => 'временная ошибка получателя'];
        }

        return $base + $outcome;
    }

    /** @return array<string, mixed> */
    private function apply(Envelope $e): array
    {
        $handler = $this->node->handlers->get($e->entityType);
        // часы: самая поздняя метка конверта (будущее > 10 мин — отказ, расхождение > 5 с — сигнал)
        $latest = $e->hlc;
        foreach ($e->fields as $f) {
            if ($f['hlc']->compareTime($latest) > 0) {
                $latest = $f['hlc'];
            }
        }
        $this->node->clock->receive($latest);
        $e = $this->canonicalize($e);

        $missing = [];
        $unavailable = false;
        foreach ($e->dependsOn as $dep) {
            $r = $this->node->registry->findByGuid($dep);
            if ($r === null || $r->localId === null) {
                $missing[] = $dep;
                // зависимость уже приходила, но её нельзя создать — ждать её у отправителя без попыток (ADR-019)
                $unavailable = $unavailable || \in_array($this->node->inbox->latestStatusForGuid($dep), [SqlInbox::WAITING_DEP, SqlInbox::FAILED], true);
            }
        }
        if ($e->op === Envelope::OP_UPSERT && $this->node->registry->findByGuid($e->guid) === null) {
            $pair = $this->node->initial->candidate($e->entityType, $e->guid);
            if ($pair !== null && \in_array($pair['status'], [\Dsefremov\Tasksync\Initial\SqlInitialStore::OPEN, \Dsefremov\Tasksync\Initial\SqlInitialStore::DEFER, \Dsefremov\Tasksync\Initial\SqlInitialStore::LINK], true)) {
                // неоднозначная пара первичной выгрузки (ARCH 3.12.6): не создавать дубль, ждать решения
                return ['status' => SqlInbox::WAITING_DEP, 'waiting_for' => [$e->guid], 'error' => 'неоднозначная пара первичной выгрузки ждёт решения'];
            }
        }
        if ($missing !== []) {
            return $unavailable
                ? ['status' => SqlInbox::WAITING_DEP, 'waiting_for' => $missing, 'error' => 'зависимость ' . implode(', ', $missing) . ' здесь сейчас не создать']
                : ['status' => SqlInbox::PARKED, 'waiting_for' => $missing];
        }
        // автор изменения (ADR-018): известен по GUID — применяем от его имени, иначе — от технического пользователя
        $actor = null;
        if ($e->actor !== null) {
            $r = $this->node->registry->findByGuid($e->actor);
            $actor = $r !== null && !$r->isDeleted() ? $r->localId : null;
        }
        $run = fn(): array => SyncContext::applying(fn(): array => match ($e->op) {
            Envelope::OP_DELETE => $this->applyDelete($e, $handler),
            Envelope::OP_RESTORE => $this->applyRestore($e, $handler),
            default => $this->applyUpsert($e, $handler),
        });

        return $this->node->actAs === null ? $run() : ($this->node->actAs)($actor, $run);
    }

    /**
     * ADR-017: GUID-псевдонимы заменяются каноническими — в ключе конверта, зависимостях и значениях полей
     * (ссылки на пользователей/группы/задачи, элементы множеств). Первое разрешение по псевдониму — сигнал info.
     */
    private function canonicalize(Envelope $e): Envelope
    {
        $deps = [];
        foreach ($e->dependsOn as $dep) {
            $deps[] = $this->canonicalGuid($dep);
        }
        $fields = [];
        foreach ($e->fields as $name => $f) {
            $fields[$name] = ['v' => $this->canonicalValue($f['v']), 'hlc' => $f['hlc']];
        }

        return $e->withGuids($this->canonicalGuid($e->guid), $deps, $fields, $e->actor === null ? null : $this->canonicalGuid($e->actor));
    }

    private function canonicalValue(mixed $v): mixed
    {
        if (\is_string($v)) {
            return $this->canonicalGuid($v);
        }
        if (\is_array($v)) {
            foreach ($v as $k => $item) {
                $v[$k] = $this->canonicalValue($item);
            }
        }

        return $v;
    }

    private function canonicalGuid(string $guid): string
    {
        if (!Uuid::isValid($guid)) {
            return $guid;
        }
        $main = $this->node->registry->canonical($guid);
        if ($main !== $guid) {
            $key = 'alias_seen:' . substr(SqlGuidRegistry::hex($guid), 0, 24);
            if ($this->node->cursors->get($key) === 0) {
                $this->node->cursors->set($key, 1);
                $this->node->signal(SqlSignalLog::GUID_ALIAS, sprintf('ссылка по GUID-псевдониму %s разрешена в канонический %s (ADR-017)', $guid, $main));
            }
        }

        return $main;
    }

    /**
     * gap (ADR-012): событие с этим seq не будет доставлено (dead или отказ пачки у отправителя).
     * Водяной знак идёт дальше, GUID — в список «грязных» (уровень 1, сверка дозагрузит), сигнал в журнал.
     *
     * @return array<string, mixed>
     */
    private function applyGap(Envelope $e, int $now): array
    {
        $original = $e->ref['event_id'] ?? '';
        $seen = $this->node->inbox->find($original);
        if ($seen !== null && \in_array($seen['status'], SqlInbox::FINAL, true)) {
            return ['status' => SqlInbox::SKIPPED, 'action' => 'gap', 'reason' => 'событие уже получено'];
        }
        // запись, ждавшая зависимость (parked), больше не придёт — закрываем её
        $this->node->inbox->closeParked($original, $now);
        $this->node->dirty->add($e->guid, $e->entityType, SqlDirtyList::REASON_GAP, $now);
        $this->node->signal(SqlSignalLog::GAP_RECEIVED, sprintf(
            'seq %d от %s закрыт gap: событие %s (%s %s) не будет доставлено (%s); GUID в списке сверки',
            $e->seq,
            $e->originNode,
            $original,
            $e->entityType,
            $e->guid,
            $e->ref['reason'] ?? '-',
        ));

        return ['status' => SqlInbox::SKIPPED, 'action' => 'gap'];
    }

    /**
     * restore (ADR-011): надгробие снимается, только если метка restore новее метки удаления; иначе
     * побеждает более позднее удаление (в журнал). Затем состояние применяется как upsert.
     *
     * @return array<string, mixed>
     */
    private function applyRestore(Envelope $e, EntityHandler $handler): array
    {
        $record = $this->node->registry->findByGuid($e->guid);
        if ($record !== null && $record->isDeleted()) {
            $deletedAt = $record->hlcDeleted ?? new Hlc(0, 0, $this->node->nodeId);
            if (!$this->node->registry->restore($record->guid, $e->hlc)) {
                $this->node->conflicts->record($record->guid, $e->entityType, self::RESTORE_FIELD, SqlConflictLog::RULE_DELETE_WINS, $deletedAt, $e->hlc, $e->ref['deleted_hlc'] ?? null);

                return ['status' => SqlInbox::CONFLICT, 'action' => 'restore_rejected', 'conflicts' => 1];
            }
            $inBin = $record->localId !== null && $handler->restore($record->localId);
            $result = $this->applyUpsert($e, $handler);
            $result['action'] = $inBin ? 'restored' : 'restored_recreated';
            if ($result['status'] === SqlInbox::SKIPPED) {
                $result['status'] = SqlInbox::APPLIED;
            }

            return $result;
        }
        // надгробия здесь нет (удаление ещё не доехало или не было): обычное применение; метка restore
        // запоминается, чтобы опоздавшее более раннее удаление было отброшено
        $result = $this->applyUpsert($e, $handler);
        $this->node->registry->restore($e->guid, $e->hlc);

        return $result;
    }

    /** @return array<string, mixed> */
    private function applyDelete(Envelope $e, EntityHandler $handler): array
    {
        $record = $this->node->registry->findByGuid($e->guid);
        if ($record === null) {
            $this->node->registry->markDeleted($e->guid, $e->hlc, $e->entityType, $e->originNode);

            return ['status' => SqlInbox::APPLIED, 'action' => 'tombstone'];
        }
        if ($record->isDeleted()) {
            $this->node->registry->markDeleted($record->guid, $e->hlc);

            return ['status' => SqlInbox::SKIPPED, 'reason' => 'уже удалено'];
        }
        if ($record->hlcRestored !== null && $e->hlc->compare($record->hlcRestored) <= 0) {
            // это удаление уже снято восстановлением с более поздней меткой (ADR-011)
            return ['status' => SqlInbox::SKIPPED, 'reason' => 'удаление старше восстановления'];
        }
        // «удаление побеждает правку» — только для параллельных правок (ADR-011): локальная правка этого
        // стенда, которую пир при удалении не видел (не доставлена или сделана позже метки удаления)
        $conflicts = 0;
        $unsent = $this->node->outbox->hasUnsent($record->guid);
        $snapshot = $record->localId === null ? null : $handler->snapshot($record->localId);
        foreach ($this->node->state->fields($record->guid) as $field => $version) {
            if ($version->hlc->node === $this->node->nodeId && ($unsent || $version->hlc->compareTime($e->hlc) > 0)) {
                $this->node->conflicts->record($record->guid, $e->entityType, $field, SqlConflictLog::RULE_DELETE_WINS, $e->hlc, $version->hlc, $snapshot[$field] ?? null);
                ++$conflicts;
            }
        }
        if ($record->localId !== null) {
            $handler->delete($record->localId);
        }
        $this->node->registry->markDeleted($record->guid, $e->hlc);
        $this->rememberPeerVersion($record->guid, $e, null);

        return ['status' => $conflicts > 0 ? SqlInbox::CONFLICT : SqlInbox::APPLIED, 'action' => 'deleted', 'conflicts' => $conflicts];
    }

    /**
     * Сопоставление до автосоздания (#20): найденная по правилам сущность получает GUID пира. Если она уже
     * связана с другим GUID — ручное разрешение (алиасы GUID в v1 отложены), конверт failed, сигнал.
     *
     * @param array<string, mixed> $incoming
     */
    private function matchExisting(Envelope $e, MatchingHandler $handler, array $incoming): ?GuidRecord
    {
        $candidates = array_values(array_unique($handler->match($incoming)));
        if ($candidates === []) {
            return null; // автосоздание
        }
        if (\count($candidates) > 1) {
            throw new PermanentApplyException(SqlSignalLog::MATCH_AMBIGUOUS, sprintf(
                '%s %s: по правилам сопоставления %d кандидатов (#%s) — нужно ручное разрешение',
                $e->entityType,
                $e->guid,
                \count($candidates),
                implode(', #', $candidates),
            ));
        }
        $localId = $candidates[0];
        $bound = $this->node->registry->findByLocal($e->entityType, $localId);
        if ($bound === null) {
            return $this->node->registry->bind($e->guid, $e->entityType, $localId, $e->originNode);
        }
        if ($bound->guid === $e->guid) {
            return $bound;
        }
        if ($bound->isDeleted()) {
            throw new PermanentApplyException(self::SIGNAL_GUID_COLLISION, sprintf(
                '%s #%d найден для GUID %s, но связан с удалённым GUID %s — нужно ручное разрешение',
                $e->entityType,
                $localId,
                $e->guid,
                $bound->guid,
            ));
        }
        // ADR-017: одна и та же сущность получила GUID на обоих стендах (admin и т.п.) — канонический GUID
        // со стенда primary_node, второй становится псевдонимом; привязки записей не меняются
        if ($e->originNode === $this->node->primaryNode) {
            $record = $this->node->registry->rekey($bound->guid, $e->guid);
            $alias = $bound->guid;
            $canonical = $e->guid;
        } else {
            $this->node->registry->addAlias($e->guid, $bound->guid);
            $record = $bound;
            $alias = $e->guid;
            $canonical = $bound->guid;
        }
        $this->node->signal(SqlSignalLog::GUID_ALIAS, sprintf(
            '%s #%d: GUID %s — псевдоним канонического %s (стенд %s), найден по правилам сопоставления',
            $e->entityType,
            $localId,
            $alias,
            $canonical,
            $this->node->primaryNode,
        ));

        return $record;
    }

    /** @return array<string, mixed> */
    private function applyUpsert(Envelope $e, EntityHandler $handler): array
    {
        $record = $this->node->registry->findByGuid($e->guid);
        $incoming = [];
        foreach ($e->fields as $name => $f) {
            $incoming[$name] = $f['v'];
        }
        $hlcs = [];
        foreach ($e->fields as $name => $f) {
            $hlcs[$name] = (string) $f['hlc'];
        }
        if ($e->entitySchemaVersion !== $handler->schemaVersion()) {
            $incoming = $handler->upgrade($e->entitySchemaVersion, $incoming);
            // метки идут за полями при переименовании; вычисляемые поля получают метку операции
            $hlcs = $handler->upgrade($e->entitySchemaVersion, $hlcs);
        }
        $matched = false;
        if ($record === null && $handler instanceof MatchingHandler) {
            $record = $this->matchExisting($e, $handler, $incoming);
            $matched = $record !== null; // найденная по правилам: локальных версий полей ещё нет — не правка этого стенда
            if ($record !== null && $record->guid !== $e->guid) {
                $e = $e->withGuids($record->guid, $e->dependsOn, $e->fields, $e->actor); // принят как псевдоним (ADR-017)
            }
        }
        if ($record !== null && $record->isDeleted()) {
            // правка против удаления: удаление побеждает, правка — в журнал
            $deletedAt = $record->hlcDeleted ?? new Hlc(0, 0, $this->node->nodeId);
            // конверт несёт полное состояние: в журнал — только поля, изменённые после известной нам версии
            $known = $this->node->state->fields($record->guid);
            $logged = 0;
            foreach ($e->fields as $name => $f) {
                if (!isset($known[$name]) || $f['hlc']->compare($known[$name]->hlc) > 0) {
                    $this->node->conflicts->record($record->guid, $e->entityType, $name, SqlConflictLog::RULE_DELETE_WINS, $deletedAt, $f['hlc'], $f['v']);
                    ++$logged;
                }
            }

            return ['status' => $logged > 0 ? SqlInbox::CONFLICT : SqlInbox::SKIPPED, 'action' => 'ignored_deleted', 'conflicts' => $logged];
        }
        $local = $record?->localId !== null ? $handler->snapshot($record->localId) : null;
        if ($record !== null && $local !== null && !$matched) {
            // неотправленные локальные правки должны иметь метку до сравнения
            ChangeRecorder::stampChangedFields($this->node, $record->guid, $local, $handler->setFields());
        }
        $known = $record === null ? [] : $this->node->state->fields($record->guid);
        $setFields = $handler->setFields();
        $toApply = [];
        $newVersions = [];
        $conflicts = 0;
        // локальная правка ещё не доставлена пиру — значит, правки параллельные (иначе это просто новая версия)
        $unsentLocal = $record !== null && $this->node->outbox->hasUnsent($record->guid);
        foreach ($incoming as $name => $value) {
            $hlc = $this->fieldHlc($hlcs, $e, $name);
            if (\in_array($name, $setFields, true)) {
                // множество: слияние по элементам, а не LWW всего списка (ADR-015)
                $localList = $local === null ? null : SetMerge::normalize($local[$name] ?? []);
                $merged = SetMerge::merge($this->node, $e->guid, $e->entityType, $name, $value, $hlc, $localList, $unsentLocal, $conflicts);
                $incoming[$name] = $merged;
                $newVersions[$name] = FieldVersion::of($merged, ($known[$name] ?? null) !== null && $known[$name]->hlc->compare($hlc) > 0 ? $known[$name]->hlc : $hlc);
                if ($localList !== null && $localList !== $merged) {
                    $toApply[$name] = $merged;
                }
                continue;
            }
            $remote = FieldVersion::of($value, $hlc);
            $localVersion = $known[$name] ?? null;
            $resolution = $this->node->resolver->resolveField($localVersion, $remote);
            if ($resolution === Resolution::ApplyRemote) {
                $toApply[$name] = $value;
                $newVersions[$name] = $remote;
                if ($unsentLocal && $localVersion !== null && $localVersion->hlc->node === $this->node->nodeId
                    && $local !== null && \array_key_exists($name, $local)) {
                    $this->logConflict($e, $name, $hlc, $localVersion->hlc, $local[$name]);
                    ++$conflicts;
                }
            } elseif ($resolution === Resolution::KeepLocal) {
                \assert($localVersion !== null);
                if ($localVersion->concurrentWith($remote)) {
                    $this->logConflict($e, $name, $localVersion->hlc, $hlc, $value);
                    ++$conflicts;
                }
            } elseif ($localVersion !== null && $hlc->compare($localVersion->hlc) > 0) {
                $newVersions[$name] = $remote; // то же значение — сходимся к большей метке
            }
        }
        if ($matched && $handler instanceof PreservedOnMatch) {
            // найденная по правилам сущность при первой встрече не меняется; множества — объединением (ADR-033)
            $toApply = array_intersect_key($toApply, array_flip($setFields));
            foreach ($newVersions as $name => $version) {
                if (!\in_array($name, $setFields, true) && $local !== null && \array_key_exists($name, $local)) {
                    // своё значение — известная версия: без правки здесь оно не уйдёт пиру и не затрёт его
                    $newVersions[$name] = FieldVersion::of($local[$name], $version->hlc);
                }
            }
        }
        $action = 'none';
        $localId = $record?->localId;
        if ($handler instanceof DeferredContentHandler && ($localId === null || $local === null || \array_key_exists('SHA256', $toApply))) {
            $handler->admit($e->guid, $incoming); // лимит — до любых изменений (failed, сигнал)
        }
        if (($localId === null || $local === null) && $handler instanceof DeferredContentHandler) {
            // содержимое — не в транзакции приёма: задание в очередь, воркер скачает после коммита (ADR-022);
            // GUID свяжется с файлом, когда он будет на Диске (поздние ссылки вложений — resolveLateRefs)
            $this->node->fileJobs->enqueue($e->guid, null, $incoming, $this->node->now());
            foreach ($incoming as $name => $value) {
                if (!\in_array($name, $setFields, true)) {
                    $this->node->state->saveField($e->guid, $name, FieldVersion::of($value, $this->fieldHlc($hlcs, $e, $name)));
                }
            }
            $this->rememberPeerVersion($e->guid, $e, null);

            return ['status' => SqlInbox::APPLIED, 'action' => 'download_queued', 'conflicts' => $conflicts];
        }
        if ($localId === null || $local === null) {
            // новая сущность; обработчику, которому нужен свой GUID (метка в PARAMS сообщения), — с GUID
            $localId = $handler instanceof GuidAwareHandler ? $handler->applyNew($e->guid, $incoming) : $handler->apply(null, $incoming);
            if ($record?->localId !== null) {
                $this->node->registry->relink($e->guid, $localId); // прежняя локальная сущность стёрта физически
            } else {
                $this->node->registry->bind($e->guid, $e->entityType, $localId, $e->originNode);
            }
            $action = 'created';
            $this->resolveLateRefs($e->guid);
            foreach ($incoming as $name => $value) {
                if (!\in_array($name, $setFields, true)) {
                    $newVersions[$name] = FieldVersion::of($value, $this->fieldHlc($hlcs, $e, $name));
                }
            }
        } elseif ($toApply !== []) {
            $handler instanceof GuidAwareHandler ? $handler->applyExisting($e->guid, $localId, $toApply) : $handler->apply($localId, $toApply);
            $action = 'updated';
            if ($handler instanceof DeferredContentHandler && \array_key_exists('SHA256', $toApply) && $handler->contentDiffers($localId, $incoming)) {
                $this->node->fileJobs->enqueue($e->guid, $localId, $incoming, $this->node->now()); // новая версия (ADR-022)
                $action = 'download_queued';
            }
        }
        foreach ($newVersions as $name => $version) {
            $this->node->state->saveField($e->guid, $name, $version);
        }
        $after = $handler->snapshot($localId);
        $this->rememberPeerVersion($e->guid, $e, $after === null ? null : ChangeRecorder::fingerprint($after));

        return [
            'status' => $conflicts > 0 ? SqlInbox::CONFLICT : ($action === 'none' && !$matched ? SqlInbox::SKIPPED : SqlInbox::APPLIED),
            'action' => $matched ? 'matched' : $action,
            'conflicts' => $conflicts,
        ];
    }

    /**
     * Поздняя ссылка: сущность (файл) доехала после той, что на неё ссылается во множестве (вложения задачи),
     * — дописать её туда. Порядок обычно обратный (файл раньше задачи), это — повтор после сбоя скачивания.
     */
    public function resolveLateRefs(string $guid): void
    {
        foreach ($this->node->sets->holders($guid) as $h) {
            $owner = $this->node->registry->findByGuid($h['guid']);
            if ($owner === null || $owner->localId === null || $owner->isDeleted() || !$this->node->handlers->has($owner->entityType)) {
                continue;
            }
            $handler = $this->node->handlers->get($owner->entityType);
            $present = [];
            foreach ($this->node->sets->elements($h['guid'], $h['field']) as $state) {
                if ($state['p']) {
                    $present[] = $state['e'];
                }
            }
            $handler->apply($owner->localId, [$h['field'] => $present]);
            $after = $handler->snapshot($owner->localId);
            if ($after !== null) {
                $state = $this->node->state->get($h['guid']);
                $this->node->state->save($h['guid'], new SyncState($state->localVersion, $state->peerVersionSeen, ChangeRecorder::fingerprint($after)));
            }
        }
    }

    /** @param array<string, mixed> $hlcs */
    private function fieldHlc(array $hlcs, Envelope $e, string $name): Hlc
    {
        $value = $hlcs[$name] ?? null;
        if (\is_string($value)) {
            try {
                return Hlc::parse($value);
            } catch (\InvalidArgumentException) {
            }
        }

        return $e->hlc;
    }

    private function logConflict(Envelope $e, string $field, Hlc $winner, Hlc $loser, mixed $loserValue): void
    {
        $rule = $winner->compareTime($loser) === 0 ? SqlConflictLog::RULE_TIE_PRIMARY : SqlConflictLog::RULE_LWW;
        $this->node->conflicts->record($e->guid, $e->entityType, $field, $rule, $winner, $loser, $loserValue);
    }

    private function rememberPeerVersion(string $guid, Envelope $e, ?string $hash): void
    {
        $state = $this->node->state->get($guid);
        $this->node->state->save($guid, new SyncState(
            $state->localVersion,
            max($state->peerVersionSeen, $e->version),
            $hash ?? $state->lastSyncedHash,
        ));
    }

    /** Для тестов и диагностики */
    public function record(string $guid): ?GuidRecord
    {
        return $this->node->registry->findByGuid($guid);
    }
}
