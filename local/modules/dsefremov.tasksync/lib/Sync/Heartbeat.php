<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Sync;

use Dsefremov\Tasksync\Observe\SqlSignalLog;

/**
 * Пульс воркера (ADR-014). Каждый прогон воркера (cron или запасной агент) отмечает время;
 * проверка — из эндпоинта (hello пира раз в минуту), агента и страницы настроек: нет пульса дольше
 * 5 минут — один сигнал на каждый «провал» пульса.
 */
final class Heartbeat
{
    public const STALE_SECONDS = 300;
    /** запасной агент работает, только если cron-воркер молчит дольше этого */
    public const AGENT_TAKEOVER_SECONDS = 120;

    private const BEAT = 'worker_heartbeat';
    private const SIGNALLED = 'worker_heartbeat_signalled';
    private const BEAT_CRON = 'worker_heartbeat_cron';

    /** любой прогон воркера (Worker::runOnce) */
    public static function beat(Node $node): void
    {
        $node->cursors->set(self::BEAT, $node->now());
    }

    /** прогон из cron (cli/worker.php): по нему агент решает, нужен ли запасной путь */
    public static function beatCron(Node $node): void
    {
        $node->cursors->set(self::BEAT_CRON, $node->now());
    }

    /** Запасной агент нужен: cron-воркер молчит дольше AGENT_TAKEOVER_SECONDS */
    public static function agentShouldRun(Node $node): bool
    {
        return $node->now() - $node->cursors->get(self::BEAT_CRON) > self::AGENT_TAKEOVER_SECONDS;
    }

    public static function last(Node $node): int
    {
        return $node->cursors->get(self::BEAT);
    }

    /** true — пульс в норме */
    public static function check(Node $node): bool
    {
        $last = self::last($node);
        $now = $node->now();
        if ($last > 0 && $now - $last <= self::STALE_SECONDS) {
            return true;
        }
        // сигнал один раз на значение пульса (0 — воркер ещё ни разу не запускался)
        if ($node->cursors->get(self::SIGNALLED, -1) !== $last) {
            $node->cursors->set(self::SIGNALLED, $last);
            $node->signal(SqlSignalLog::HEARTBEAT_MISSING, $last === 0
                ? 'воркер синхронизации ни разу не запускался (нет задачи cron?)'
                : sprintf('нет пульса воркера %d с (последний %s)', $now - $last, gmdate('Y-m-d H:i:s', $last) . ' UTC'));
        }

        return false;
    }
}
