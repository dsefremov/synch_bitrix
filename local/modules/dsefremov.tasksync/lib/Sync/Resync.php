<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Sync;

use Dsefremov\Tasksync\Guid\Uuid;
use Dsefremov\Tasksync\Observe\SqlSignalLog;
use Dsefremov\Tasksync\Transport\PeerClient;

/**
 * Уровень 2 восстановления — полная пересинхронизация пары (#29, ARCH.md 3.13.6). Запускает только стенд 1
 * (главный, координатор); на стенде 2 — отказ. Сначала dry-run (plan): корзины хэшей обеих сторон, поэлементное
 * сравнение отличающихся, отчёт по типам — ничего не меняется. Применение (apply) — не позже часа после dry-run
 * (или --force):
 *  1. begin — разрез: каждая сторона принимает текущий out_seq другой как применённый (applied_seq), удаляет из
 *     inbox записи пира с SEQ выше разреза и считает подтверждённым свой out_seq — водяные знаки снова сплошные;
 *  2. enqueue — расхождения ставятся текущим состоянием в outbox (уровень 1, CatchUp::enqueueCurrent): есть только
 *     у одной стороны (или удалено у одной) — шлёт она; различается — шлют обе, итог по LWW полей (HLC);
 *  3. end — resync_required снят у обеих, живой поток идёт дальше; устаревшее отсекает LWW.
 */
final class Resync
{
    public const DRY_RUN_CURSOR = 'resync_dry_run_at';
    public const DRY_RUN_TTL = 3600;
    private const CHUNK_GUIDS = 1000;

    public function __construct(private readonly Node $node, private readonly PeerClient $client) {}

    /**
     * Dry-run: что разошлось — ничего не меняет, кроме отметки времени dry-run.
     *
     * @return array{dry_run: bool, types: array<string, array<string, int>>, totals: array{differ: int, buckets_differ: int}, cut: array{here: int, peer: int}}
     */
    public function plan(string $trigger = 'cli'): array
    {
        return $this->logged(true, $trigger, function (): array {
            $diff = $this->diff();
            $this->node->cursors->set(self::DRY_RUN_CURSOR, $this->node->now());

            return $diff['report'];
        });
    }

    /**
     * @return array{dry_run: bool, types: array<string, array<string, int>>, totals: array{differ: int, buckets_differ: int}, cut: array{here: int, peer: int}, sent_here: int, sent_peer: int}
     */
    public function apply(bool $force = false, string $trigger = 'cli'): array
    {
        if (!$force && $this->node->cursors->get(self::DRY_RUN_CURSOR) < $this->node->now() - self::DRY_RUN_TTL) {
            throw new \RuntimeException('сначала dry-run (cli/resync.php plan) и просмотр отчёта: применение — не позже часа после него, иначе --force');
        }

        return $this->logged(false, $trigger, fn(): array => $this->applyNow());
    }

    /**
     * @return array{dry_run: bool, types: array<string, array<string, int>>, totals: array{differ: int, buckets_differ: int}, cut: array{here: int, peer: int}, sent_here: int, sent_peer: int}
     */
    private function applyNow(): array
    {
        $diff = $this->diff();
        $here = $this->node->cursors->get('out_seq');
        $begin = $this->peer(['phase' => 'begin', 'cut' => $here, 'restore_epoch' => RestoreEpoch::ensure($this->node)]);
        $peerSeq = \is_int($begin['out_seq'] ?? null) ? $begin['out_seq'] : throw new \RuntimeException('resync begin: пир не вернул out_seq');
        self::cut($this->node, $peerSeq, \is_int($begin['restore_epoch'] ?? null) ? $begin['restore_epoch'] : null);

        $catchUp = new CatchUp($this->node);
        $now = $this->node->now();
        foreach ($diff['send_here'] as $guid => $type) {
            $catchUp->enqueueCurrent($type, $guid, $now);
        }
        foreach (array_chunk(array_keys($diff['send_peer']), self::CHUNK_GUIDS) as $chunk) {
            $this->peer(['phase' => 'enqueue', 'guids' => $chunk]);
        }
        $this->peer(['phase' => 'end']);
        self::finish($this->node, \count($diff['send_here']), \count($diff['send_peer']));

        $report = $diff['report'];
        $report['dry_run'] = false;
        $report['cut'] = ['here' => $here, 'peer' => $peerSeq];

        return $report + ['sent_here' => \count($diff['send_here']), 'sent_peer' => \count($diff['send_peer'])];
    }

    /**
     * Сторона пира: действия buckets, items, resync.
     *
     * @param array<mixed> $body
     *
     * @return array<string, mixed>
     */
    public static function serve(Node $node, string $action, array $body): array
    {
        $buckets = new Buckets($node);
        switch ($action) {
            case 'buckets':
                $types = $body['types'] ?? null;
                if (!\is_array($types) || $types === []) {
                    throw new \InvalidArgumentException('types: ожидается список типов');
                }
                $out = [];
                foreach ($types as $t) {
                    if (!\is_string($t)) {
                        throw new \InvalidArgumentException('types: ожидается список строк');
                    }
                    $out[$t] = $buckets->digest($t);
                }

                return ['out_seq' => $node->cursors->get('out_seq'), 'types' => $out];
            case 'items':
                $type = $body['type'] ?? null;
                $list = $body['buckets'] ?? null;
                if (!\is_string($type) || !\is_array($list) || \count($list) > 256) {
                    throw new \InvalidArgumentException('type и buckets (до 256) обязательны');
                }

                return ['items' => $buckets->items($type, array_values(array_filter($list, 'is_string')))];
            case 'resync':
                return self::servePhase($node, $body);
        }

        throw new \InvalidArgumentException('неизвестное действие ' . $action);
    }

