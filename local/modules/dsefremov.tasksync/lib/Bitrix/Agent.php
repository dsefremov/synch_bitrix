<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Bitrix;

use Bitrix\Main\Application;
use Bitrix\Main\Config\Option;
use Dsefremov\Tasksync\Module;
use Dsefremov\Tasksync\Queue\Backoff;
use Dsefremov\Tasksync\Sync\Heartbeat;
use Dsefremov\Tasksync\Sync\Worker;

/**
 * Запасной путь воркера (ADR-014). Основной — cli/worker.php из cron раз в минуту. Агент проверяет пульс:
 * если cron-воркер молчит дольше 2 минут, агент сам прогоняет воркер (тот же замок GET_LOCK
 * tasksync_worker, параллельно они не работают); нет пульса дольше 5 минут — сигнал в журнал.
 */
final class Agent
{
    public const CALL = Install\PortalMigration::AGENT;

    public static function run(): string
    {
        $connection = Application::getConnection();
        if (!$connection->lock('tasksync_worker', 0)) {
            return self::CALL;
        }
        try {
            foreach (Install\PortalMigration::runIfBehind() as $line) { // обновили файлы модуля — схема догоняет (ADR-023)
                AddMessage2Log('[tasksync] миграция: ' . $line, Module::ID);
            }
            $s = ServiceFactory::get();
            Heartbeat::check($s->node);
            if (!Heartbeat::agentShouldRun($s->node)) {
                return self::CALL; // cron-воркер жив — агенту делать нечего
            }
            $worker = new Worker(
                $s->node,
                $s->peerClient(),
                new Backoff(maxAttempts: max(1, (int) Option::get(Module::ID, 'retry_max_attempts', '15'))),
                max(1, (int) Option::get(Module::ID, 'outbox_batch_size', '50')),
            );
            $worker->helloIfDue();
            $s->checklistWatch?->tick(); // удаления пунктов без события (ADR-031)
            $s->reminderWatch?->tick(); // правка и удаление напоминаний без событий (ADR-034)
            for ($i = 0; $i < 20; ++$i) { // до 20 пачек за запуск агента
                $stats = $worker->runOnce();
                if ($stats['sent'] + $stats['failed'] === 0) {
                    break;
                }
            }
            foreach ($worker->log as $line) {
                AddMessage2Log('[tasksync] ' . $line, Module::ID);
            }
        } catch (\Throwable $e) {
            AddMessage2Log('[tasksync] агент: ' . $e->getMessage(), Module::ID);
        } finally {
            $connection->unlock('tasksync_worker');
        }

        return self::CALL;
    }
}
