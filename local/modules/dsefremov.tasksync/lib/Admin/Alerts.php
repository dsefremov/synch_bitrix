<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Admin;

use Dsefremov\Tasksync\Entity\AutocreateLimit;
use Dsefremov\Tasksync\Observe\SqlSignalLog;

/**
 * Алерты по сигналам ARCH 3.13.8 (#32): нет связи > 5 мин / > 1 ч, outbox > 80 % лимита, появился dead letter,
 * parked > 24 ч, resync_required, расхождение часов > 5 с, смена restore_epoch, лимит автосоздания, ошибки подписи;
 * плюс нет пульса воркера, несовпадение primary_node, неоднозначные пары и расхождения сверки. Правила — по
 * состоянию пары (PairStatus) и журналу сигналов за окно; доставка — страница модуля и уведомление админки
 * (CAdminNotify, ADR-030). Каждый алерт: code, level (error|warning|info), text.
 *
 * @phpstan-import-type Status from PairStatus
 */
final class Alerts
{
    public const WINDOW_SECONDS = 86400;
    public const OFFLINE_ERROR_SECONDS = 3600;
    /** коды сигналов, которые сами по себе — алерт, если были за окно */
    private const SIGNAL_ALERTS = [
        SqlSignalLog::CLOCK_SKEW => 'warning',
        SqlSignalLog::RESTORE_EPOCH => 'error',
        SqlSignalLog::RESTORE_DETECTED => 'error',
        AutocreateLimit::SIGNAL => 'warning',
        SqlSignalLog::AUTH_FAILED => 'warning',
        SqlSignalLog::RECONCILE_DIFF => 'info',
        SqlSignalLog::OUTBOX_OVERFLOW => 'error',
    ];

    /**
     * @param Status $status PairStatus::collect()
     * @param list<array{code: string, level: string, message: string, at: int}> $signals свежие сигналы (новые первыми)
     *
     * @return list<array{code: string, level: string, text: string}>
     */
    public static function evaluate(array $status, array $signals): array
    {
        $now = $status['now'];
        $out = [];
        if ($status['resync_required']) {
            $out[] = ['code' => 'resync_required', 'level' => 'error', 'text' => 'пара в resync_required: нужна полная пересинхронизация (кнопка на стенде 1)'];
        }
        $hello = $status['last_hello_from_peer'];
        $silent = $hello === null ? null : $now - $hello;
        if ($silent === null || $silent > PairStatus::OFFLINE_SECONDS) {
            $out[] = [
                'code' => 'no_link',
                'level' => $silent === null || $silent > self::OFFLINE_ERROR_SECONDS ? 'error' : 'warning',
                'text' => $silent === null ? 'от пира ещё не было hello' : sprintf('нет связи с пиром %s (последний hello %d мин назад)', $status['peer'], intdiv($silent, 60)),
            ];
        }
        if (!$status['heartbeat_ok']) {
            $out[] = ['code' => SqlSignalLog::HEARTBEAT_MISSING, 'level' => 'error', 'text' => $status['heartbeat'] === null ? 'воркер ни разу не запускался (нет задачи cron?)' : sprintf('нет пульса воркера %d мин', intdiv($now - $status['heartbeat'], 60))];
        }
        $l = $status['limits'];
        $pct = max($l['rows_pct'], $l['bytes_pct'], $l['age_pct']);
        if ($pct >= $l['warn_pct']) {
            $out[] = ['code' => SqlSignalLog::OUTBOX_NEAR_LIMIT, 'level' => $pct >= 100 ? 'error' : 'warning', 'text' => sprintf('outbox заполнен на %.1f %% лимита (строки %.1f %%, объём %.1f %%, возраст %.1f %%)', $pct, $l['rows_pct'], $l['bytes_pct'], $l['age_pct'])];
        }
        if ($status['dead_letter'] > 0) {
            $out[] = ['code' => SqlSignalLog::OUTBOX_DEAD, 'level' => 'error', 'text' => sprintf('dead letter: %d записей (повторить или закрыть на странице «Dead letter»)', $status['dead_letter'])];
        }
        if ($status['inbox_parked_oldest'] !== null && $now - $status['inbox_parked_oldest'] > PairStatus::PARKED_ALERT_SECONDS) {
            $out[] = ['code' => 'parked_long', 'level' => 'warning', 'text' => sprintf('событие ждёт зависимость дольше 24 ч (parked: %d)', $status['inbox_parked'])];
        }
        if ($status['primary_mismatch']) {
            $out[] = ['code' => SqlSignalLog::PRIMARY_MISMATCH, 'level' => 'error', 'text' => 'стенды по-разному считают стенд 1 (primary_node): обмен остановлен'];
        }
        if ($status['candidates_open'] > 0) {
            $out[] = ['code' => SqlSignalLog::MATCH_AMBIGUOUS, 'level' => 'warning', 'text' => sprintf('неоднозначные пары ждут решения: %d', $status['candidates_open'])];
        }
        foreach ($status['warnings'] as $w) {
            $out[] = ['code' => 'config', 'level' => 'warning', 'text' => $w];
        }
        $seen = [];
        foreach ($signals as $s) {
            $level = self::SIGNAL_ALERTS[$s['code']] ?? null;
            if ($level === null || isset($seen[$s['code']]) || $now - $s['at'] > self::WINDOW_SECONDS) {
                continue;
            }
            $seen[$s['code']] = true;
            $out[] = ['code' => $s['code'], 'level' => $level, 'text' => $s['message']];
        }

        return $out;
    }
}
