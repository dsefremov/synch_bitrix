<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Observe;

use Dsefremov\Tasksync\Db\Db;

/**
 * Сигналы для администратора (ARCH.md 3.11): расхождение часов, нет пульса воркера, пробел seq,
 * несовпадение primary_node и т.п. До админки (этап 7) — таблица b_tasksync_signal и журнал портала.
 */
final class SqlSignalLog
{
    public const CLOCK_SKEW = 'clock_skew';
    public const RESTORE_EPOCH = 'restore_epoch_changed';
    public const HEARTBEAT_MISSING = 'worker_heartbeat_missing';
    public const OUTBOX_DEAD = 'outbox_dead';
    public const GAP_RECEIVED = 'gap_received';
    public const PRIMARY_MISMATCH = 'primary_node_mismatch';

    public function __construct(private readonly Db $db) {}

    public function write(string $code, string $message, int $now): void
    {
        $this->db->execute(
            'INSERT INTO b_tasksync_signal (CODE, MESSAGE, CREATED_AT) VALUES (?, ?, ?)',
            [$code, mb_substr($message, 0, 2000), $now],
        );
    }

    /** @return list<array{code: string, message: string, at: int}> новые сверху */
    public function recent(int $limit = 50, ?string $code = null): array
    {
        $sql = 'SELECT CODE, MESSAGE, CREATED_AT FROM b_tasksync_signal' . ($code === null ? '' : ' WHERE CODE = ?')
            . ' ORDER BY ID DESC LIMIT ' . max(1, $limit);
        $out = [];
        foreach ($this->db->fetchAll($sql, $code === null ? [] : [$code]) as $row) {
            $out[] = ['code' => (string) $row['CODE'], 'message' => (string) $row['MESSAGE'], 'at' => (int) $row['CREATED_AT']];
        }

        return $out;
    }

    public function purge(int $olderThan): int
    {
        return $this->db->execute('DELETE FROM b_tasksync_signal WHERE CREATED_AT < ?', [$olderThan]);
    }
}
