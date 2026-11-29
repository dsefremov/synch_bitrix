<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Bitrix;

use Bitrix\Main\Application;
use Bitrix\Main\Config\Option;
use Dsefremov\Tasksync\Module;
use Dsefremov\Tasksync\Queue\Backoff;
use Dsefremov\Tasksync\Sync\Worker;

/**
 * Агент модуля (раз в минуту, агенты стенда идут из cron: cron_events.php): прогон воркера с блокировкой
 * БД tasksync_worker — тот же замок, что у cli/worker.php, поэтому параллельно они не работают.
 */
final class Agent
{
    public const CALL = '\\Dsefremov\\Tasksync\\Bitrix\\Agent::run();';

    public static function run(): string
    {
        $connection = Application::getConnection();
        if (!$connection->lock('tasksync_worker', 0)) {
            return self::CALL;
        }
        try {
            $s = ServiceFactory::get();
            $worker = new Worker(
                $s->node,
                $s->peerClient(),
                new Backoff(maxAttempts: max(1, (int) Option::get(Module::ID, 'retry_max_attempts', '15'))),
                max(1, (int) Option::get(Module::ID, 'outbox_batch_size', '50')),
            );
            $worker->helloIfDue();
            for ($i = 0; $i < 20; ++$i) { // до 20 пачек за запуск агента
                $stats = $worker->runOnce();
                if ($stats['sent'] + $stats['failed'] === 0) {
                    break;
                }
            }
            foreach (array_merge($worker->log, $s->node->signals) as $line) {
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
