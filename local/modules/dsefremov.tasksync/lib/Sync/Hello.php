<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Sync;

/**
 * hello (ARCH.md 3.13.2): при старте воркера и раз в минуту, в обе стороны.
 * bucket_digest — заготовка под сверку (этап 5), пока пустая строка.
 */
final class Hello
{
    /** @return array{node: string, restore_epoch: int, applied_seq: int, max_seq: int, clock: string, schema_versions: array<string, array{current: int, supported: list<int>}>, bucket_digest: string} */
    public static function build(Node $node): array
    {
        return [
            'node' => $node->nodeId,
            'restore_epoch' => $node->cursors->get('restore_epoch'),
            'applied_seq' => $node->cursors->get(Node::cursor('applied_seq', $node->peerNodeId)),
            'max_seq' => $node->cursors->get('out_seq'),
            'clock' => (string) $node->clock->now(),
            'schema_versions' => $node->handlers->schemaVersions(),
            'bucket_digest' => '',
        ];
    }

    /**
     * Учесть hello пира: его applied_seq — наш peer_acked_seq; его max_seq и эпоха — для мониторинга;
     * его часы — проверка расхождения (сигнал > 5 с, ARCH.md 3.3).
     *
     * @param array<mixed> $hello
     */
    public static function accept(Node $node, array $hello): void
    {
        if (($hello['node'] ?? null) !== $node->peerNodeId) {
            throw new \InvalidArgumentException('hello от неизвестного узла');
        }
        if (\is_int($hello['applied_seq'] ?? null)) {
            $node->cursors->advance(Node::cursor('peer_acked_seq', $node->peerNodeId), $hello['applied_seq']);
        }
        if (\is_int($hello['max_seq'] ?? null)) {
            $node->cursors->set(Node::cursor('peer_max_seq', $node->peerNodeId), $hello['max_seq']);
        }
        if (\is_int($hello['restore_epoch'] ?? null)) {
            $known = $node->cursors->get(Node::cursor('peer_restore_epoch', $node->peerNodeId), -1);
            if ($known !== -1 && $known !== $hello['restore_epoch']) {
                $node->signal('peer restore_epoch changed: ' . $known . ' → ' . $hello['restore_epoch']);
            }
            $node->cursors->set(Node::cursor('peer_restore_epoch', $node->peerNodeId), $hello['restore_epoch']);
        }
        if (\is_string($hello['clock'] ?? null)) {
            $node->clock->receive(\Dsefremov\Tasksync\Clock\Hlc::parse($hello['clock']));
        }
        $node->cursors->set(Node::cursor('last_hello_from', $node->peerNodeId), $node->now());
    }
}
