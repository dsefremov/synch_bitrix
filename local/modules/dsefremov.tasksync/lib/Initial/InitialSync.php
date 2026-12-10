<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Initial;

use Dsefremov\Tasksync\Entity\Chat\ChatMessageHandler;
use Dsefremov\Tasksync\Entity\Checklist\ChecklistHandler;
use Dsefremov\Tasksync\Entity\ContentAddressedHandler;
use Dsefremov\Tasksync\Entity\File\FileHandler;
use Dsefremov\Tasksync\Entity\Group\GroupHandler;
use Dsefremov\Tasksync\Entity\Task\TaskHandler;
use Dsefremov\Tasksync\Entity\User\UserHandler;
use Dsefremov\Tasksync\Guid\Uuid;
use Dsefremov\Tasksync\Registry\GuidRecord;
use Dsefremov\Tasksync\Sync\ChangeRecorder;
use Dsefremov\Tasksync\Sync\Node;
use Dsefremov\Tasksync\Sync\SyncContext;
use Dsefremov\Tasksync\Transport\PeerClient;

/**
 * Первичная выгрузка (#26, #27, ARCH 3.12.6, ADR-024). Порядок на паре:
 *   оба стенда: hold → стенд 1: stamp, export → стенд 2: match (--dry-run, затем apply), stamp, export
 *   → стенд 1: baseline → стенд 2: baseline (снимает паузу).
 * Каждая фаза идемпотентна: повтор не меняет GUID, не плодит записей outbox и дублей.
 */
final class InitialSync
{
    /** порядок типов: файлы — до задач и сообщений (вложения сопоставляются по содержимому раньше владельцев) */
    public const ORDER = [UserHandler::TYPE, GroupHandler::TYPE, FileHandler::TYPE, TaskHandler::TYPE, ChecklistHandler::TYPE, ChatMessageHandler::TYPE];
    public const HOLD = 'initial_hold';
    public const MATCHED = 'initial_matched';
    public const PEER_READY = 'initial_peer_ready';
    public const BASELINE = 'initial_baseline_at';
    public const PHASE_STAMP = 'stamp';
    public const PHASE_EXPORT = 'export';
    public const PHASE_MATCH = 'match';
    public const PHASE_BASELINE = 'baseline';
    public const BATCH = 500;

    public function __construct(
        private readonly Node $node,
        private readonly LocalInventory $inventory,
        private readonly ?UfProbe $uf = null,
        private readonly ?PeerClient $peer = null,
    ) {}

    public function isPrimary(): bool
    {
        return $this->node->nodeId === $this->node->primaryNode;
    }

    /** Пауза отправки на время первичной выгрузки: изменения копятся в outbox, воркер их не шлёт */
    public function hold(bool $on): void
    {
        $this->node->cursors->set(self::HOLD, $on ? $this->node->now() : 0);
    }

    public static function held(Node $node): bool
    {
        return $node->cursors->get(self::HOLD) > 0;
    }

    /**
     * #26: GUID всем существующим сущностям стенда (только реестр, ADR-004), пачками с чекпоинтом.
     *
     * @param list<string>|null $types
     *
     * @return array<string, mixed>
     */
    public function stamp(bool $dryRun = false, ?array $types = null, ?int $limit = null, bool $restart = false, int $batch = self::BATCH): array
    {
        if (!$this->isPrimary() && !$dryRun && $this->node->cursors->get(self::MATCHED) === 0) {
            throw new \RuntimeException('стенд 2: сначала сопоставление (match), иначе его элементы получат свои GUID вместо GUID стенда 1');
        }
        $started = $this->node->now();
        $report = $this->inTransaction($dryRun, function () use ($dryRun, $types, $limit, $restart, $batch): array {
            $out = ['dry_run' => $dryRun, 'types' => [], 'anomalies' => []];
            $left = $limit;
            foreach ($this->types($types) as $type) {
                if ($restart && !$dryRun) {
                    $this->node->initial->checkpoint(self::PHASE_STAMP, $type, 0, false, $this->node->now());
                }
                [$out['types'][$type], $anomalies, $left] = $this->stampType($type, $dryRun, $left, $batch);
                array_push($out['anomalies'], ...$anomalies);
                if ($left === 0) {
                    $out['interrupted'] = true; // лимит: продолжение — повторный запуск с чекпоинта
                    break;
                }
            }

            return $out;
        });
        if (!$dryRun) {
            $this->node->initial->saveRun(self::PHASE_STAMP, false, $report, $started, $this->node->now());
        }

        return $report;
    }

