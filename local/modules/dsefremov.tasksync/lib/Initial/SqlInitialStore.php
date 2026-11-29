<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Initial;

use Dsefremov\Tasksync\Db\Db;
use Dsefremov\Tasksync\Guid\Uuid;
use Dsefremov\Tasksync\Registry\SqlGuidRegistry;

/** Чекпоинты, неоднозначные пары и отчёты первичной выгрузки (ADR-024) */
final class SqlInitialStore
{
    public const OPEN = 'open';
    public const LINK = 'link';
    public const DISTINCT = 'distinct';
    public const DEFER = 'defer';
    public const RESOLVED = 'resolved';

    public function __construct(private readonly Db $db) {}

    /** @return array{last_id: int, done: bool} */
    public function progress(string $phase, string $type): array
    {
        $row = $this->db->fetchOne('SELECT LAST_ID, DONE FROM b_tasksync_stamp_progress WHERE PHASE = ? AND ENTITY_TYPE = ?', [$phase, $type]);

        return ['last_id' => (int) ($row['LAST_ID'] ?? 0), 'done' => (int) ($row['DONE'] ?? 0) === 1];
    }

    public function checkpoint(string $phase, string $type, int $lastId, bool $done, int $now): void
    {
        if ($this->db->fetchOne('SELECT 1 AS X FROM b_tasksync_stamp_progress WHERE PHASE = ? AND ENTITY_TYPE = ?', [$phase, $type]) === null) {
            $this->db->execute('INSERT INTO b_tasksync_stamp_progress (PHASE, ENTITY_TYPE, LAST_ID, DONE, UPDATED_AT) VALUES (?, ?, ?, ?, ?)', [$phase, $type, $lastId, $done ? 1 : 0, $now]);
        } else {
            $this->db->execute('UPDATE b_tasksync_stamp_progress SET LAST_ID = ?, DONE = ?, UPDATED_AT = ? WHERE PHASE = ? AND ENTITY_TYPE = ?', [$lastId, $done ? 1 : 0, $now, $phase, $type]);
        }
    }

    public function resetProgress(string $phase): void
    {
        $this->db->execute('DELETE FROM b_tasksync_stamp_progress WHERE PHASE = ?', [$phase]);
    }

    /** @param list<int> $candidates */
    public function saveCandidate(string $type, string $peerGuid, array $candidates, string $reason, int $now): void
    {
        $hex = SqlGuidRegistry::hex($peerGuid);
        $json = json_encode($candidates, JSON_THROW_ON_ERROR);
        $row = $this->db->fetchOne('SELECT STATUS FROM b_tasksync_match_candidate WHERE ENTITY_TYPE = ? AND PEER_GUID = UNHEX(?)', [$type, $hex]);
        if ($row === null) {
            $this->db->execute(
                'INSERT INTO b_tasksync_match_candidate (ENTITY_TYPE, PEER_GUID, CANDIDATES, REASON, STATUS, DECISION_LOCAL_ID, CREATED_AT, UPDATED_AT) VALUES (?, UNHEX(?), ?, ?, ?, NULL, ?, ?)',
                [$type, $hex, $json, mb_substr($reason, 0, 255), self::OPEN, $now, $now],
            );
        } elseif ($row['STATUS'] === self::OPEN) {
            $this->db->execute('UPDATE b_tasksync_match_candidate SET CANDIDATES = ?, REASON = ?, UPDATED_AT = ? WHERE ENTITY_TYPE = ? AND PEER_GUID = UNHEX(?)', [$json, mb_substr($reason, 0, 255), $now, $type, $hex]);
        }
    }

    /** @return array{status: string, candidates: list<int>, decision_local_id: int|null, reason: string}|null */
    public function candidate(string $type, string $peerGuid): ?array
    {
        $row = $this->db->fetchOne('SELECT STATUS, CANDIDATES, DECISION_LOCAL_ID, REASON FROM b_tasksync_match_candidate WHERE ENTITY_TYPE = ? AND PEER_GUID = UNHEX(?)', [$type, SqlGuidRegistry::hex($peerGuid)]);

        return $row === null ? null : self::row($row);
    }

