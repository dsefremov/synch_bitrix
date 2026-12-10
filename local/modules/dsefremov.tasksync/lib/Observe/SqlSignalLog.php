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
    /** outbox на 80 % срока хранения или лимита (#28, ARCH 3.13.3) */
    public const OUTBOX_NEAR_LIMIT = 'outbox_near_limit';
    /** записи outbox сверх срока/лимита переведены на уровень 1 (список «грязных» GUID) */
    public const OUTBOX_OVERFLOW = 'outbox_overflow';
    /** получатель запросил у пира зависимость, которой ждёт дольше dependency_request_minutes (по умолчанию 10 минут) (ARCH 3.13.4) */
    public const DEPENDENCY_REQUESTED = 'dependency_requested';
    /** пара ждёт полной пересинхронизации (#29, ARCH 3.13.7) */
    public const RESYNC_REQUIRED = 'resync_required';
    /** стенд сам обнаружил восстановление своей БД из бэкапа (метка вне БД) */
    public const RESTORE_DETECTED = 'restore_detected';
    /** полная пересинхронизация применена (отчёт) */
    public const RESYNC_DONE = 'resync_done';
    /** отказ подписанному запросу (подпись, nonce, время, IP) — не чаще раза в 10 минут (ARCH 3.13.8) */
    public const AUTH_FAILED = 'auth_failed';
    /** сверка по хэшам нашла расхождения (#30) */
    public const RECONCILE_DIFF = 'reconcile_diff';
    public const GAP_RECEIVED = 'gap_received';
    public const PRIMARY_MISMATCH = 'primary_node_mismatch';
    public const WAITING_DEP = 'waiting_dep';
    public const GUID_ALIAS = 'guid_alias';
    public const MATCH_AMBIGUOUS = 'match_ambiguous';
    /** журнал: от чьего имени создана копия файла в чате задачи (автор или системный пользователь) */
    public const CHAT_FILE_COPY = 'chat_file_copy';
    /** уровень сигнала по коду: info — к сведению, warn — нужно внимание (по умолчанию) */
    public const INFO_CODES = [self::GUID_ALIAS, self::CHAT_FILE_COPY, 'chat_attachment_wait'];

    public function __construct(private readonly Db $db) {}

    public function write(string $code, string $message, int $now): void
    {
        $this->db->execute(
            'INSERT INTO b_tasksync_signal (CODE, LEVEL, MESSAGE, CREATED_AT) VALUES (?, ?, ?, ?)',
            [$code, self::level($code), mb_substr($message, 0, 2000), $now],
        );
    }

    public static function level(string $code): string
    {
        return \in_array($code, self::INFO_CODES, true) ? 'info' : 'warn';
    }

    /** @return list<array{code: string, level: string, message: string, at: int}> новые сверху */
    public function recent(int $limit = 50, ?string $code = null): array
    {
        $sql = 'SELECT CODE, LEVEL, MESSAGE, CREATED_AT FROM b_tasksync_signal' . ($code === null ? '' : ' WHERE CODE = ?')
            . ' ORDER BY ID DESC LIMIT ' . max(1, $limit);
        $out = [];
        foreach ($this->db->fetchAll($sql, $code === null ? [] : [$code]) as $row) {
            $out[] = ['code' => (string) $row['CODE'], 'level' => (string) $row['LEVEL'], 'message' => (string) $row['MESSAGE'], 'at' => (int) $row['CREATED_AT']];
        }

        return $out;
    }

    /**
     * Сигналы не старше $since (новые первыми) — для алертов
     *
     * @return list<array{code: string, level: string, message: string, at: int}>
     */
    public function since(int $since, int $limit = 500): array
    {
        $out = [];
        foreach ($this->db->fetchAll('SELECT CODE, LEVEL, MESSAGE, CREATED_AT FROM b_tasksync_signal WHERE CREATED_AT >= ? ORDER BY ID DESC LIMIT ' . max(1, $limit), [$since]) as $row) {
            $out[] = ['code' => (string) $row['CODE'], 'level' => (string) $row['LEVEL'], 'message' => (string) $row['MESSAGE'], 'at' => (int) $row['CREATED_AT']];
        }

        return $out;
    }

    public function purge(int $olderThan): int
    {
        return $this->db->execute('DELETE FROM b_tasksync_signal WHERE CREATED_AT < ?', [$olderThan]);
    }
}
