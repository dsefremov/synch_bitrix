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
    /** получатель ждёт зависимость, которую сейчас нельзя создать (лимит автосоздания…): без расхода попыток (ADR-019) */
    public const WAITING_DEP = 'waiting_dep';
    public const WAITING_RECHECK_SECONDS = 3600;
    public const WAITING_MAX_SECONDS = 7 * 86400;
    /** уровень 1 (ARCH 3.13.3): запись сверх срока или лимита, payload стёрт, GUID — в списке «грязных», seq закрывает gap */
    public const TRIMMED = 'trimmed';
    /** dead letter закрыт: повторён новой записью или закрыт без повтора (комментарий в LAST_ERROR), хранится 30 суток */
    public const CLOSED = 'closed';
    /** необработанные записи — их считают срок хранения и лимит */
    public const UNPROCESSED = [self::PENDING, self::SENDING, self::WAITING_DEP];
    /**
     * Порядок новых записей в партии (ARCH 3.13.4): пользователи → группы → файлы → задачи → пункты и сообщения →
     * удаления в обратном порядке (дочерние → задачи → группы → пользователи). Файлы раньше задач: задача
     * ссылается на файлы (ADR-025). Внутри уровня — по ID (родитель раньше подзадачи), остальное — парковка.
     */
    private const LEVEL_SQL = "CASE WHEN OP = 'delete' THEN 10 + CASE ENTITY_TYPE WHEN 'task' THEN 1 WHEN 'group' THEN 2 WHEN 'user' THEN 3 ELSE 0 END"
        . " ELSE CASE ENTITY_TYPE WHEN 'user' THEN 0 WHEN 'group' THEN 1 WHEN 'file' THEN 2 WHEN 'task' THEN 3 WHEN 'checklist_item' THEN 4 WHEN 'chat_message' THEN 4 ELSE 5 END END";
    public const GAP_PENDING = 'pending';
    public const GAP_SENT = 'sent';

    private const COLUMNS = 'ID, SEQ, EVENT_ID, ENTITY_TYPE, LOWER(HEX(GUID)) AS GUID_HEX, OP, PAYLOAD, STATUS, ATTEMPTS, ACTOR_ID';

    public function __construct(private readonly Db $db) {}

    /**
     * @param int|null $actorId локальный ID пользователя — автора изменения (ADR-018)
     *
     * @return int ID записи (существующей при сжатии)
     */
    public function enqueue(string $entityType, string $guid, string $op, int $now, ?int $actorId = null): int
    {
        $hex = SqlGuidRegistry::hex($guid);
        $actorId = $actorId !== null && $actorId > 0 ? $actorId : null;

        return $this->db->transaction(function () use ($entityType, $hex, $op, $now, $actorId): int {
            $row = $this->db->fetchOne(
                'SELECT ID, OP, ACTOR_ID FROM b_tasksync_outbox WHERE GUID = UNHEX(?) AND STATUS = ? AND PAYLOAD IS NULL ORDER BY ID DESC',
                [$hex, self::PENDING],
            );
            if ($row !== null) {
                $id = (int) $row['ID'];
                if ($row['OP'] === Envelope::OP_RESTORE && $op === Envelope::OP_UPSERT) {
                    // правка после восстановления едет внутри restore (снимок берётся при заморозке)
                    $op = Envelope::OP_RESTORE;
                }
                $actor = $actorId ?? ($row['ACTOR_ID'] === null ? null : (int) $row['ACTOR_ID']);
                $this->db->execute('UPDATE b_tasksync_outbox SET OP = ?, ACTOR_ID = ?, UPDATED_AT = ? WHERE ID = ?', [$op, $actor, $now, $id]);

                return $id;
            }
            $this->db->execute(
                'INSERT INTO b_tasksync_outbox (ENTITY_TYPE, GUID, OP, STATUS, ATTEMPTS, NEXT_ATTEMPT_AT, ACTOR_ID, CREATED_AT, UPDATED_AT) VALUES (?, UNHEX(?), ?, ?, 0, 0, ?, ?, ?)',
                [$entityType, $hex, $op, self::PENDING, $actorId, $now, $now],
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
                'SELECT ' . self::COLUMNS . ' FROM b_tasksync_outbox WHERE STATUS IN (?, ?) AND NEXT_ATTEMPT_AT <= ?'
                . ' ORDER BY CASE WHEN SEQ IS NULL THEN 1 ELSE 0 END, SEQ, ' . self::LEVEL_SQL . ', ID LIMIT ' . max(1, $limit),
                [self::PENDING, self::WAITING_DEP, $now],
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

    /**
     * Получатель ждёт зависимость, которую сейчас нельзя создать: попытка не расходуется, перепроверка
     * через час (или раньше — wakeWaiting). true — запись впервые перешла в ожидание (для сигнала).
     */
    public function markWaitingDep(int $id, string $error, int $now): bool
    {
        $row = $this->db->fetchOne('SELECT WAITING_SINCE FROM b_tasksync_outbox WHERE ID = ?', [$id]);
        $first = $row === null || $row['WAITING_SINCE'] === null;
        $this->db->execute(
            'UPDATE b_tasksync_outbox SET STATUS = ?, NEXT_ATTEMPT_AT = ?, LAST_ERROR = ?, WAITING_SINCE = COALESCE(WAITING_SINCE, ?), UPDATED_AT = ? WHERE ID = ?',
            [self::WAITING_DEP, $now + self::WAITING_RECHECK_SECONDS, mb_substr($error, 0, 2000), $now, $now, $id],
        );

        return $first;
    }

    /** Перепроверить ожидающие сейчас (у получателя подняли лимит или появился пользователь) */
    public function wakeWaiting(): int
    {
        return $this->db->execute('UPDATE b_tasksync_outbox SET NEXT_ATTEMPT_AT = 0 WHERE STATUS = ?', [self::WAITING_DEP]);
    }

    /**
     * Ожидание дольше 7 дней — dead + gap (ADR-012): поток получателя идёт дальше, GUID — на сверку.
     *
     * @return list<OutboxEntry>
     */
    public function expireWaiting(int $now): array
    {
        $out = [];
        foreach ($this->db->fetchAll(
            'SELECT ' . self::COLUMNS . ' FROM b_tasksync_outbox WHERE STATUS = ? AND WAITING_SINCE < ?',
            [self::WAITING_DEP, $now - self::WAITING_MAX_SECONDS],
        ) as $row) {
            $this->setStatus((int) $row['ID'], self::DEAD, $now, 'зависимость не появилась за 7 дней');
            $this->requestGap((int) $row['ID']);
            $out[] = self::entry($row, self::DEAD);
        }

        return $out;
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
            'SELECT 1 AS X FROM b_tasksync_outbox WHERE GUID = UNHEX(?) AND STATUS IN (?, ?, ?)',
            [SqlGuidRegistry::hex($guid), self::PENDING, self::SENDING, self::WAITING_DEP],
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

    /** Повторить записи, ждущие паузы после parked/временной ошибки, сейчас (у пира появилась зависимость) */
    public function wakeRetries(): int
    {
        return $this->db->execute('UPDATE b_tasksync_outbox SET NEXT_ATTEMPT_AT = 0 WHERE STATUS = ? AND ATTEMPTS > 0', [self::PENDING]);
    }

    /**
     * Объём необработанных записей: строки, байты payload, время самой старой (ARCH 3.13.3)
     *
     * @return array{rows: int, bytes: int, oldest: int|null}
     */
    public function usage(): array
    {
        $row = $this->db->fetchOne(
            'SELECT COUNT(*) AS N, COALESCE(SUM(LENGTH(PAYLOAD)), 0) AS B, MIN(CREATED_AT) AS O FROM b_tasksync_outbox WHERE STATUS IN (?, ?, ?)',
            self::UNPROCESSED,
        ) ?? [];

        return ['rows' => (int) ($row['N'] ?? 0), 'bytes' => (int) ($row['B'] ?? 0), 'oldest' => ($row['O'] ?? null) === null ? null : (int) $row['O']];
    }

    /**
     * Кандидаты на уровень 1, от старых к новым: ID, создана, байты payload (только pending и waiting_dep — не sending)
     *
     * @return list<array{id: int, created: int, bytes: int}>
     */
    public function trimCandidates(int $limit): array
    {
        $out = [];
        foreach ($this->db->fetchAll(
            'SELECT ID, CREATED_AT, COALESCE(LENGTH(PAYLOAD), 0) AS B FROM b_tasksync_outbox WHERE STATUS IN (?, ?) ORDER BY ID LIMIT ' . max(1, $limit),
            [self::PENDING, self::WAITING_DEP],
        ) as $row) {
            $out[] = ['id' => (int) $row['ID'], 'created' => (int) $row['CREATED_AT'], 'bytes' => (int) $row['B']];
        }

        return $out;
    }

    /**
     * Перевести запись на уровень 1: незамороженная (только подсказка) удаляется, замороженная — trimmed без
     * payload, её seq закроет gap (ADR-012). GUID в список «грязных» кладёт вызывающий.
     */
    public function trim(int $id, int $now): ?OutboxEntry
    {
        $entry = $this->get($id);
        if ($entry === null) {
            return null;
        }
        if ($entry->seq === null) {
            $this->db->execute('DELETE FROM b_tasksync_outbox WHERE ID = ?', [$id]);
        } else {
            $this->db->execute(
                'UPDATE b_tasksync_outbox SET STATUS = ?, PAYLOAD = NULL, LAST_ERROR = ?, UPDATED_AT = ? WHERE ID = ?',
                [self::TRIMMED, 'уровень 1: сверх срока хранения или лимита outbox', $now, $id],
            );
            $this->requestGap($id);
        }

        return $entry;
    }

    /**
     * Уборка: подтверждённые (sent) и урезанные с подтверждённым gap — через 3 суток, закрытые dead letter —
     * через 30 суток (ARCH 3.13.3)
     */
    public function purge(int $now): int
    {
        $n = $this->db->execute(
            'DELETE FROM b_tasksync_outbox WHERE STATUS IN (?, ?) AND UPDATED_AT < ? AND (GAP_STATE IS NULL OR GAP_STATE = ?)',
            [self::SENT, self::TRIMMED, $now - OutboxLimits::SENT_KEEP_SECONDS, self::GAP_SENT],
        );

        return $n + $this->db->execute(
            'DELETE FROM b_tasksync_outbox WHERE STATUS = ? AND UPDATED_AT < ? AND (GAP_STATE IS NULL OR GAP_STATE = ?)',
            [self::CLOSED, $now - OutboxLimits::CLOSED_KEEP_SECONDS, self::GAP_SENT],
        );
    }

    /** Закрыть запись dead letter (повторена или закрыта без повтора) */
    public function close(int $id, string $comment, int $now): void
    {
        $this->setStatus($id, self::CLOSED, $now, $comment);
    }

    /** @return array{id: int, entity_type: string, guid: string, op: string, status: string}|null */
    public function row(int $id): ?array
    {
        $e = $this->get($id);

        return $e === null ? null : ['id' => $e->id, 'entity_type' => $e->entityType, 'guid' => $e->guid, 'op' => $e->op, 'status' => $e->status];
    }

    /**
     * @param list<string> $statuses
     *
     * @return list<array{id: int, seq: int|null, entity_type: string, guid: string, op: string, status: string, attempts: int, error: string|null, updated_at: int}>
     */
    public function byStatus(array $statuses, ?string $entityType, int $limit): array
    {
        if ($statuses === []) {
            return [];
        }
        $where = 'STATUS IN (' . implode(', ', array_fill(0, \count($statuses), '?')) . ')';
        $params = $statuses;
        if ($entityType !== null) {
            $where .= ' AND ENTITY_TYPE = ?';
            $params[] = $entityType;
        }
        $out = [];
        foreach ($this->db->fetchAll('SELECT ' . self::COLUMNS . ', LAST_ERROR, UPDATED_AT FROM b_tasksync_outbox WHERE ' . $where . ' ORDER BY ID LIMIT ' . max(1, $limit), $params) as $row) {
            $e = self::entry($row, (string) $row['STATUS']);
            $out[] = [
                'id' => $e->id, 'seq' => $e->seq, 'entity_type' => $e->entityType, 'guid' => $e->guid, 'op' => $e->op, 'status' => $e->status,
                'attempts' => $e->attempts, 'error' => ($row['LAST_ERROR'] ?? null) === null ? null : (string) $row['LAST_ERROR'], 'updated_at' => (int) $row['UPDATED_AT'],
            ];
        }

        return $out;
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
            ($row['ACTOR_ID'] ?? null) === null ? null : (int) $row['ACTOR_ID'],
        );
    }
}