    /**
     * @return array{0: array<string, int>, 1: list<array<string, mixed>>, 2: int|null}
     */
    private function stampType(string $type, bool $dryRun, ?int $left, int $batch): array
    {
        $handler = $this->node->handlers->get($type);
        $counts = ['seen' => 0, 'already' => 0, 'stamped' => 0, 'will_stamp' => 0, 'skipped' => 0, 'pending_match' => 0, 'same_content' => 0];
        $anomalies = [];
        $progress = $this->node->initial->progress(self::PHASE_STAMP, $type);
        $after = $progress['done'] ? 0 : $progress['last_id'];
        $uf = $this->uf !== null && $this->uf->exists($type) ? $this->uf->values($type) : null;
        if ($this->uf !== null && $this->uf->exists($type)) {
            $anomalies[] = ['type' => $type, 'code' => 'uf_field_present', 'message' => 'поле UF_SYNC_UID есть на портале; модуль его не пишет — GUID только в реестре (ADR-004)'];
        }
        $done = false;
        while ($left === null || $left > 0) {
            $ids = $this->inventory->ids($type, $after, $left === null ? $batch : min($batch, $left));
            if ($ids === []) {
                $done = true;
                break;
            }
            foreach ($ids as $id) {
                ++$counts['seen'];
                $after = $id;
                $record = $this->node->registry->findByLocal($type, $id);
                if ($record !== null) {
                    ++$counts['already'];
                } elseif ($this->node->initial->isPending($type, $id)) {
                    ++$counts['pending_match'];
                } else {
                    $snapshot = SyncContext::readOnlyRefs(fn(): ?array => $handler->snapshot($id));
                    if ($snapshot === null) {
                        ++$counts['skipped']; // не синхронизируется (системный пользователь, задача не в синхронизации)
                        continue;
                    }
                    $empty = self::emptyRequired($type, $snapshot);
                    if ($empty !== null) {
                        $anomalies[] = ['type' => $type, 'local_id' => $id, 'code' => 'empty_' . strtolower($empty), 'message' => 'пустое обязательное поле ' . $empty];
                    }
                    if ($handler instanceof ContentAddressedHandler && $this->sameContentKnown($handler, $type, $id)) {
                        ++$counts['same_content']; // копия известного файла — GUID оригинала (как NodeRefs), без своей записи
                        continue;
                    }
                    if ($dryRun) {
                        ++$counts['will_stamp'];
                    } else {
                        $record = $this->node->registry->registerLocal($type, $id, $this->node->nodeId);
                        ++$counts['stamped'];
                    }
                }
                if ($uf !== null && isset($uf[$id]) && $record !== null && strtolower($uf[$id]) !== $record->guid) {
                    $anomalies[] = ['type' => $type, 'local_id' => $id, 'code' => 'uf_differs', 'message' => 'UF_SYNC_UID ≠ GUID реестра'];
                }
                if ($left !== null) {
                    --$left;
                }
            }
            if (!$dryRun) {
                $this->node->initial->checkpoint(self::PHASE_STAMP, $type, $after, false, $this->node->now());
            }
        }
        if ($done && !$dryRun) {
            $this->node->initial->checkpoint(self::PHASE_STAMP, $type, $after, true, $this->node->now());
        }
        if ($uf !== null) {
            foreach (array_count_values(array_map(strtolower(...), $uf)) as $value => $n) {
                if ($n > 1) {
                    $anomalies[] = ['type' => $type, 'code' => 'uf_duplicate', 'message' => sprintf('одно значение UF_SYNC_UID у %d сущностей', $n), 'value' => (string) $value];
                }
            }
        }
        if ($done) {
            foreach ($this->orphans($type) as $orphan) {
                $anomalies[] = ['type' => $type, 'local_id' => $orphan, 'code' => 'registry_orphan', 'message' => 'запись реестра без сущности на портале'];
            }
        }

        return [$counts, $anomalies, $left];
    }

    private function sameContentKnown(ContentAddressedHandler $handler, string $type, int $id): bool
    {
        foreach ($handler->sameContent($id) as $other) {
            $known = $this->node->registry->findByLocal($type, $other);
            if ($known !== null && !$known->isDeleted()) {
                return true;
            }
        }

        return false;
    }

    /** @return list<int> */
    private function orphans(string $type): array
    {
        $handler = $this->node->handlers->get($type);
        $out = [];
        foreach ($this->node->db->fetchAll('SELECT LOCAL_ID FROM b_tasksync_guid WHERE ENTITY_TYPE = ? AND STATE = ? AND LOCAL_ID IS NOT NULL ORDER BY ID', [$type, GuidRecord::STATE_ACTIVE]) as $r) {
            $id = (int) $r['LOCAL_ID'];
            if (SyncContext::readOnlyRefs(fn(): ?array => $handler->snapshot($id)) === null) {
                $out[] = $id;
            }
        }

        return $out;
    }