    /**
     * @param array<mixed> $body
     *
     * @return array<string, mixed>
     */
    private static function servePhase(Node $node, array $body): array
    {
        switch ($body['phase'] ?? null) {
            case 'status':
                return ['resync_required' => RestoreEpoch::required($node), 'out_seq' => $node->cursors->get('out_seq')];
            case 'begin':
                if (!\is_int($body['cut'] ?? null) || $body['cut'] < 0) {
                    throw new \InvalidArgumentException('cut: ожидается out_seq координатора');
                }
                self::cut($node, $body['cut'], \is_int($body['restore_epoch'] ?? null) ? $body['restore_epoch'] : null);

                return ['out_seq' => $node->cursors->get('out_seq'), 'restore_epoch' => RestoreEpoch::ensure($node)];
            case 'enqueue':
                $guids = $body['guids'] ?? null;
                if (!\is_array($guids) || \count($guids) > self::CHUNK_GUIDS) {
                    throw new \InvalidArgumentException('guids: ожидается список до 1000 GUID');
                }
                $catchUp = new CatchUp($node);
                $now = $node->now();
                $queued = 0;
                foreach ($guids as $guid) {
                    if (!\is_string($guid) || !Uuid::isValid($guid)) {
                        throw new \InvalidArgumentException('guids: неверный GUID');
                    }
                    $record = $node->registry->findByGuid($node->registry->canonical($guid));
                    if ($record !== null && $catchUp->enqueueCurrent($record->entityType, $record->guid, $now) !== null) {
                        ++$queued;
                    }
                }

                return ['queued' => $queued];
            case 'end':
                self::finish($node, null, null);

                return ['resync_required' => false];
        }

        throw new \InvalidArgumentException('phase: status, begin, enqueue или end');
    }

    /**
     * Разрез: out_seq пира — применённый, записи inbox выше него — удалить, свой out_seq — подтверждён пиром;
     * эпоха пира — известная (запоздавший hello с ней же не запустит пересинхронизацию снова).
     */
    private static function cut(Node $node, int $peerOutSeq, ?int $peerEpoch): void
    {
        if ($peerEpoch !== null) {
            $node->cursors->set(Node::cursor('peer_restore_epoch', $node->peerNodeId), $peerEpoch);
        }
        $node->cursors->set(Node::cursor('applied_seq', $node->peerNodeId), $peerOutSeq);
        $node->db->execute('DELETE FROM b_tasksync_inbox WHERE ORIGIN_NODE = ? AND SEQ > ?', [$node->peerNodeId, $peerOutSeq]);
        $node->cursors->set(Node::cursor('peer_acked_seq', $node->peerNodeId), $node->cursors->get('out_seq'));
    }

    private static function finish(Node $node, ?int $sentHere, ?int $sentPeer): void
    {
        RestoreEpoch::clear($node);
        $node->cursors->set(self::DRY_RUN_CURSOR, 0);
        $node->signal(SqlSignalLog::RESYNC_DONE, $sentHere === null
            ? 'полная пересинхронизация завершена (координатор ' . $node->peerNodeId . ')'
            : sprintf('полная пересинхронизация завершена: отсюда %d, с %s %d', $sentHere, $node->peerNodeId, $sentPeer ?? 0));
    }

    /**
     * @return array{report: array{dry_run: bool, types: array<string, array<string, int>>, totals: array{differ: int, buckets_differ: int}, cut: array{here: int, peer: int}}, send_here: array<string, string>, send_peer: array<string, string>}
     */
    private function diff(): array
    {
        self::assertPrimary($this->node);

        return (new HashCompare($this->node, $this->client))->compare();
    }

    /** Пересинхронизация — только со стенда 1 (ADR-027); на стенде 2 — отказ с подсказкой (CLI и админка) */
    public static function assertPrimary(Node $node): void
    {
        if ($node->nodeId !== $node->primaryNode) {
            throw new \RuntimeException(sprintf('здесь стенд 2 (%s): полную пересинхронизацию запускайте на стенде 1 (%s) — там cli/resync.php plan, затем apply', $node->nodeId, $node->primaryNode));
        }
    }

    /**
     * Прогон в журнал b_tasksync_run (#30): отказ стенда 2 — до записи, ошибка — failed.
     *
     * @template T of array{totals: array{differ: int, buckets_differ: int}}
     *
     * @param callable(): T $fn
     *
     * @return T
     */
    private function logged(bool $dryRun, string $trigger, callable $fn): array
    {
        self::assertPrimary($this->node);
        $log = new RunLog($this->node->db);
        $id = $log->start(RunLog::KIND_RESYNC, $trigger, $dryRun, $this->node->now());
        try {
            $report = $fn();
            $log->finish($id, $report['totals']['differ'], $report, $this->node->now());

            return $report;
        } catch (\Throwable $e) {
            $log->fail($id, $e->getMessage(), $this->node->now());

            throw $e;
        }
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array<mixed>
     */
    private function peer(array $body): array
    {
        return $this->peerCall('resync', $body);
    }

    /**
     * @param 'resync' $action
     * @param array<string, mixed>              $body
     *
     * @return array<mixed>
     */
    private function peerCall(string $action, array $body): array
    {
        $response = $this->client->call($action, json_encode($body, JSON_THROW_ON_ERROR));
        $json = $response->json();
        if ($response->status !== 200 || $json === null) {
            throw new \RuntimeException(sprintf('%s: пир ответил %d %s', $action, $response->status, $response->error ?? ''));
        }

        return $json;
    }
}
