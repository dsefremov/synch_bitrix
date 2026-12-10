<?php

// Воркер синхронизации (#15, ARCH.md 3.4, ADR-014) — основной путь в проде: cron раз в минуту,
//   * * * * * php -f /home/bitrix/www/local/modules/dsefremov.tasksync/cli/worker.php -- --loop=50
// (на стендах: stands/cron.sh). Каждый прогон — пульс; агент модуля — запасной путь.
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
    // файлы модуля обновили, схема БД отстала — миграции до синхронизации, без переустановки (ADR-023)
    foreach (Dsefremov\Tasksync\Bitrix\Install\PortalMigration::runIfBehind() as $line) {
        echo 'migrate: ', $line, "\n";
    }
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
        try {
            $s->checklistWatch?->tick(); // удаления пунктов без события (ADR-031) — до отправки, в этот же проход
        } catch (\Throwable $e) {
            echo 'checklist watch: ', $e->getMessage(), "\n";
        }
        try {
            $s->reminderWatch?->tick(); // правка и удаление напоминаний без событий (ADR-034)
        } catch (\Throwable $e) {
            echo 'reminder watch: ', $e->getMessage(), "\n";
        }
        $stats = $worker->runOnce();
        Dsefremov\Tasksync\Sync\Heartbeat::beatCron($s->node);
        $worker->helloIfDue();
        $busy = $stats['sent'] + $stats['retry'] + $stats['failed'] + $stats['dead'] + $stats['gaps'] + $stats['files'] > 0;
        printf("%s worker %s sent=%d retry=%d failed=%d dead=%d gaps=%d waiting=%d files=%d%s%s\n", date('H:i:s'), $s->node->nodeId, $stats['sent'], $stats['retry'], $stats['failed'], $stats['dead'], $stats['gaps'], $stats['waiting'], $stats['files'], $stats['paused'] ? ' paused' : '', $stats['blocked'] ? ' blocked(primary_node/hello)' : '');
        if ($stats['blocked'] && time() < $until) {
            sleep(5);
        }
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
    // алерты (#32, ARCH 3.13.8): уведомления админки и мессенджера — при появлении, снятие — когда прошли
    foreach (Dsefremov\Tasksync\Bitrix\Admin\AlertNotifier::sync($s->node, $s->alerts()) as $line) {
        echo '  alert: ', $line, "\n";
    }
    // хранение: nonce 10 мин, inbox 30 дней (ARCH.md 3.5, 3.9), сигналы 90 дней
    (new Dsefremov\Tasksync\Transport\SqlNonceStore($s->db))->purge(time() - 600);
    $s->node->inbox->purge(time() - 30 * 86400);
    $s->node->signalLog->purge(time() - 90 * 86400);
} finally {
    $connection->unlock('tasksync_worker');
}
