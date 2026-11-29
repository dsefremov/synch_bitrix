<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Admin;

use Dsefremov\Tasksync\Initial\SqlInitialStore;
use Dsefremov\Tasksync\Queue\SqlInbox;
use Dsefremov\Tasksync\Queue\SqlOutbox;
use Dsefremov\Tasksync\Sync\Heartbeat;
use Dsefremov\Tasksync\Sync\Hello;
use Dsefremov\Tasksync\Sync\Node;
use Dsefremov\Tasksync\Sync\RestoreEpoch;
use Dsefremov\Tasksync\Sync\Resync;
use Dsefremov\Tasksync\Sync\RunLog;

/**
 * Состояние пары для админки и CLI (#31, ARCH 3.13.8): только локальные данные стенда (без запроса к пиру —
 * страница открывается и при недоступном пире). Состояния: connected, catching_up, degraded, resync_required, offline.
 * «Догнали» (ARCH 3.13.6, #30): отставание 0 в обе стороны, очереди пусты и последняя сверка хэшей без расхождений.
 *
 * @phpstan-import-type Run from RunLog
 *
 * @phpstan-type Status array{state: string, node: string, peer: string, primary_node: string, is_primary: bool, now: int, restore_epoch: int, peer_restore_epoch: int, resync_required: bool, resync_required_since: int|null, resync_dry_run_at: int|null, primary_mismatch: bool, last_hello_from_peer: int|null, last_hello_sent: int|null, heartbeat: int|null, heartbeat_ok: bool, out_seq: int, peer_acked_seq: int, lag_seq_out: int, applied_seq_from_peer: int, peer_max_seq: int, lag_seq_in: int, lag_seconds: int, outbox: array<string, int>, outbox_unsent: int, dead_letter: int, inbox_parked: int, inbox_parked_oldest: int|null, dirty: array<string, int>, limits: array{rows: int, max_rows: int, rows_pct: float, bytes: int, max_bytes: int, bytes_pct: float, oldest: int|null, max_age_seconds: int, age_pct: float, warn_pct: int}, candidates_open: int, last_reconcile: Run|null, last_resync: Run|null, caught_up: bool, hashes_match: bool, warnings: list<string>}
 */
final class PairStatus
{
    public const CONNECTED = 'connected';
    public const CATCHING_UP = 'catching_up';
    public const DEGRADED = 'degraded';
    public const RESYNC_REQUIRED = 'resync_required';
    public const OFFLINE = 'offline';
    /** нет hello от пира дольше — offline (ARCH 3.13.8: «нет связи > 5 мин») */
    public const OFFLINE_SECONDS = 300;
    /** парковка дольше — деградация (ARCH 3.13.8: «parked > 24 ч») */
    public const PARKED_ALERT_SECONDS = 86400;

    public function __construct(private readonly Node $node) {}

