<?php

// Ночная сверка (ADR-001, ADR-002): задачи с GREATEST(CHANGED_DATE, ACTIVITY_DATE) после прошлого прогона —
// снимок задачи в outbox (неизменённые отсекает проверка эха) и сверка чек-листов (удаления без событий).
//   30 3 * * * php -f /home/bitrix/www/local/modules/dsefremov.tasksync/cli/reconcile.php
// --full — все задачи из реестра; --task=ID — одна задача. Курсор — b_tasksync_cursor reconcile:tasks_since.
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

$opts = getopt('', ['full', 'task:']);
Loader::includeModule('dsefremov.tasksync') || exit(1);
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
