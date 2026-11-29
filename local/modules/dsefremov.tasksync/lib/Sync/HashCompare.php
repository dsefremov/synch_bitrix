<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Sync;

use Dsefremov\Tasksync\Transport\PeerClient;

/**
 * Сравнение пары по корзинам хэшей (ARCH 3.13.6): дайджесты корзин обеих сторон, поэлементно — только отличающиеся
 * корзины. Общий механизм для сверки (#30, Reconcile) и полной пересинхронизации (#29, Resync): совпавшие корзины
 * не порождают обмена элементами. Итог — кто что шлёт: есть только у одной стороны (или удалено у одной) — шлёт она;
 * различается — обе (итог по LWW полей).
 */
final class HashCompare
{
    public const KINDS = ['create_on_peer', 'create_here', 'update', 'delete_on_peer', 'delete_here'];
    private const CHUNK_BUCKETS = 32;

    public function __construct(private readonly Node $node, private readonly PeerClient $client) {}

    /**
     * @return array{report: array{dry_run: bool, types: array<string, array<string, int>>, totals: array{differ: int, buckets_differ: int}, cut: array{here: int, peer: int}}, send_here: array<string, string>, send_peer: array<string, string>}
     */
    public function compare(): array
    {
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
     * @param 'buckets'|'items' $action
     * @param array<string, mixed> $body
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