    /**
     * @return list<array{type: string, peer_guid: string, status: string, candidates: list<int>, decision_local_id: int|null, reason: string}>
     */
    public function candidates(?string $status = null): array
    {
        $rows = $status === null
            ? $this->db->fetchAll('SELECT ENTITY_TYPE, LOWER(HEX(PEER_GUID)) AS G, STATUS, CANDIDATES, DECISION_LOCAL_ID, REASON FROM b_tasksync_match_candidate ORDER BY ID')
            : $this->db->fetchAll('SELECT ENTITY_TYPE, LOWER(HEX(PEER_GUID)) AS G, STATUS, CANDIDATES, DECISION_LOCAL_ID, REASON FROM b_tasksync_match_candidate WHERE STATUS = ? ORDER BY ID', [$status]);
        $out = [];
        foreach ($rows as $r) {
            $out[] = ['type' => (string) $r['ENTITY_TYPE'], 'peer_guid' => Uuid::fromBinary((string) hex2bin((string) $r['G']))] + self::row($r);
        }

        return $out;
    }

    /** Локальный элемент — кандидат нерешённой пары: GUID не получает, не отправляется (ARCH 3.12.6) */
    public function isPending(string $type, int $localId): bool
    {
        foreach ($this->db->fetchAll('SELECT CANDIDATES FROM b_tasksync_match_candidate WHERE ENTITY_TYPE = ? AND STATUS IN (?, ?)', [$type, self::OPEN, self::DEFER]) as $r) {
            if (\in_array($localId, self::ids((string) $r['CANDIDATES']), true)) {
                return true;
            }
        }

        return false;
    }

    public function decide(string $type, string $peerGuid, string $decision, ?int $localId, int $now): bool
    {
        return $this->db->execute(
            'UPDATE b_tasksync_match_candidate SET STATUS = ?, DECISION_LOCAL_ID = ?, UPDATED_AT = ? WHERE ENTITY_TYPE = ? AND PEER_GUID = UNHEX(?)',
            [$decision, $localId, $now, $type, SqlGuidRegistry::hex($peerGuid)],
        ) > 0;
    }

    public function markResolved(string $type, string $peerGuid, int $now): void
    {
        $this->db->execute('UPDATE b_tasksync_match_candidate SET STATUS = ?, UPDATED_AT = ? WHERE ENTITY_TYPE = ? AND PEER_GUID = UNHEX(?) AND STATUS = ?', [self::RESOLVED, $now, $type, SqlGuidRegistry::hex($peerGuid), self::LINK]);
    }

    /** @param array<string, mixed> $report */
    public function saveRun(string $phase, bool $dryRun, array $report, int $startedAt, int $finishedAt): int
    {
        $this->db->execute(
            'INSERT INTO b_tasksync_initial_run (PHASE, DRY_RUN, REPORT, STARTED_AT, FINISHED_AT) VALUES (?, ?, ?, ?, ?)',
            [$phase, $dryRun ? 1 : 0, json_encode($report, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), $startedAt, $finishedAt],
        );

        return $this->db->lastInsertId();
    }

    /** @return array{id: int, report: array<string, mixed>, finished_at: int}|null */
    public function lastRun(string $phase, bool $dryRun = false): ?array
    {
        $row = $this->db->fetchOne('SELECT ID, REPORT, FINISHED_AT FROM b_tasksync_initial_run WHERE PHASE = ? AND DRY_RUN = ? ORDER BY ID DESC LIMIT 1', [$phase, $dryRun ? 1 : 0]);
        if ($row === null) {
            return null;
        }
        $report = json_decode((string) $row['REPORT'], true);
        $out = [];
        foreach (\is_array($report) ? $report : [] as $k => $v) {
            $out[(string) $k] = $v;
        }

        return ['id' => (int) $row['ID'], 'report' => $out, 'finished_at' => (int) $row['FINISHED_AT']];
    }

    /**
     * @param array<string, scalar|null> $r
     *
     * @return array{status: string, candidates: list<int>, decision_local_id: int|null, reason: string}
     */
    private static function row(array $r): array
    {
        return [
            'status' => (string) $r['STATUS'],
            'candidates' => self::ids((string) $r['CANDIDATES']),
            'decision_local_id' => $r['DECISION_LOCAL_ID'] === null ? null : (int) $r['DECISION_LOCAL_ID'],
            'reason' => (string) $r['REASON'],
        ];
    }

    /** @return list<int> */
    private static function ids(string $json): array
    {
        $list = json_decode($json, true);

        return \is_array($list) ? array_values(array_map(intval(...), array_filter($list, is_numeric(...)))) : [];
    }
}
