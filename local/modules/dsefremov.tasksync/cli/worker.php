<?php

// Воркер синхронизации (#15, ARCH.md 3.4). Запуск из cron раз в минуту:
//   php -f /opt/www/local/modules/dsefremov.tasksync/cli/worker.php -- [--loop=55] [--hello]
// Один экземпляр на стенд: именованная блокировка БД (GET_LOCK). Код возврата 0 — норма, 2 — уже запущен.
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit(1);
}
$_SERVER['DOCUMENT_ROOT'] = $_SERVER['DOCUMENT_ROOT'] ?? '';
if ($_SERVER['DOCUMENT_ROOT'] === '') {
    $_SERVER['DOCUMENT_ROOT'] = dirname(__DIR__, 4);
}
define('NO_KEEP_STATISTIC', true);
define('NOT_CHECK_PERMISSIONS', true);
define('BX_NO_ACCELERATOR_RESET', true);
define('BX_CRONTAB', true);
require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/prolog_before.php';

use Bitrix\Main\Application;
use Bitrix\Main\Config\Option;
use Bitrix\Main\Loader;
use Dsefremov\Tasksync\Bitrix\ServiceFactory;
use Dsefremov\Tasksync\Sync\Worker;

$opts = getopt('', ['loop::', 'hello']);
$loop = isset($opts['loop']) ? max(0, (int) $opts['loop']) : 0;

Loader::includeModule('dsefremov.tasksync') || exit(1);
$connection = Application::getConnection();
if (!$connection->lock('tasksync_worker', 0)) {
    echo "worker: уже запущен\n";
    exit(2);
}
try {
    $s = ServiceFactory::get();
    $worker = new Worker(
        $s->node,
        $s->peerClient(),
        new Dsefremov\Tasksync\Queue\Backoff(maxAttempts: max(1, (int) Option::get('dsefremov.tasksync', 'retry_max_attempts', '15'))),
        max(1, (int) Option::get('dsefremov.tasksync', 'outbox_batch_size', '50')),
    );
    $until = time() + $loop;
    $worker->helloIfDue(isset($opts['hello']));
    do {
        $stats = $worker->runOnce();
        $worker->helloIfDue();
        $busy = $stats['sent'] + $stats['retry'] + $stats['failed'] + $stats['dead'] > 0;
        printf("%s worker %s sent=%d retry=%d failed=%d dead=%d%s\n", date('H:i:s'), $s->node->nodeId, $stats['sent'], $stats['retry'], $stats['failed'], $stats['dead'], $stats['paused'] ? ' paused' : '');
        if (!$busy && time() < $until) {
            sleep(2);
        }
    } while (time() < $until);
    foreach ($worker->log as $line) {
        echo '  ', $line, "\n";
    }
    foreach ($s->node->signals as $line) {
        echo '  signal: ', $line, "\n";
    }
    // хранение: nonce 10 мин, inbox 30 дней (ARCH.md 3.5, 3.9)
    (new Dsefremov\Tasksync\Transport\SqlNonceStore($s->db))->purge(time() - 600);
    $s->node->inbox->purge(time() - 30 * 86400);
} finally {
    $connection->unlock('tasksync_worker');
}
