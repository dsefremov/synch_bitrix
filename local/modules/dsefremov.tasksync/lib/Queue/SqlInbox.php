<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Queue;

use Dsefremov\Tasksync\Db\Db;
use Dsefremov\Tasksync\Envelope\Envelope;
use Dsefremov\Tasksync\Registry\SqlGuidRegistry;

/**
 * Входящий журнал (#15, #17): уникальный event_id, op_key, итог применения. Итоговые статусы двигают
 * applied_seq; parked (ждёт зависимость) — нет, отправитель повторит доставку.
 */
final class SqlInbox
{
    public const APPLIED = 'applied';
    public const SKIPPED = 'skipped';
    public const CONFLICT = 'conflict';
    public const FAILED = 'failed';
    public const PARKED = 'parked';
    /** зависимость сейчас нельзя создать (лимит автосоздания…): отправитель ждёт без расхода попыток (ADR-019) */
    public const WAITING_DEP = 'waiting_dep';

    public const FINAL = [self::APPLIED, self::SKIPPED, self::CONFLICT, self::FAILED];

    public function __construct(private readonly Db $db) {}

    /** @return array{status: string, result: array<mixed>}|null */
    public function find(string $eventId): ?array
    {
        $row = $this->db->fetchOne('SELECT STATUS, RESULT FROM b_tasksync_inbox WHERE EVENT_ID = ?', [$eventId]);
        if ($row === null) {
            return null;
        }
        $result = json_decode((string) ($row['RESULT'] ?? '[]'), true);

        return ['status' => (string) $row['STATUS'], 'result' => \is_array($result) ? $result : []];
    }

    /** Та же операция уже применена (другой event_id, то же содержимое) */
    public function opKeyApplied(string $opKey): bool
    {
        return $this->db->fetchOne(
            'SELECT 1 AS X FROM b_tasksync_inbox WHERE OP_KEY = ? AND STATUS IN (?, ?)',
            [$opKey, self::APPLIED, self::CONFLICT],
        ) !== null;
    }

    /**
     * @param array<mixed> $result
     * @param list<string> $waitingFor
     */
    public function record(Envelope $e, string $status, array $result, array $waitingFor, int $now): void
    {
        $json = json_encode($result, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $waiting = $waitingFor === [] ? null : implode(',', $waitingFor);
        // проверка наличия, а не число изменённых строк: MySQL не считает строку с теми же значениями изменённой
        if ($this->db->fetchOne('SELECT 1 AS X FROM b_tasksync_inbox WHERE EVENT_ID = ?', [$e->eventId]) !== null) {
            $this->db->execute(
                'UPDATE b_tasksync_inbox SET STATUS = ?, RESULT = ?, WAITING_FOR = ?, RECEIVED_AT = ? WHERE EVENT_ID = ?',
                [$status, $json, $waiting, $now, $e->eventId],
            );
        } else {
            $this->db->execute(
                'INSERT INTO b_tasksync_inbox (EVENT_ID, OP_KEY, ORIGIN_NODE, SEQ, ENTITY_TYPE, GUID, STATUS, WAITING_FOR, RESULT, RECEIVED_AT) VALUES (?, ?, ?, ?, ?, UNHEX(?), ?, ?, ?, ?)',
                [$e->eventId, $e->opKey, $e->originNode, $e->seq, $e->entityType, SqlGuidRegistry::hex($e->guid), $status, $waiting, $json, $now],
            );
        }
    }

    /** Последний статус приёма по сущности (null — конвертов по ней не было) */
    public function latestStatusForGuid(string $guid): ?string
    {
        $row = $this->db->fetchOne(
            'SELECT STATUS FROM b_tasksync_inbox WHERE GUID = UNHEX(?) ORDER BY RECEIVED_AT DESC, ID DESC LIMIT 1',
            [SqlGuidRegistry::hex($guid)],
        );

        return $row === null ? null : (string) $row['STATUS'];
    }

    /**
     * Последний приём по сущности со статусом и результатом (null — конвертов по ней не было)
     *
     * @return array{status: string, result: array<string, mixed>}|null
     */
    public function latestForGuid(string $guid): ?array
    {
        $row = $this->db->fetchOne(
            'SELECT STATUS, RESULT FROM b_tasksync_inbox WHERE GUID = UNHEX(?) ORDER BY RECEIVED_AT DESC, ID DESC LIMIT 1',
            [SqlGuidRegistry::hex($guid)],
        );
        if ($row === null) {
            return null;
        }
        $result = json_decode((string) ($row['RESULT'] ?? ''), true);
        $out = [];
        foreach (\is_array($result) ? $result : [] as $k => $v) {
            $out[(string) $k] = $v;
        }

        return ['status' => (string) $row['STATUS'], 'result' => $out];
    }

    /** Событие, ждавшее зависимость, закрыто gap: больше не придёт (ADR-012) */
    public function closeParked(string $eventId, int $now): void
    {
        $this->db->execute(
            'UPDATE b_tasksync_inbox SET STATUS = ?, RESULT = ?, WAITING_FOR = NULL, RECEIVED_AT = ? WHERE EVENT_ID = ? AND STATUS = ?',
            [self::SKIPPED, '{"reason":"закрыто gap"}', $now, $eventId, self::PARKED],
        );
    }

    /** Сдвиг applied_seq узла по сплошному префиксу итоговых записей */
    public function contiguousApplied(string $originNode, int $current): int
    {
        $rows = $this->db->fetchAll(
            'SELECT SEQ FROM b_tasksync_inbox WHERE ORIGIN_NODE = ? AND SEQ > ? AND STATUS IN (?, ?, ?, ?) ORDER BY SEQ',
            [$originNode, $current, ...self::FINAL],
        );

        return Watermark::advance($current, array_map(static fn(array $r): int => (int) $r['SEQ'], $rows));
    }

    /** Хранение 30 дней (ARCH.md 3.5) */
    public function purge(int $olderThan): int
    {
        return $this->db->execute(
            'DELETE FROM b_tasksync_inbox WHERE RECEIVED_AT < ? AND STATUS IN (?, ?, ?, ?)',
            [$olderThan, ...self::FINAL],
        );
    }
}
