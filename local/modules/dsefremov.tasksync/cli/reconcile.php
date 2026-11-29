<?php

// Ночная сверка (ADR-001, ADR-002): задачи с GREATEST(CHANGED_DATE, ACTIVITY_DATE) после прошлого прогона —
// снимок задачи в outbox (неизменённые отсекает проверка эха) и сверка чек-листов (удаления без событий).
//   30 3 * * * php -f /home/bitrix/www/local/modules/dsefremov.tasksync/cli/reconcile.php
// --full — все задачи из реестра; --task=ID — одна задача. Курсор — b_tasksync_cursor reconcile:tasks_since.
//
// Сверка по хэшам (#30, ARCH 3.13.7): --hashes [--dry-run] — сравнить корзины хэшей с пиром, расхождения — в «грязные»
// (догонка обычным путём); --hashes --if-due — ночная по расписанию (опция reconcile_at «ЧЧ:ММ», пусто — выключена):
// из cron раз в минуту (stands/cron.sh), запускается раз в сутки после указанного времени. Отдельный процесс и
// блокировка tasksync_reconcile — живую отправку воркера не блокирует. Итог — JSON, журнал — b_tasksync_run.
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
use Bitrix\Main\Loader;
use Dsefremov\Tasksync\Bitrix\ServiceFactory;
use Dsefremov\Tasksync\Entity\Task\TaskHandler;

$opts = getopt('', ['full', 'task:', 'hashes', 'dry-run', 'if-due']);
Loader::includeModule('dsefremov.tasksync') || exit(1);
if (isset($opts['hashes'])) {
    try {
        \Dsefremov\Tasksync\Bitrix\Install\PortalMigration::runIfBehind();
        $s = ServiceFactory::get();
        if (isset($opts['if-due'])) {
            $last = (new \Dsefremov\Tasksync\Sync\RunLog($s->db))->lastStarted(\Dsefremov\Tasksync\Sync\RunLog::KIND_RECONCILE);
            if (!\Dsefremov\Tasksync\Sync\Reconcile::due(ServiceFactory::reconcileAt(), time(), $last)) {
                exit(0);
            }
        }
        $report = $s->reconcile(isset($opts['dry-run']), isset($opts['if-due']) ? 'cron' : 'cli');
        echo date('H:i:s'), ' reconcile-hashes ', $s->node->nodeId, ' ', json_encode($report, JSON_UNESCAPED_UNICODE), "\n";
    } catch (Throwable $e) {
        fwrite(STDERR, date('H:i:s') . ' reconcile-hashes: ' . $e->getMessage() . "\n");
        exit(1);
    }
    exit(0);
}
$connection = Application::getConnection();
if (!$connection->lock('tasksync_reconcile', 0)) {
    echo "reconcile: уже запущен\n";
    exit(2);
}
try {
    $s = ServiceFactory::get();
    if (!$s->node->handlers->has(TaskHandler::TYPE)) {
        echo "reconcile: синхронизация задач выключена\n";
        exit(0);
    }
    $started = time();
    $since = $s->node->cursors->get('reconcile:tasks_since');
    if (isset($opts['task'])) {
        $ids = [(int) $opts['task']];
    } else {
        $where = isset($opts['full']) ? '' : ' WHERE GREATEST(COALESCE(CHANGED_DATE, CREATED_DATE), COALESCE(ACTIVITY_DATE, CREATED_DATE)) >= FROM_UNIXTIME(' . ($since - 3600) . ')';
        $ids = [];
        $rows = $connection->query('SELECT ID FROM b_tasks' . $where . ' ORDER BY ID');
        while ($row = $rows->fetch()) {
            $ids[] = (int) $row['ID'];
        }
    }
    $stats = ['tasks' => 0, 'task_recorded' => 0, 'items_recorded' => 0, 'items_deleted' => 0];
    foreach ($ids as $id) {
        $record = $s->node->registry->findByLocal(TaskHandler::TYPE, $id);
        if ($record === null || $record->isDeleted()) {
            continue; // в синхронизацию задача попадает своим событием; сверка — только известные
        }
        ++$stats['tasks'];
        if ($s->recorder->onLocalChange(TaskHandler::TYPE, $id) === 'recorded') {
            ++$stats['task_recorded'];
        }
        $r = $s->checklists?->reconcile($id) ?? ['recorded' => 0, 'deleted' => 0];
        $stats['items_recorded'] += $r['recorded'];
        $stats['items_deleted'] += $r['deleted'];
    }
    if (!isset($opts['task'])) {
        $s->node->cursors->set('reconcile:tasks_since', $started);
    }
    printf("%s reconcile %s tasks=%d task_recorded=%d items_recorded=%d items_deleted=%d\n", date('H:i:s'), $s->node->nodeId, $stats['tasks'], $stats['task_recorded'], $stats['items_recorded'], $stats['items_deleted']);
} finally {
    $connection->unlock('tasksync_reconcile');
}