    /**
     * @param list<string> $warnings предупреждения окружения (путь метки эпохи и т. п.)
     *
     * @return Status
     */
    public function collect(array $warnings = []): array
    {
        $n = $this->node;
        $c = $n->cursors;
        $peer = $n->peerNodeId;
        $now = $n->now();
        $outSeq = $c->get('out_seq');
        $acked = $c->get(Node::cursor('peer_acked_seq', $peer));
        $applied = $c->get(Node::cursor('applied_seq', $peer));
        $peerMax = max($applied, $c->get(Node::cursor('peer_max_seq', $peer)));
        $outbox = $n->outbox->countByStatus();
        $usage = $n->outbox->usage();
        $limits = $n->limits;
        $dirty = [];
        foreach ($n->dirty->all() as $d) {
            $dirty[$d['reason']] = ($dirty[$d['reason']] ?? 0) + 1;
        }
        ksort($dirty);
        $parked = $n->db->fetchOne('SELECT COUNT(*) AS N, MIN(PARKED_SINCE) AS O FROM b_tasksync_inbox WHERE STATUS = ?', [SqlInbox::PARKED]) ?? [];
        $parkedOldest = ($parked['O'] ?? null) === null ? null : (int) $parked['O'];
        $lastHello = $c->get(Node::cursor('last_hello_from', $peer));
        $beat = Heartbeat::last($n);
        $lastReconcile = (new RunLog($n->db))->recent(1, RunLog::KIND_RECONCILE)[0] ?? null;
        $lastResync = (new RunLog($n->db))->recent(1, RunLog::KIND_RESYNC)[0] ?? null;
        $dead = ($outbox[SqlOutbox::DEAD] ?? 0) + ($outbox[SqlOutbox::FAILED] ?? 0);
        $unsent = $usage['rows'];
        $rowsPct = $limits->maxRows > 0 ? round(100 * $usage['rows'] / $limits->maxRows, 1) : 0.0;
        $bytesPct = $limits->maxBytes > 0 ? round(100 * $usage['bytes'] / $limits->maxBytes, 1) : 0.0;
        $agePct = $usage['oldest'] === null || $limits->maxAgeSeconds <= 0 ? 0.0 : round(100 * ($now - $usage['oldest']) / $limits->maxAgeSeconds, 1);
        $lagOut = max(0, $outSeq - $acked);
        $lagIn = max(0, $peerMax - $applied);
        $required = RestoreEpoch::required($n);
        $heartbeatOk = $beat > 0 && $now - $beat <= Heartbeat::STALE_SECONDS;
        $nearLimit = max($rowsPct, $bytesPct, $agePct) >= 100 * $limits->warnRatio;
        $parkedLong = $parkedOldest !== null && $now - $parkedOldest > self::PARKED_ALERT_SECONDS;
        $dirtyTotal = array_sum($dirty);
        $hashesMatch = $lastReconcile !== null && $lastReconcile['status'] === RunLog::STATUS_DONE && $lastReconcile['differ'] === 0;
        $state = match (true) {
            $required => self::RESYNC_REQUIRED,
            $lastHello === 0 || $now - $lastHello > self::OFFLINE_SECONDS => self::OFFLINE,
            $dead > 0 || $parkedLong || !$heartbeatOk || $nearLimit || Hello::blocked($n) => self::DEGRADED,
            $lagOut > 0 || $lagIn > 0 || $unsent > 0 || $dirtyTotal > 0 || (int) ($parked['N'] ?? 0) > 0 => self::CATCHING_UP,
            default => self::CONNECTED,
        };

        return [
            'state' => $state,
            'node' => $n->nodeId,
            'peer' => $peer,
            'primary_node' => $n->primaryNode,
            'is_primary' => $n->nodeId === $n->primaryNode,
            'now' => $now,
            'restore_epoch' => $c->get(RestoreEpoch::CURSOR),
            'peer_restore_epoch' => $c->get(Node::cursor('peer_restore_epoch', $peer), -1),
            'resync_required' => $required,
            'resync_required_since' => $c->get(RestoreEpoch::REQUIRED) ?: null,
            'resync_dry_run_at' => $c->get(Resync::DRY_RUN_CURSOR) ?: null,
            'primary_mismatch' => Hello::blocked($n),
            'last_hello_from_peer' => $lastHello ?: null,
            'last_hello_sent' => $c->get('last_hello_sent') ?: null,
            'heartbeat' => $beat ?: null,
            'heartbeat_ok' => $heartbeatOk,
            'out_seq' => $outSeq,
            'peer_acked_seq' => $acked,
            'lag_seq_out' => $lagOut,
            'applied_seq_from_peer' => $applied,
            'peer_max_seq' => $peerMax,
            'lag_seq_in' => $lagIn,
            'lag_seconds' => $usage['oldest'] === null ? 0 : max(0, $now - $usage['oldest']),
            'outbox' => $outbox,
            'outbox_unsent' => $unsent,
            'dead_letter' => $dead,
            'inbox_parked' => (int) ($parked['N'] ?? 0),
            'inbox_parked_oldest' => $parkedOldest,
            'dirty' => $dirty,
            'limits' => [
                'rows' => $usage['rows'], 'max_rows' => $limits->maxRows, 'rows_pct' => $rowsPct,
                'bytes' => $usage['bytes'], 'max_bytes' => $limits->maxBytes, 'bytes_pct' => $bytesPct,
                'oldest' => $usage['oldest'], 'max_age_seconds' => $limits->maxAgeSeconds, 'age_pct' => $agePct,
                'warn_pct' => (int) round(100 * $limits->warnRatio),
            ],
            'candidates_open' => \count($n->initial->candidates(SqlInitialStore::OPEN)) + \count($n->initial->candidates(SqlInitialStore::DEFER)),
            'last_reconcile' => $lastReconcile,
            'last_resync' => $lastResync,
            'caught_up' => !$required && $lagOut === 0 && $lagIn === 0 && $unsent === 0 && $dirtyTotal === 0 && (int) ($parked['N'] ?? 0) === 0 && $hashesMatch,
            'hashes_match' => $hashesMatch,
            'warnings' => $warnings,
        ];
    }
}
