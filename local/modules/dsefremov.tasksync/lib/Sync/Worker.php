<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Sync;

use Dsefremov\Tasksync\Observe\SqlSignalLog;
use Dsefremov\Tasksync\Queue\Backoff;
use Dsefremov\Tasksync\Queue\OutboxEntry;
use Dsefremov\Tasksync\Queue\SqlDirtyList;
use Dsefremov\Tasksync\Queue\SqlInbox;
use Dsefremov\Tasksync\Queue\SqlOutbox;
use Dsefremov\Tasksync\Transport\PeerClient;
use Dsefremov\Tasksync\Transport\PeerResponse;

/**
 * Воркер отправки (#15, ARCH.md 3.4): берёт pending, замораживает снимок, шлёт пачкой, разбирает итоги.
 * Сеть/5xx/429 — повтор с растущей паузой; 401/403 — пауза отправки; прочие 4xx — failed без повторов.
 * Один экземпляр на стенд обеспечивает вызывающий (GET_LOCK в CLI-обёртке и агенте). Каждый прогон —
 * пульс (ADR-014); без рукопожатия hello с совпавшим primary_node отправки нет (ADR-013); dead и
 * отклонённые пачки закрываются конвертом gap (ADR-012).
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

    /**
     * Прогон: отправка пачки, затем очередь скачивания файлов (ADR-022) — уже после коммита приёма.
     *
     * @return array{sent: int, retry: int, failed: int, dead: int, gaps: int, waiting: int, paused: bool, blocked: bool, files: int}
     */
    public function runOnce(): array
    {
        $stats = $this->send() + ['files' => 0];
        if (!$stats['paused'] && !$stats['blocked']) {
            $downloads = new FileDownloads($this->node, $this->backoff);
            $files = $downloads->run();
            $stats['files'] = $files['done'] + $files['retry'] + $files['dead'];
            array_push($this->log, ...$downloads->log);
        }

        return $stats;
    }

    /** @return array{sent: int, retry: int, failed: int, dead: int, gaps: int, waiting: int, paused: bool, blocked: bool} */
    private function send(): array
    {
        $now = $this->node->now();
        $stats = ['sent' => 0, 'retry' => 0, 'failed' => 0, 'dead' => 0, 'gaps' => 0, 'waiting' => 0, 'paused' => false, 'blocked' => false];
        Heartbeat::beat($this->node);
        RestoreEpoch::checkLocal($this->node); // БД восстановлена из бэкапа — новая эпоха (#29)
        if ($this->node->cursors->get('paused_until') > $now || \Dsefremov\Tasksync\Initial\InitialSync::held($this->node)) {
            // пауза после отказа подписи или на время первичной выгрузки (cli/initial.php hold)
            $stats['paused'] = true;

            return $stats;
        }
        // без рукопожатия с совпавшим primary_node синхронизация не начинается (ADR-013)
        if (!Hello::handshakeDone($this->node)) {
            if (!$this->helloIfDue(!Hello::blocked($this->node))) {
                $stats['blocked'] = true;

                return $stats;
            }
        } else {
            $this->helloIfDue(); // раз в минуту: водяные знаки и deps_epoch пира (ADR-019)
        }
        if (RestoreEpoch::required($this->node)) {
            // пара ждёт полной пересинхронизации (#29): живой поток стоит, hello идёт
            $stats['paused'] = true;
            $this->log[] = 'resync_required: отправка остановлена до полной пересинхронизации (cli/resync.php на стенде 1)';

            return $stats;
        }
        $this->node->outbox->releaseStuck($now - self::STUCK_SECONDS, $now);
        // срок хранения и лимит outbox: сверх — уровень 1 (#28); пир на связи — дозагрузка по «грязным» GUID
        $retention = (new \Dsefremov\Tasksync\Queue\Retention($this->node))->run();
        if ($retention['trimmed'] > 0) {
            $this->log[] = sprintf('outbox: %d записей переведены на уровень 1 (список «грязных» GUID)', $retention['trimmed']);
        }
        if ($retention['error'] !== null) {
            $this->log[] = $retention['error'];
        }
        $caught = (new CatchUp($this->node))->run();
        if ($caught > 0) {
            $this->log[] = sprintf('уровень 1: текущее состояние %d сущностей поставлено в outbox', $caught);
        }
        // получатель: событие ждёт зависимость дольше dependency_request_minutes (10 мин по умолчанию) — запросить её у пира (ARCH 3.13.4)
        $requested = (new DependencyRequests($this->node, $this->client))->run();
        if ($requested > 0) {
            $this->log[] = sprintf('запрошено у пира недостающих зависимостей: %d', $requested);
        }
        foreach ($this->node->outbox->expireWaiting($now) as $expired) {
            ++$stats['dead'];
            $this->node->dirty->add($expired->guid, $expired->entityType, SqlDirtyList::REASON_DEAD, $now);
            $this->node->signal(SqlSignalLog::OUTBOX_DEAD, sprintf('outbox #%d (%s %s, seq %s) — dead: зависимость у пира не появилась за 7 дней; seq закрыт gap', $expired->id, $expired->entityType, $expired->guid, $expired->seq === null ? '-' : (string) $expired->seq));
        }
        $entries = $this->node->outbox->claim($now, $this->batchSize);
        $factory = new EnvelopeFactory($this->node);
        $frozen = [];
        $payloads = [];
        foreach ($entries as $entry) {
            try {
                $entry = $factory->freeze($entry);
            } catch (\Throwable $e) {
                $this->retry($entry, 'freeze: ' . $e->getMessage(), $now, $stats);
                continue;
            }
            $frozen[(string) $entry->eventId] = $entry;
            $payloads[] = (string) $entry->payload;
        }
        // seq, которые получатель не дождётся, закрываются служебным gap (ADR-012)
        $gaps = [];
        foreach ($this->node->outbox->pendingGaps($this->batchSize) as $gap) {
            $envelope = $factory->gap($gap['entry'], $gap['gap_event_id'], $gap['error']);
            $gaps[$gap['gap_event_id']] = $gap['entry'];
            $payloads[] = json_encode($envelope->toArray(), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        }
        if ($payloads === []) {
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
            if (\is_array($result) && \is_string($result['event_id'] ?? null) && isset($gaps[$result['event_id']])) {
                if (\in_array($result['status'] ?? null, [SqlInbox::APPLIED, SqlInbox::SKIPPED, SqlInbox::CONFLICT], true)) {
                    $this->node->outbox->markGapSent($gaps[$result['event_id']]->id, $now);
                    ++$stats['gaps'];
                }
                continue;
            }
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
            } elseif ($status === SqlInbox::WAITING_DEP) {
                ++$stats['waiting'];
                if ($this->node->outbox->markWaitingDep($entry->id, $error, $now)) {
                    $this->node->signal(SqlSignalLog::WAITING_DEP, sprintf('outbox #%d (%s %s, seq %d) ждёт у пира зависимость, которую там нельзя создать: %s; перепроверка раз в час, поток не блокируется', $entry->id, $entry->entityType, $entry->guid, (int) $entry->seq, $error));
                }
            } elseif ($status === SqlInbox::FAILED) {
                $this->node->outbox->markFailed($entry->id, $error, $now);
                ++$stats['failed'];
                $this->log[] = sprintf('seq %d отклонён получателем: %s', (int) $entry->seq, $error);
            } else {
                // parked (ждёт зависимость) или временная ошибка получателя
                $this->retry($entry, $status . ': ' . $error, $now, $stats);
            }
        }
        foreach ($frozen as $entry) {
            if (!isset($handled[$entry->id])) {
                $this->retry($entry, 'нет итога в ответе', $now, $stats);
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
        RestoreEpoch::checkLocal($this->node); // hello уходит уже с новой эпохой, если БД восстановлена
        $response = $this->client->call('hello', json_encode(Hello::build($this->node), JSON_THROW_ON_ERROR));
        $data = $response->status === 200 ? $response->json() : null;
        if ($response->status === 409) {
            // пир отверг рукопожатие: у него другой primary_node (ADR-013)
            if (!Hello::blocked($this->node)) {
                $this->node->signal(SqlSignalLog::PRIMARY_MISMATCH, sprintf('пир %s отклонил hello: primary_node не совпадает (здесь %s); синхронизация остановлена', $this->node->peerNodeId, $this->node->primaryNode));
            }
            $this->node->cursors->set(Hello::MISMATCH, 1);
            $this->node->cursors->set(Hello::HANDSHAKE_AT, 0);

            return false;
        }
        if ($data === null) {
            $this->log[] = sprintf('hello: HTTP %d %s', $response->status, (string) $response->error);
            if ($response->isAuthError()) {
                $this->node->cursors->set('paused_until', $now + self::AUTH_PAUSE_SECONDS);
            }

            return false;
        }
        try {
            Hello::accept($this->node, $data);
        } catch (PrimaryNodeMismatchException $e) {
            $this->log[] = sprintf('hello: primary_node не совпадает (здесь %s, у пира %s) — синхронизация остановлена', $e->ours, $e->theirs);

            return false;
        }

        return true;
    }

    /**
     * @param array<string, OutboxEntry>                                         $frozen
     * @param array{sent: int, retry: int, failed: int, dead: int, gaps: int, waiting: int, paused: bool, blocked: bool} $stats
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
                $this->retry($entry, $error, $now, $stats);
            } else {
                // получатель этих seq не видел: failed + gap (ADR-012)
                $this->node->outbox->markFailedUndelivered($entry->id, $error, $now);
                $this->node->dirty->add($entry->guid, $entry->entityType, SqlDirtyList::REASON_DEAD, $now);
                ++$stats['failed'];
            }
        }
    }

    /** @param array{sent: int, retry: int, failed: int, dead: int, gaps: int, waiting: int, paused: bool, blocked: bool} $stats */
    private function retry(OutboxEntry $entry, string $error, int $now, array &$stats): void
    {
        if ($this->node->outbox->markRetry($entry->id, $error, $now, $this->backoff) !== SqlOutbox::DEAD) {
            ++$stats['retry'];

            return;
        }
        ++$stats['dead'];
        // сущность — в список «грязных» (сверка перешлёт состояние), seq закроет gap (ADR-012)
        $this->node->dirty->add($entry->guid, $entry->entityType, SqlDirtyList::REASON_DEAD, $now);
        $this->node->signal(SqlSignalLog::OUTBOX_DEAD, sprintf('outbox #%d (%s %s, seq %s) — dead после %d попыток: %s', $entry->id, $entry->entityType, $entry->guid, $entry->seq === null ? '-' : (string) $entry->seq, $this->backoff->maxAttempts, $error));
    }
}
