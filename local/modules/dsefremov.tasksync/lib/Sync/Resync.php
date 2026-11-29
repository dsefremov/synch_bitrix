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
    private const CHUNK_BUCKETS = 32;
    private const CHUNK_GUIDS = 1000;
    private const KINDS = ['create_on_peer', 'create_here', 'update', 'delete_on_peer', 'delete_here'];

    public function __construct(private readonly Node $node, private readonly PeerClient $client) {}

    /**
     * Dry-run: что разошлось — ничего не меняет, кроме отметки времени dry-run.
     *
     * @return array{dry_run: bool, types: array<string, array<string, int>>, totals: array{differ: int, buckets_differ: int}, cut: array{here: int, peer: int}}
     */
    public function plan(): array
    {
        $diff = $this->diff();
        $this->node->cursors->set(self::DRY_RUN_CURSOR, $this->node->now());

        return $diff['report'];
    }

    /**
     * @return array{dry_run: bool, types: array<string, array<string, int>>, totals: array{differ: int, buckets_differ: int}, cut: array{here: int, peer: int}, sent_here: int, sent_peer: int}
     */
    public function apply(bool $force = false): array
    {
        if (!$force && $this->node->cursors->get(self::DRY_RUN_CURSOR) < $this->node->now() - self::DRY_RUN_TTL) {
            throw new \RuntimeException('сначала dry-run (cli/resync.php plan) и просмотр отчёта: применение — не позже часа после него, иначе --force');
        }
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
        if ($this->node->nodeId !== $this->node->primaryNode) {
            throw new \RuntimeException(sprintf('здесь стенд 2 (%s): полную пересинхронизацию запускайте на стенде 1 (%s) — там cli/resync.php plan, затем apply', $this->node->nodeId, $this->node->primaryNode));
        }
        $types = array_keys($this->node->handlers->schemaVersions());
        $peer = $this->peerCall('buckets', ['types' => $types]);
        $peerTypes = \is_array($peer['types'] ?? null) ? $peer['types'] : [];
        $buckets = new Buckets($this->node);
        $report = ['dry_run' => true, 'types' => [], 'totals' => ['differ' => 0, 'buckets_differ' => 0], 'cut' => ['here' => $this->node->cursors->get('out_seq'), 'peer' => \is_int($peer['out_seq'] ?? null) ? $peer['out_seq'] : 0]];
        $sendHere = [];
        $sendPeer = [];
        foreach ($types as $type) {
            $mine = $buckets->digest($type);
            $theirs = \is_array($peerTypes[$type] ?? null) ? $peerTypes[$type] : [];
            $differ = [];
            foreach (array_unique([...array_keys($mine), ...array_map('strval', array_keys($theirs))]) as $b) {
                $b = (string) $b;
                if (($mine[$b] ?? null) != ($theirs[$b] ?? null)) {
                    $differ[] = str_pad($b, 2, '0', STR_PAD_LEFT);
                }
            }
            $row = array_fill_keys(self::KINDS, 0) + ['buckets_differ' => \count($differ)];
            foreach (array_chunk($differ, self::CHUNK_BUCKETS) as $chunk) {
                $here = $buckets->items($type, $chunk);
                $resp = $this->peerCall('items', ['type' => $type, 'buckets' => $chunk]);
                $there = \is_array($resp['items'] ?? null) ? $resp['items'] : [];
                foreach (array_unique([...array_keys($here), ...array_keys($there)]) as $guid) {
                    $guid = (string) $guid;
                    $h = $here[$guid] ?? null;
                    $t = isset($there[$guid]) && \is_string($there[$guid]) ? $there[$guid] : null;
                    if ($h === $t) {
                        continue;
                    }
                    $hereLive = $h !== null && $h !== Buckets::DELETED && $h !== Buckets::MISSING;
                    $thereLive = $t !== null && $t !== Buckets::DELETED && $t !== Buckets::MISSING;
                    if ($hereLive && $thereLive) {
                        ++$row['update'];
                        $sendHere[$guid] = $type;
                        $sendPeer[$guid] = $type;
                    } elseif ($hereLive) {
                        ++$row[$t === Buckets::DELETED ? 'delete_here' : 'create_on_peer'];
                        if ($t === Buckets::DELETED) {
                            $sendPeer[$guid] = $type;
                        } else {
                            $sendHere[$guid] = $type;
                        }
                    } elseif ($thereLive) {
                        ++$row[$h === Buckets::DELETED ? 'delete_on_peer' : 'create_here'];
                        if ($h === Buckets::DELETED) {
                            $sendHere[$guid] = $type;
                        } else {
                            $sendPeer[$guid] = $type;
                        }
                    } elseif ($h === Buckets::DELETED xor $t === Buckets::DELETED) {
                        // удалено у одной, у другой нет/недоступно — надгробие разошлём, чтобы реестр совпал
                        ++$row[$h === Buckets::DELETED ? 'delete_on_peer' : 'delete_here'];
                        if ($h === Buckets::DELETED) {
                            $sendHere[$guid] = $type;
                        } else {
                            $sendPeer[$guid] = $type;
                        }
                    }
                }
            }
            $report['types'][$type] = $row;
            $report['totals']['differ'] += $row['create_on_peer'] + $row['create_here'] + $row['update'] + $row['delete_on_peer'] + $row['delete_here'];
            $report['totals']['buckets_differ'] += $row['buckets_differ'];
        }

        return ['report' => $report, 'send_here' => $sendHere, 'send_peer' => $sendPeer];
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
     * @param 'buckets'|'items'|'resync' $action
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
