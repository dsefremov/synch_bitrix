<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Sync;

use Dsefremov\Tasksync\Queue\Backoff;
use Dsefremov\Tasksync\Queue\OutboxEntry;
use Dsefremov\Tasksync\Queue\SqlInbox;
use Dsefremov\Tasksync\Queue\SqlOutbox;
use Dsefremov\Tasksync\Transport\PeerClient;
use Dsefremov\Tasksync\Transport\PeerResponse;

/**
 * Воркер отправки (#15, ARCH.md 3.4): берёт pending, замораживает снимок, шлёт пачкой, разбирает итоги.
 * Сеть/5xx/429 — повтор с растущей паузой; 401/403 — пауза отправки; прочие 4xx — failed без повторов.
 * Один экземпляр на стенд обеспечивает вызывающий (GET_LOCK в CLI-обёртке).
 */
final class Worker
{
    public const AUTH_PAUSE_SECONDS = 300;
    public const HELLO_INTERVAL_SECONDS = 60;
    public const STUCK_SECONDS = 600;

    /** @var list<string> */
    public array $log = [];

    public function __construct(
        private readonly Node $node,
        private readonly PeerClient $client,
        private readonly Backoff $backoff = new Backoff(),
        private readonly int $batchSize = 50,
    ) {}

    /** @return array{sent: int, retry: int, failed: int, dead: int, paused: bool} */
    public function runOnce(): array
    {
        $now = $this->node->now();
        $stats = ['sent' => 0, 'retry' => 0, 'failed' => 0, 'dead' => 0, 'paused' => false];
        if ($this->node->cursors->get('paused_until') > $now) {
            $stats['paused'] = true;

            return $stats;
        }
        $this->node->outbox->releaseStuck($now - self::STUCK_SECONDS, $now);
        $entries = $this->node->outbox->claim($now, $this->batchSize);
        if ($entries === []) {
            return $stats;
        }
        $factory = new EnvelopeFactory($this->node);
        $frozen = [];
        $payloads = [];
        foreach ($entries as $entry) {
            try {
                $entry = $factory->freeze($entry);
            } catch (\Throwable $e) {
                $this->count($stats, $this->node->outbox->markRetry($entry->id, 'freeze: ' . $e->getMessage(), $now, $this->backoff));
                continue;
            }
            $frozen[(string) $entry->eventId] = $entry;
            $payloads[] = (string) $entry->payload;
        }
        if ($frozen === []) {
            return $stats;
        }
        $body = '{"envelopes":[' . implode(',', $payloads) . ']}';
        $response = $this->client->call('receive', $body);
        $data = $response->status === 200 ? $response->json() : null;

        if ($data === null || !\is_array($data['results'] ?? null)) {
            $this->failBatch($frozen, $response, $now, $stats);

            return $stats;
        }
        $handled = [];
        foreach ($data['results'] as $result) {
            if (!\is_array($result) || !\is_string($result['event_id'] ?? null) || !isset($frozen[$result['event_id']])) {
                continue;
            }
            $entry = $frozen[$result['event_id']];
            $handled[$entry->id] = true;
            $status = \is_string($result['status'] ?? null) ? $result['status'] : '';
            $error = \is_string($result['error'] ?? null) ? $result['error'] : $status;
            if (\in_array($status, [SqlInbox::APPLIED, SqlInbox::SKIPPED, SqlInbox::CONFLICT], true)) {
                $this->node->outbox->markSent($entry->id, $now);
                ++$stats['sent'];
            } elseif ($status === SqlInbox::FAILED) {
                $this->node->outbox->markFailed($entry->id, $error, $now);
                ++$stats['failed'];
                $this->log[] = sprintf('seq %d отклонён получателем: %s', (int) $entry->seq, $error);
            } else {
                // parked (ждёт зависимость) или временная ошибка получателя
                $this->count($stats, $this->node->outbox->markRetry($entry->id, $status . ': ' . $error, $now, $this->backoff));
            }
        }
        foreach ($frozen as $entry) {
            if (!isset($handled[$entry->id])) {
                $this->count($stats, $this->node->outbox->markRetry($entry->id, 'нет итога в ответе', $now, $this->backoff));
            }
        }
        if (\is_int($data['applied_seq'] ?? null)) {
            $this->node->cursors->advance(Node::cursor('peer_acked_seq', $this->node->peerNodeId), $data['applied_seq']);
        }

        return $stats;
    }

    /** Отправить hello, если пора (или принудительно); true — пир ответил */
    public function helloIfDue(bool $force = false): bool
    {
        $now = $this->node->now();
        $last = $this->node->cursors->get('last_hello_sent');
        if (!$force && $now - $last < self::HELLO_INTERVAL_SECONDS) {
            return false;
        }
        $this->node->cursors->set('last_hello_sent', $now);
        $response = $this->client->call('hello', json_encode(Hello::build($this->node), JSON_THROW_ON_ERROR));
        $data = $response->status === 200 ? $response->json() : null;
        if ($data === null) {
            $this->log[] = sprintf('hello: HTTP %d %s', $response->status, (string) $response->error);
            if ($response->isAuthError()) {
                $this->node->cursors->set('paused_until', $now + self::AUTH_PAUSE_SECONDS);
            }

            return false;
        }
        Hello::accept($this->node, $data);

        return true;
    }

    /**
     * @param array<string, OutboxEntry>                                         $frozen
     * @param array{sent: int, retry: int, failed: int, dead: int, paused: bool} $stats
     */
    private function failBatch(array $frozen, PeerResponse $response, int $now, array &$stats): void
    {
        $error = sprintf('HTTP %d %s', $response->status, (string) $response->error);
        $this->log[] = 'пачка не доставлена: ' . $error;
        if ($response->isAuthError()) {
            $this->node->cursors->set('paused_until', $now + self::AUTH_PAUSE_SECONDS);
            $stats['paused'] = true;
        }
        foreach ($frozen as $entry) {
            if ($response->isRetryable() || $response->isAuthError() || $response->status === 200) {
                $this->count($stats, $this->node->outbox->markRetry($entry->id, $error, $now, $this->backoff));
            } else {
                $this->node->outbox->markFailed($entry->id, $error, $now);
                ++$stats['failed'];
            }
        }
    }

    /** @param array{sent: int, retry: int, failed: int, dead: int, paused: bool} $stats */
    private function count(array &$stats, string $status): void
    {
        if ($status === SqlOutbox::DEAD) {
            ++$stats['dead'];
        } else {
            ++$stats['retry'];
        }
    }
}
