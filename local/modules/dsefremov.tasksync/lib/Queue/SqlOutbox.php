<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Queue;

use Dsefremov\Tasksync\Db\Db;
use Dsefremov\Tasksync\Envelope\Envelope;
use Dsefremov\Tasksync\Guid\Uuid;
use Dsefremov\Tasksync\Registry\SqlGuidRegistry;

/**
 * Исходящая очередь (#15). Запись — подсказка «сущность изменилась»; снимок берётся при «заморозке»
 * (перед первой отправкой): тогда же назначаются SEQ, event_id, op_key, и повторы шлют тот же конверт.
 * Сжатие: пока запись не заморожена, новые правки той же сущности сливаются в неё.
 */
final class SqlOutbox
{
    public const PENDING = 'pending';
    public const SENDING = 'sending';
    public const SENT = 'sent';
    public const FAILED = 'failed';
    public const PARKED = 'parked';
    public const DEAD = 'dead';
    public const GAP_PENDING = 'pending';
    public const GAP_SENT = 'sent';

    private const COLUMNS = 'ID, SEQ, EVENT_ID, ENTITY_TYPE, LOWER(HEX(GUID)) AS GUID_HEX, OP, PAYLOAD, STATUS, ATTEMPTS';

    public function __construct(private readonly Db $db) {}

    /** @return int ID записи (существующей при сжатии) */
    public function enqueue(string $entityType, string $guid, string $op, int $now): int
    {
        $hex = SqlGuidRegistry::hex($guid);

        return $this->db->transaction(function () use ($entityType, $hex, $op, $now): int {
            $row = $this->db->fetchOne(
                'SELECT ID, OP FROM b_tasksync_outbox WHERE GUID = UNHEX(?) AND STATUS = ? AND PAYLOAD IS NULL ORDER BY ID DESC',
                [$hex, self::PENDING],
            );
            if ($row !== null) {
                $id = (int) $row['ID'];
                if ($row['OP'] === Envelope::OP_RESTORE && $op === Envelope::OP_UPSERT) {
                    // правка после восстановления едет внутри restore (снимок берётся при заморозке)
                    $op = Envelope::OP_RESTORE;
                }
                $this->db->execute('UPDATE b_tasksync_outbox SET OP = ?, UPDATED_AT = ? WHERE ID = ?', [$op, $now, $id]);

                return $id;
            }
            $this->db->execute(
                'INSERT INTO b_tasksync_outbox (ENTITY_TYPE, GUID, OP, STATUS, ATTEMPTS, NEXT_ATTEMPT_AT, CREATED_AT, UPDATED_AT) VALUES (?, UNHEX(?), ?, ?, 0, 0, ?, ?)',
                [$entityType, $hex, $op, self::PENDING, $now, $now],
            );

            return $this->db->lastInsertId();
        });
    }

    /**
     * Взять готовые к отправке записи и пометить sending. Сначала замороженные по SEQ (повторы идут
     * в исходном порядке), затем новые по ID. Параллельный запуск исключает блокировка воркера.
     *
     * @return list<OutboxEntry>
     */
    public function claim(int $now, int $limit): array
    {
        return $this->db->transaction(function () use ($now, $limit): array {
            $rows = $this->db->fetchAll(
                'SELECT ' . self::COLUMNS . ' FROM b_tasksync_outbox WHERE STATUS = ? AND NEXT_ATTEMPT_AT <= ?'
                . ' ORDER BY CASE WHEN SEQ IS NULL THEN 1 ELSE 0 END, SEQ, ID LIMIT ' . max(1, $limit),
                [self::PENDING, $now],
            );
            $out = [];
            foreach ($rows as $row) {
                $this->db->execute('UPDATE b_tasksync_outbox SET STATUS = ?, UPDATED_AT = ? WHERE ID = ?', [self::SENDING, $now, (int) $row['ID']]);
                $out[] = self::entry($row, self::SENDING);
            }

            return $out;
        });
    }

