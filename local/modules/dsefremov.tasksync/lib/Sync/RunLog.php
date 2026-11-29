<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Sync;

use Dsefremov\Tasksync\Db\Db;

/**
 * Журнал прогонов сверки и пересинхронизации (b_tasksync_run, #30, ARCH 3.13.7 п. 4): кто запустил (cron, cli, admin),
 * dry-run, итог, число расхождений, отчёт. По нему же — «когда была последняя ночная сверка» для расписания и админки.
 *
 * @phpstan-type Run array{id: int, kind: string, triggered_by: string, dry_run: bool, status: string, differ: int, report: array<mixed>|null, error: string|null, started_at: int, finished_at: int|null}
 */
final class RunLog
{
    public const KIND_RECONCILE = 'reconcile';
    public const KIND_RESYNC = 'resync';
    public const STATUS_RUNNING = 'running';
    public const STATUS_DONE = 'done';
    public const STATUS_FAILED = 'failed';

    public function __construct(private readonly Db $db) {}

    public function start(string $kind, string $trigger, bool $dryRun, int $now): int
    {
        $this->db->execute(
            'INSERT INTO b_tasksync_run (KIND, TRIGGERED_BY, DRY_RUN, STATUS, DIFFER, STARTED_AT) VALUES (?, ?, ?, ?, 0, ?)',
            [$kind, substr($trigger, 0, 16), $dryRun ? 1 : 0, self::STATUS_RUNNING, $now],
        );

        return $this->db->lastInsertId();
    }

    /** @param array<mixed> $report */
    public function finish(int $id, int $differ, array $report, int $now): void
    {
        $this->db->execute(
            'UPDATE b_tasksync_run SET STATUS = ?, DIFFER = ?, REPORT = ?, FINISHED_AT = ? WHERE ID = ?',
            [self::STATUS_DONE, $differ, json_encode($report, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), $now, $id],
        );
    }

    public function fail(int $id, string $error, int $now): void
    {
        $this->db->execute(
            'UPDATE b_tasksync_run SET STATUS = ?, ERROR = ?, FINISHED_AT = ? WHERE ID = ?',
            [self::STATUS_FAILED, mb_substr($error, 0, 2000), $now, $id],
        );
    }

    /** Начало последнего прогона вида (кроме dry-run); 0 — не было. Для расписания: неудачный тоже считается попыткой */
    public function lastStarted(string $kind): int
    {
        $row = $this->db->fetchOne('SELECT MAX(STARTED_AT) AS T FROM b_tasksync_run WHERE KIND = ? AND DRY_RUN = 0', [$kind]);

        return $row === null ? 0 : (int) $row['T'];
    }

    /**
     * @return list<Run>
     */
    public function recent(int $limit = 20, ?string $kind = null): array
    {
        $sql = 'SELECT ID, KIND, TRIGGERED_BY, DRY_RUN, STATUS, DIFFER, REPORT, ERROR, STARTED_AT, FINISHED_AT FROM b_tasksync_run'
            . ($kind === null ? '' : ' WHERE KIND = ?') . ' ORDER BY ID DESC LIMIT ' . max(1, $limit);
        $out = [];
        foreach ($this->db->fetchAll($sql, $kind === null ? [] : [$kind]) as $r) {
            $report = $r['REPORT'] === null ? null : json_decode((string) $r['REPORT'], true);
            $out[] = [
                'id' => (int) $r['ID'],
                'kind' => (string) $r['KIND'],
                'triggered_by' => (string) $r['TRIGGERED_BY'],
                'dry_run' => (int) $r['DRY_RUN'] === 1,
                'status' => (string) $r['STATUS'],
                'differ' => (int) $r['DIFFER'],
                'report' => \is_array($report) ? $report : null,
                'error' => $r['ERROR'] === null ? null : (string) $r['ERROR'],
                'started_at' => (int) $r['STARTED_AT'],
                'finished_at' => $r['FINISHED_AT'] === null ? null : (int) $r['FINISHED_AT'],
            ];
        }

        return $out;
    }
}
