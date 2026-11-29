<?php

declare(strict_types=1);

// #10 Скрытое поле UF_SYNC_UID у задачи: создание поля, запись GUID разными способами —
// какие события уходят и меняются ли CHANGED_DATE/CHANGED_BY (не должно выглядеть как правка пользователя).
require __DIR__ . '/bootstrap.php';

use Dsefremov\Tasksync\Guid\Uuid;

out('stand', stand() . ' tasks=' . \Bitrix\Main\ModuleManager::getVersion('tasks'));
$ufId = ensure_task_uf();
out('1. поле', db_row("SELECT ID, ENTITY_ID, FIELD_NAME, USER_TYPE_ID, XML_ID, SHOW_IN_LIST, EDIT_IN_LIST, SHOW_FILTER, IS_SEARCHABLE, MANDATORY FROM b_user_field WHERE ID = $ufId"));
probe_listen([
    'tasks' => ['OnBeforeTaskUpdate', 'OnTaskUpdate', 'onTaskUpdateInternal', '\\Bitrix\\Tasks\\Internals\\Task::OnAfterUpdate'],
    'main' => ['OnAfterUserTypeUpdate', 'OnUserTypeUpdate'],
    'im' => ['OnAfterMessagesAdd'],
]);

$u2 = ensure_user('p10_editor', 'Редактор');
$taskId = make_task('p10 GUID ' . date('H:i:s'), ['CHANGED_BY' => $u2]);
flush_jobs();
probe_take();

function try_write(string $title, int $taskId, callable $fn): void
{
    $before = task_row($taskId);
    sleep(1);
    $guid = Uuid::v4();
    try {
        $r = $fn($guid);
    } catch (\Throwable $e) {
        $r = get_class($e) . ': ' . $e->getMessage();
    }
    flush_jobs();
    $after = task_row($taskId);
    out($title, [
        'result' => is_object($r) ? (method_exists($r, 'isSuccess') ? ['ok' => $r->isSuccess()] : get_class($r)) : $r,
        'written' => task_uf($taskId) === $guid,
        'events' => probe_names(probe_take()),
        'CHANGED_DATE' => $before['CHANGED_DATE'] . ' → ' . $after['CHANGED_DATE'],
        'CHANGED_BY' => $before['CHANGED_BY'] . ' → ' . $after['CHANGED_BY'],
        'ACTIVITY_DATE' => $before['ACTIVITY_DATE'] . ' → ' . $after['ACTIVITY_DATE'],
        'history_rows' => (int) db_row("SELECT COUNT(*) C FROM b_tasks_log WHERE TASK_ID = $taskId")['C'],
    ]);
}

try_write('2. $USER_FIELD_MANAGER->Update (только UF-таблица)', $taskId, function (string $g) use ($taskId) {
    global $USER_FIELD_MANAGER;

    return $USER_FIELD_MANAGER->Update('TASKS_TASK', $taskId, ['UF_SYNC_UID' => $g]);
});
try_write('3. ORM TaskTable::update([UF_SYNC_UID])', $taskId, function (string $g) use ($taskId) {
    return \Bitrix\Tasks\Internals\TaskTable::update($taskId, ['UF_SYNC_UID' => $g]);
});
try_write('4. CTaskItem::update([UF_SYNC_UID]) — как tasks.task.update', $taskId, function (string $g) use ($taskId) {
    return (new \CTaskItem($taskId, 1))->update(['UF_SYNC_UID' => $g]);
});
try_write('5. CTaskItem::update с SKIP_TIME_ZONE/ без уведомлений (params)', $taskId, function (string $g) use ($taskId) {
    return (new \CTaskItem($taskId, 1))->update(['UF_SYNC_UID' => $g], ['SKIP_NOTIFICATION' => true, 'SEND_UPDATE_PULL_EVENT' => false]);
});
out('6. чтение через ORM и CTasks::GetList', [
    'orm' => \Bitrix\Tasks\Internals\TaskTable::getList(['select' => ['ID', 'UF_SYNC_UID'], 'filter' => ['=ID' => $taskId]])->fetch(),
    'by_guid' => \Bitrix\Tasks\Internals\TaskTable::getList(['select' => ['ID'], 'filter' => ['=UF_SYNC_UID' => task_uf($taskId)]])->fetch(),
]);
out('taskId', $taskId);