    /** @param array<string, mixed> $snapshot */
    private static function emptyRequired(string $type, array $snapshot): ?string
    {
        $field = match ($type) {
            TaskHandler::TYPE, ChecklistHandler::TYPE => 'TITLE',
            UserHandler::TYPE => 'LOGIN',
            GroupHandler::TYPE, FileHandler::TYPE => 'NAME',
            default => null,
        };

        return $field !== null && trim((string) (\is_scalar($snapshot[$field] ?? null) ? $snapshot[$field] : '')) === '' ? $field : null;
    }

    /**
     * Выгрузка: запись в outbox полного состояния каждой сущности с GUID, которой пир ещё не видел
     * (нет состояния синхронизации). Повтор — эхо: ChangeRecorder сравнивает отпечаток, записей нет.
     *
     * @param list<string>|null $types
     *
     * @return array<string, mixed>
     */
    public function export(?array $types = null): array
    {
        $started = $this->node->now();
        $recorder = new ChangeRecorder($this->node);
        $report = ['types' => []];
        foreach ($this->types($types) as $type) {
            $counts = [];
            $last = 0;
            while (true) {
                $rows = $this->node->db->fetchAll(
                    'SELECT ID, LOCAL_ID, LOWER(HEX(GUID)) AS G FROM b_tasksync_guid WHERE ENTITY_TYPE = ? AND STATE = ? AND LOCAL_ID IS NOT NULL AND ID > ? ORDER BY ID LIMIT ' . self::BATCH,
                    [$type, GuidRecord::STATE_ACTIVE, $last],
                );
                if ($rows === []) {
                    break;
                }
                foreach ($rows as $r) {
                    $last = (int) $r['ID'];
                    if ($this->node->state->fields(Uuid::fromBinary((string) hex2bin((string) $r['G']))) !== []) {
                        $counts['already'] = ($counts['already'] ?? 0) + 1; // уже выгружалась или связана сопоставлением
                        continue;
                    }
                    $result = $recorder->onLocalChange($type, (int) $r['LOCAL_ID']);
                    $counts[$result] = ($counts[$result] ?? 0) + 1;
                }
            }
            ksort($counts);
            $report['types'][$type] = $counts;
        }
        $this->node->initial->saveRun(self::PHASE_EXPORT, false, $report, $started, $this->node->now());

        return $report;
    }

    /**
     * #27: сопоставление на стенде 2 с выгрузкой стенда 1 (см. Matcher).
     *
     * @param list<string>|null $types
     *
     * @return array<string, mixed>
     */
    public function match(bool $dryRun = false, ?array $types = null): array
    {
        if ($this->isPrimary()) {
            throw new \RuntimeException('сопоставление выполняется на стенде 2: стенд 1 — источник истины');
        }
        $peer = $this->peer ?? throw new \RuntimeException('нет клиента пира');
        $started = $this->node->now();
        $matcher = new Matcher($this->node, $this->inventory, $peer, $dryRun);
        $report = $this->inTransaction($dryRun, function () use ($matcher, $types, $dryRun): array {
            $out = ['dry_run' => $dryRun, 'types' => []];
            foreach ($this->types($types) as $type) {
                $out['types'][$type] = $matcher->matchType($type);
            }

            return $out;
        });
        if (!$dryRun) {
            $this->node->initial->saveRun(self::PHASE_MATCH, false, $report, $started, $this->node->now());
            $this->node->cursors->set(self::MATCHED, $this->node->now());
            $this->node->bumpDepsEpoch(); // ждавшие решения пары конверты стенда 1 — перепроверить
        }

        return $report;
    }

    /** Сообщить стенду 1, что стенд 2 сопоставлен и выгружен (условие baseline на стенде 1) */
    public function notifyReady(): bool
    {
        $peer = $this->peer ?? throw new \RuntimeException('нет клиента пира');
        $response = $peer->call('ready', (string) json_encode(['node' => $this->node->nodeId]));

        return $response->status === 200;
    }

    /**
     * Решение по неоднозначной паре (ARCH 3.12.6): link — связать с указанным локальным элементом,
     * distinct — разные сущности (элемент стенда 1 будет создан здесь), defer — отложить.
     *
     * @return array<string, mixed>
     */
    public function resolve(string $type, string $peerGuid, string $decision, ?int $localId = null): array
    {
        $candidate = $this->node->initial->candidate($type, $peerGuid) ?? throw new \InvalidArgumentException('нет такой неоднозначной пары');
        if (!\in_array($decision, [SqlInitialStore::LINK, SqlInitialStore::DISTINCT, SqlInitialStore::DEFER], true)) {
            throw new \InvalidArgumentException('решение: link, distinct или defer');
        }
        if ($decision === SqlInitialStore::LINK && ($localId === null || !\in_array($localId, $candidate['candidates'], true))) {
            throw new \InvalidArgumentException('link: укажите один из кандидатов ' . implode(', ', $candidate['candidates']));
        }
        $this->node->initial->decide($type, $peerGuid, $decision, $decision === SqlInitialStore::LINK ? $localId : null, $this->node->now());
        $report = ['decision' => $decision];
        if ($decision !== SqlInitialStore::DEFER) {
            $report['match'] = $this->match(false, [$type]); // решение применяется сразу
        }

        return $report;
    }

