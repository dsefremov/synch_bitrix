<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Sync;

use Dsefremov\Tasksync\Observe\SqlSignalLog;

/**
 * hello (ARCH.md 3.13.2): при старте воркера и раз в минуту, в обе стороны. Несёт primary_node (ADR-013).
 * bucket_digest — пустой: сводные хэши корзин считаются по запросу (действие buckets, Resync), ADR-028.
 * restore_epoch и resync_required — обнаружение отката и пауза пары до полной пересинхронизации (#29).
 */
final class Hello
{
    /** 1 — последний hello показал другой primary_node: отправка и приём остановлены */
    public const MISMATCH = 'primary_mismatch';
    /** время последнего успешного рукопожатия (0 — не было) */
    public const HANDSHAKE_AT = 'handshake_at';

    public static function blocked(Node $node): bool
    {
        return $node->cursors->get(self::MISMATCH) === 1;
    }

    public static function handshakeDone(Node $node): bool
    {
        return !self::blocked($node) && $node->cursors->get(self::HANDSHAKE_AT) > 0;
    }

    /** @return array{node: string, primary_node: string, restore_epoch: int, applied_seq: int, max_seq: int, clock: string, schema_versions: array<string, array{current: int, supported: list<int>}>, bucket_digest: string} */
    public static function build(Node $node): array
    {
        return [
            'node' => $node->nodeId,
            'primary_node' => $node->primaryNode,
            'restore_epoch' => RestoreEpoch::ensure($node),
            'applied_seq' => $node->cursors->get(Node::cursor('applied_seq', $node->peerNodeId)),
            'max_seq' => $node->cursors->get('out_seq'),
            // растёт, когда здесь может появиться недостающая зависимость (подняли лимит, добавили пользователя), ADR-019
            'deps_epoch' => $node->cursors->get(Node::DEPS_EPOCH),
            'clock' => (string) $node->clock->now(),
            'schema_versions' => $node->handlers->schemaVersions(),
            'bucket_digest' => '',
            // пара ждёт полной пересинхронизации (#29): пир тоже останавливает живой поток
            'resync_required' => RestoreEpoch::required($node) ? 1 : 0,
        ];
    }

    /**
     * Учесть hello пира: его applied_seq — наш peer_acked_seq; его max_seq и эпоха — для мониторинга;
     * его часы — проверка расхождения (сигнал > 5 с, ARCH.md 3.3).
     *
     * primary_node обязан совпадать (ADR-013): иначе синхронизация не начинается, пишется сигнал.
     *
     * @param array<mixed> $hello
     *
     * @throws PrimaryNodeMismatchException
     */
    public static function accept(Node $node, array $hello): void
    {
        if (($hello['node'] ?? null) !== $node->peerNodeId) {
            throw new \InvalidArgumentException('hello от неизвестного узла');
        }
        $theirs = \is_string($hello['primary_node'] ?? null) ? $hello['primary_node'] : '';
        if ($theirs !== $node->primaryNode) {
            if ($node->cursors->get(self::MISMATCH) !== 1) {
                $node->signal(SqlSignalLog::PRIMARY_MISMATCH, sprintf('primary_node не совпадает: здесь %s, у %s — %s; синхронизация остановлена', $node->primaryNode, $node->peerNodeId, $theirs === '' ? '-' : $theirs));
            }
            $node->cursors->set(self::MISMATCH, 1);
            $node->cursors->set(self::HANDSHAKE_AT, 0);

            throw new PrimaryNodeMismatchException($node->primaryNode, $theirs);
        }
        $node->cursors->set(self::MISMATCH, 0);
        $node->cursors->set(self::HANDSHAKE_AT, $node->now());
        // откат пира (#29): новая эпоха, или его счётчики меньше уже виденных — он в прошлом (бэкап, снимок ВМ)
        $rollback = null;
        if (\is_int($hello['restore_epoch'] ?? null)) {
            $known = $node->cursors->get(Node::cursor('peer_restore_epoch', $node->peerNodeId), -1);
            if ($known !== -1 && $known !== $hello['restore_epoch']) {
                $node->signal(SqlSignalLog::RESTORE_EPOCH, 'restore_epoch пира сменился: ' . $known . ' → ' . $hello['restore_epoch']);
                $rollback = 'restore_epoch пира сменился';
            }
            $node->cursors->set(Node::cursor('peer_restore_epoch', $node->peerNodeId), $hello['restore_epoch']);
        }
        if ($rollback === null && \is_int($hello['max_seq'] ?? null) && $hello['max_seq'] < $node->cursors->get(Node::cursor('applied_seq', $node->peerNodeId))) {
            $rollback = sprintf('max_seq пира %d меньше уже применённого от него %d — пир восстановлен из снимка', $hello['max_seq'], $node->cursors->get(Node::cursor('applied_seq', $node->peerNodeId)));
        }
        if ($rollback === null && \is_int($hello['applied_seq'] ?? null) && $hello['applied_seq'] < $node->cursors->get(Node::cursor('peer_acked_seq', $node->peerNodeId))) {
            $rollback = sprintf('applied_seq пира %d меньше подтверждённого им раньше %d — пир восстановлен из снимка', $hello['applied_seq'], $node->cursors->get(Node::cursor('peer_acked_seq', $node->peerNodeId)));
        }
        if ($rollback !== null) {
            // старые подтверждения недействительны: пир помнит только то, что говорит сейчас
            $node->cursors->set(Node::cursor('peer_acked_seq', $node->peerNodeId), \is_int($hello['applied_seq'] ?? null) ? $hello['applied_seq'] : 0);
            RestoreEpoch::markRequired($node, $rollback);
        } elseif (\is_int($hello['applied_seq'] ?? null)) {
            $node->cursors->advance(Node::cursor('peer_acked_seq', $node->peerNodeId), $hello['applied_seq']);
        }
        if (($hello['resync_required'] ?? 0) === 1) {
            RestoreEpoch::markRequired($node, 'пир ждёт полной пересинхронизации');
        }
        if (\is_int($hello['max_seq'] ?? null)) {
            $node->cursors->set(Node::cursor('peer_max_seq', $node->peerNodeId), $hello['max_seq']);
        }
        if (\is_string($hello['clock'] ?? null)) {
            $node->clock->receive(\Dsefremov\Tasksync\Clock\Hlc::parse($hello['clock']), peerNow: true);
        }
        if (\is_int($hello['deps_epoch'] ?? null)) {
            $seen = Node::cursor('peer_deps_epoch', $node->peerNodeId);
            if ($hello['deps_epoch'] !== $node->cursors->get($seen)) {
                $node->cursors->set($seen, $hello['deps_epoch']);
                $node->outbox->wakeWaiting(); // у пира могла появиться зависимость: перепроверить ожидающие сейчас
            }
        }
        $node->cursors->set(Node::cursor('last_hello_from', $node->peerNodeId), $node->now());
    }
}
