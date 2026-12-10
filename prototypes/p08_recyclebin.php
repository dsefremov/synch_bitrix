<?php

declare(strict_types=1);

// #8 Корзина: удаление задачи в корзину, восстановление, окончательное удаление.
// Какие события получает сторонний модуль, сохраняются ли ID, UF_SYNC_UID, чек-лист и чат.
require __DIR__ . '/bootstrap.php';

use Bitrix\Recyclebin\Recyclebin;

out('stand', stand() . ' tasks=' . \Bitrix\Main\ModuleManager::getVersion('tasks') . ' recyclebin=' . \Bitrix\Main\ModuleManager::getVersion('recyclebin'));
ensure_task_uf();
probe_listen([
    'tasks' => ['OnBeforeTaskDelete', 'OnTaskDelete', 'OnTaskZombieDelete', 'OnBeforeTaskUpdate', 'OnTaskUpdate', 'OnTaskAdd',
        '\\Bitrix\\Tasks\\Internals\\Task::OnAfterAdd', '\\Bitrix\\Tasks\\Internals\\Task::OnAfterUpdate', '\\Bitrix\\Tasks\\Internals\\Task::OnAfterDelete',
        '\\Bitrix\\Tasks\\Internals\\Task\\CheckList::OnAfterAdd', '\\Bitrix\\Tasks\\Internals\\Task\\CheckList::OnAfterDelete'],
    'recyclebin' => ['OnBeforeRecyclebinAdd', 'onAfterRecyclebinAdd', 'OnAfterRestore', 'onBeforeRestore', 'OnRecyclebinRestore', 'onAdditionalDataRequest'],
    'main' => ['OnUserTypeUpdate'],
]);

function ev_list(array $events): array
{
    return array_map(static function ($e) {
        $a = $e['args'][0] ?? null;
        $id = is_scalar($a) ? $a : ($a['params']['id']['ID'] ?? $a['params']['id'] ?? $a['params']['primary']['ID'] ?? null);
        $f = $a['params']['fields'] ?? null;

        return $e['module'] . ':' . $e['event'] . (is_scalar($id) ? " id=$id" : '') . (is_array($f) ? ' [' . implode(',', array_keys($f)) . ']' : '');
    }, $events);
}

function state(int $taskId, int $chatId): array
{
    return [
        'b_tasks' => task_row($taskId),
        'UF_SYNC_UID' => task_uf($taskId),
        'checklist' => db_all("SELECT ID, TITLE FROM b_tasks_checklist_items WHERE TASK_ID = $taskId"),
        'chat' => db_row("SELECT ID, ENTITY_ID FROM b_im_chat WHERE ID = $chatId"),
        'chat_user_messages' => (int) (db_row("SELECT COUNT(*) C FROM b_im_message WHERE CHAT_ID = $chatId AND AUTHOR_ID > 0")['C'] ?? 0),
        'recyclebin' => db_row("SELECT ID, ENTITY_ID, ENTITY_TYPE, MODULE_ID FROM b_recyclebin WHERE MODULE_ID = 'tasks' AND ENTITY_ID = '$taskId'"),
    ];
}

$guid = \Dsefremov\Tasksync\Guid\Uuid::v4();
$taskId = make_task('p08 корзина ' . date('H:i:s'), ['UF_SYNC_UID' => $guid]);
$chatId = (int) db_row("SELECT ID FROM b_im_chat WHERE ENTITY_TYPE='TASKS_TASK' AND ENTITY_ID='$taskId'")['ID'];
\Bitrix\Tasks\CheckList\Task\TaskCheckListFacade::add($taskId, 1, ['TITLE' => 'Чек-лист p08', 'PARENT_ID' => 0]);
\CIMMessenger::Add(['DIALOG_ID' => 'chat' . $chatId, 'FROM_USER_ID' => 1, 'MESSAGE' => 'сообщение p08', 'MESSAGE_TYPE' => 'X']);
flush_jobs();
probe_take();
out('1. исходное состояние', ['guid' => $guid] + state($taskId, $chatId));

\CTaskItem::getInstance($taskId, 1)->delete();
flush_jobs();
out('2. удаление (CTaskItem::delete, как tasks.task.delete и интерфейс)', ['events' => ev_list(probe_take())] + state($taskId, $chatId));

$rbId = (int) state($taskId, $chatId)['recyclebin']['ID'];
$res = Recyclebin::restore($rbId);
flush_jobs();
$ev = probe_take();
out('3. восстановление из корзины (Recyclebin::restore, как кнопка «Восстановить»)', [
    'result' => is_object($res) ? ['ok' => $res->isSuccess(), 'errors' => $res->getErrorMessages()] : $res,
    'events' => ev_list($ev),
    'Task::OnAfterUpdate fields' => array_values(array_map(static fn ($e) => array_keys($e['args'][0]['params']['fields'] ?? []), array_filter($ev, static fn ($e) => str_ends_with($e['event'], 'Task::OnAfterUpdate')))),
] + state($taskId, $chatId));

\Bitrix\Tasks\Access\Model\TaskModel::invalidateCache($taskId); // кэш прав в процессе устарел после восстановления
(new \CTaskItem($taskId, 1))->delete();
flush_jobs();
probe_take();
$rbId = (int) state($taskId, $chatId)['recyclebin']['ID'];
$res = Recyclebin::remove($rbId);
flush_jobs();
out('4. снова в корзину и окончательное удаление (Recyclebin::remove)', [
    'result' => is_object($res) ? ['ok' => $res->isSuccess(), 'errors' => $res->getErrorMessages()] : $res,
    'events' => ev_list(probe_take()),
] + state($taskId, $chatId));
