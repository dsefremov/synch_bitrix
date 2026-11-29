<?php

declare(strict_types=1);

// #6 Старая форма задачи: есть ли путь к комментариям через форум. Переключаем опцию tasks_old_form,
// добавляем комментарий через REST-путь task.commentitem.add и через прямой CTaskCommentItem::add (форум),
// смотрим, куда попал комментарий и какие события ушли.
require __DIR__ . '/bootstrap.php';

use Bitrix\Main\Config\Option;
use Bitrix\Tasks\V2\FormV2Feature;

out('stand', stand() . ' tasks=' . \Bitrix\Main\ModuleManager::getVersion('tasks') . ' forum=' . \Bitrix\Main\ModuleManager::getVersion('forum'));
probe_listen([
    'im' => ['OnAfterMessagesAdd'],
    'forum' => ['onAfterMessageAdd', 'OnAfterCommentAdd'],
    'tasks' => ['OnTaskCommentAdd', 'OnAfterCommentAdd', 'OnTaskUpdate'],
]);

$old = Option::get('tasks', 'tasks_old_form', 'N');
$flags = [];
foreach (['N', 'Y'] as $v) {
    Option::set('tasks', 'tasks_old_form', $v);
    $flags["tasks_old_form=$v"] = ['isOn()' => FormV2Feature::isOn(), "isOn('old_form')" => FormV2Feature::isOn('old_form')];
}
out('1. переключатель формы (FormV2Feature)', $flags);
// опция оставлена в Y на время сценария — проверяем, влияет ли она на запись комментариев

\CTaskRestService::onRestServiceBuildDescription(); // метаданные REST-методов, как при вызове через /rest/
$taskId = make_task('p06 старая форма ' . date('H:i:s'));
flush_jobs();
probe_take();
$chatId = (int) (db_row("SELECT ID FROM b_im_chat WHERE ENTITY_TYPE='TASKS_TASK' AND ENTITY_ID='$taskId'")['ID'] ?? 0);
$forumBefore = (int) db_row('SELECT COUNT(*) C FROM b_forum_message')['C'];

[$restId] = \CTaskCommentItem::runRestMethod(1, 'add', [$taskId, ['POST_MESSAGE' => 'p06 комментарий через task.commentitem.add']], null);
flush_jobs();
out('2. task.commentitem.add при tasks_old_form=Y', [
    'returned' => $restId,
    'im_message' => db_row("SELECT ID, CHAT_ID, AUTHOR_ID, MESSAGE FROM b_im_message WHERE ID = " . (int) $restId),
    'task_chat_id' => $chatId,
    'forum_messages_added' => (int) db_row('SELECT COUNT(*) C FROM b_forum_message')['C'] - $forumBefore,
    'events' => probe_names(probe_take()),
]);

try {
    $direct = \CTaskCommentItem::add(\CTaskItem::getInstance($taskId, 1), ['POST_MESSAGE' => 'p06 прямой CTaskCommentItem::add (форум)']);
} catch (\Throwable $e) {
    $direct = get_class($e) . ': ' . $e->getMessage();
}
flush_jobs();
out('3. прямой CTaskCommentItem::add (старый форумный путь)', [
    'returned' => $direct,
    'forum_messages_added' => (int) db_row('SELECT COUNT(*) C FROM b_forum_message')['C'] - $forumBefore,
    'task_FORUM_TOPIC_ID' => db_row("SELECT FORUM_TOPIC_ID FROM b_tasks WHERE ID = $taskId"),
    'events' => probe_names(probe_take()),
]);

[$list] = \CTaskCommentItem::runRestMethod(1, 'getlist', [$taskId], null);
out('4. task.commentitem.getlist (читает форум)', ['count' => count($list), 'chat_messages' => (int) db_row("SELECT COUNT(*) C FROM b_im_message WHERE CHAT_ID = $chatId")['C']]);

$keep = ($argv[1] ?? '') === 'keep';
if (!$keep) {
    Option::set('tasks', 'tasks_old_form', $old);
}
out('5. опция tasks_old_form после сценария', Option::get('tasks', 'tasks_old_form', 'N') . ' taskId=' . $taskId);