    public function freeze(int $id, int $seq, Envelope $envelope, int $now): OutboxEntry
    {
        $payload = json_encode($envelope->toArray(), JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
        $this->db->execute(
            'UPDATE b_tasksync_outbox SET SEQ = ?, EVENT_ID = ?, OP_KEY = ?, OP = ?, PAYLOAD = ?, UPDATED_AT = ? WHERE ID = ?',
            [$seq, $envelope->eventId, $envelope->opKey, $envelope->op, $payload, $now, $id],
        );

        return $this->get($id) ?? throw new \LogicException('Запись outbox пропала');
    }

    public function markSent(int $id, int $now): void
    {
        $this->setStatus($id, self::SENT, $now, null);
    }

    /** Невалидный пакет (4xx): без повторов */
    public function markFailed(int $id, string $error, int $now): void
    {
        $this->setStatus($id, self::FAILED, $now, $error);
    }

    /**
     * Пачка отклонена целиком (4xx) — получатель этих seq не видел: failed без повторов, но seq
     * закрывается служебным gap (ADR-012), иначе водяной знак получателя встанет навсегда.
     */
    public function markFailedUndelivered(int $id, string $error, int $now): void
    {
        $this->setStatus($id, self::FAILED, $now, $error);
        $this->requestGap($id);
    }

    /** Повтор позже или dead, если попытки исчерпаны (замороженный dead получает gap, ADR-012). Возвращает новый статус. */
    public function markRetry(int $id, string $error, int $now, Backoff $backoff): string
    {
        $entry = $this->get($id) ?? throw new \LogicException('Запись outbox пропала');
        $attempts = $entry->attempts + 1;
        $status = $backoff->exhausted($attempts) ? self::DEAD : self::PENDING;
        $this->db->execute(
            'UPDATE b_tasksync_outbox SET STATUS = ?, ATTEMPTS = ?, NEXT_ATTEMPT_AT = ?, LAST_ERROR = ?, UPDATED_AT = ? WHERE ID = ?',
            [$status, $attempts, $now + $backoff->delaySeconds($attempts), mb_substr($error, 0, 2000), $now, $id],
        );
        if ($status === self::DEAD) {
            $this->requestGap($id);
        }

        return $status;
    }

    private function requestGap(int $id): void
    {
        $this->db->execute(
            'UPDATE b_tasksync_outbox SET GAP_STATE = ?, GAP_EVENT_ID = ? WHERE ID = ? AND SEQ IS NOT NULL AND GAP_STATE IS NULL',
            [self::GAP_PENDING, Uuid::v4(), $id],
        );
    }

    /** @return list<array{entry: OutboxEntry, gap_event_id: string, error: string}> seq, которые надо закрыть gap */
    public function pendingGaps(int $limit): array
    {
        $out = [];
        foreach ($this->db->fetchAll(
            'SELECT ' . self::COLUMNS . ', GAP_EVENT_ID, LAST_ERROR FROM b_tasksync_outbox WHERE GAP_STATE = ? ORDER BY SEQ LIMIT ' . max(1, $limit),
            [self::GAP_PENDING],
        ) as $row) {
            $out[] = ['entry' => self::entry($row, (string) $row['STATUS']), 'gap_event_id' => (string) $row['GAP_EVENT_ID'], 'error' => (string) ($row['LAST_ERROR'] ?? '')];
        }

        return $out;
    }

    public function markGapSent(int $id, int $now): void
    {
        $this->db->execute('UPDATE b_tasksync_outbox SET GAP_STATE = ?, UPDATED_AT = ? WHERE ID = ?', [self::GAP_SENT, $now, $id]);
    }

    /** Есть неотправленная или неподтверждённая запись по сущности */
    public function hasUnsent(string $guid): bool
    {
        return $this->db->fetchOne(
            'SELECT 1 AS X FROM b_tasksync_outbox WHERE GUID = UNHEX(?) AND STATUS IN (?, ?)',
            [SqlGuidRegistry::hex($guid), self::PENDING, self::SENDING],
        ) !== null;
    }

    /** Вернуть «зависшие» sending (падение воркера) в pending */
    public function releaseStuck(int $olderThan, int $now): int
    {
        return $this->db->execute(
            'UPDATE b_tasksync_outbox SET STATUS = ?, UPDATED_AT = ? WHERE STATUS = ? AND UPDATED_AT < ?',
            [self::PENDING, $now, self::SENDING, $olderThan],
        );
    }

    public function get(int $id): ?OutboxEntry
    {
        $row = $this->db->fetchOne('SELECT ' . self::COLUMNS . ' FROM b_tasksync_outbox WHERE ID = ?', [$id]);

        return $row === null ? null : self::entry($row, (string) $row['STATUS']);
    }

    /** @return array<string, int> */
    public function countByStatus(): array
    {
        $out = [];
        foreach ($this->db->fetchAll('SELECT STATUS, COUNT(*) AS N FROM b_tasksync_outbox GROUP BY STATUS') as $row) {
            $out[(string) $row['STATUS']] = (int) $row['N'];
        }
        ksort($out);

        return $out;
    }

    /** @return list<OutboxEntry> */
    public function all(): array
    {
        $out = [];
        foreach ($this->db->fetchAll('SELECT ' . self::COLUMNS . ' FROM b_tasksync_outbox ORDER BY ID') as $row) {
            $out[] = self::entry($row, (string) $row['STATUS']);
        }

        return $out;
    }

    private function setStatus(int $id, string $status, int $now, ?string $error): void
    {
        $this->db->execute(
            'UPDATE b_tasksync_outbox SET STATUS = ?, LAST_ERROR = ?, UPDATED_AT = ? WHERE ID = ?',
            [$status, $error === null ? null : mb_substr($error, 0, 2000), $now, $id],
        );
    }

    /** @param array<string, scalar|null> $row */
    private static function entry(array $row, string $status): OutboxEntry
    {
        return new OutboxEntry(
            (int) $row['ID'],
            $row['SEQ'] === null ? null : (int) $row['SEQ'],
            $row['EVENT_ID'] === null ? null : (string) $row['EVENT_ID'],
            (string) $row['ENTITY_TYPE'],
            Uuid::fromBinary((string) hex2bin((string) $row['GUID_HEX'])),
            (string) $row['OP'],
            $row['PAYLOAD'] === null ? null : (string) $row['PAYLOAD'],
            $status,
            (int) $row['ATTEMPTS'],
        );
    }
}