    /**
     * Массовое «все разными» (ARCH 3.12.6; в админке — с подтверждением): открытые и отложенные пары типа (или всех
     * типов) — distinct, затем сопоставление один раз на тип.
     *
     * @return array{decided: int, match: array<string, mixed>}
     */
    public function resolveAllDistinct(?string $type = null): array
    {
        $types = [];
        $now = $this->node->now();
        foreach ([SqlInitialStore::OPEN, SqlInitialStore::DEFER] as $status) {
            foreach ($this->node->initial->candidates($status) as $c) {
                if ($type !== null && $c['type'] !== $type) {
                    continue;
                }
                $this->node->initial->decide($c['type'], $c['peer_guid'], SqlInitialStore::DISTINCT, null, $now);
                $types[$c['type']] = ($types[$c['type']] ?? 0) + 1;
            }
        }

        return ['decided' => array_sum($types), 'match' => $types === [] ? [] : $this->match(false, array_keys($types))];
    }

    /**
     * Базовая точка: снимок реестра (число и хеш GUID по типам), снятие паузы. Стенд 1 — после готовности
     * стенда 2; повтор возвращает сохранённую точку.
     *
     * @return array<string, mixed>
     */
    public function baseline(bool $force = false): array
    {
        $ready = $this->isPrimary() ? $this->node->cursors->get(self::PEER_READY) : $this->node->cursors->get(self::MATCHED);
        if ($ready === 0 && !$force) {
            throw new \RuntimeException($this->isPrimary() ? 'стенд 2 ещё не сопоставлен (ждём ready от пира)' : 'сначала match');
        }
        if ($this->node->cursors->get(self::BASELINE) > 0 && !$force) {
            $last = $this->node->initial->lastRun(self::PHASE_BASELINE);
            $this->hold(false);

            return ['already' => true] + ($last['report'] ?? []);
        }
        $report = ['types' => [], 'open_candidates' => \count($this->node->initial->candidates(SqlInitialStore::OPEN))];
        foreach (self::ORDER as $type) {
            $guids = array_map(static fn(array $r): string => (string) $r['H'], $this->node->db->fetchAll(
                'SELECT LOWER(HEX(GUID)) AS H FROM b_tasksync_guid WHERE ENTITY_TYPE = ? AND STATE = ? ORDER BY GUID',
                [$type, GuidRecord::STATE_ACTIVE],
            ));
            $report['types'][$type] = ['count' => \count($guids), 'sha256' => hash('sha256', implode(',', $guids))];
        }
        $now = $this->node->now();
        $this->node->initial->saveRun(self::PHASE_BASELINE, false, $report, $now, $now);
        $this->node->cursors->set(self::BASELINE, $now);
        $this->hold(false);

        return $report;
    }

    /** @return array<string, mixed> */
    public function status(): array
    {
        $out = [
            'node' => $this->node->nodeId,
            'primary' => $this->isPrimary(),
            'hold' => self::held($this->node),
            'matched_at' => $this->node->cursors->get(self::MATCHED),
            'peer_ready_at' => $this->node->cursors->get(self::PEER_READY),
            'baseline_at' => $this->node->cursors->get(self::BASELINE),
            'progress' => [],
            'candidates' => $this->node->initial->candidates(),
        ];
        foreach (self::ORDER as $type) {
            $out['progress'][$type] = $this->node->initial->progress(self::PHASE_STAMP, $type);
        }

        return $out;
    }

    /**
     * @param list<string>|null $types
     *
     * @return list<string>
     */
    private function types(?array $types): array
    {
        $out = [];
        foreach (self::ORDER as $type) {
            if (($types === null || \in_array($type, $types, true)) && $this->node->handlers->has($type)) {
                $out[] = $type;
            }
        }

        return $out;
    }

    /**
     * Пробный прогон — в транзакции, которая откатывается: ни GUID, ни чекпоинтов, ни кандидатов.
     *
     * @param \Closure(): array<string, mixed> $fn
     *
     * @return array<string, mixed>
     */
    private function inTransaction(bool $dryRun, \Closure $fn): array
    {
        if (!$dryRun) {
            return $fn(); // без общей транзакции: чекпоинты пачек переживают обрыв
        }
        try {
            $this->node->db->transaction(static function () use ($fn): never {
                throw new DryRunRollback($fn());
            });
        } catch (DryRunRollback $r) {
            return $r->report;
        }
    }
}
