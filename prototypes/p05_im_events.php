<?php

declare(strict_types=1);

// #5 События im для чата задачи (TASKS_TASK): add/update/delete сообщения, системные сообщения, фильтр по типу чата.
// Действия выполняются теми же сервисами, что и контроллер im.v2.Chat.Message.send/update/delete (интерфейс чата).
require __DIR__ . '/bootstrap.php';

use Bitrix\Im\V2\Message;
use Bitrix\Im\V2\Message\Delete\DeleteService;
use Bitrix\Im\V2\Message\Send\FieldsValidationService;
use Bitrix\Im\V2\Message\Update\UpdateService;
use Bitrix\Im\V2\MessageCollection;

out('stand', stand() . ' tasks=' . \Bitrix\Main\ModuleManager::getVersion('tasks') . ' im=' . \Bitrix\Main\ModuleManager::getVersion('im'));
probe_listen(['im' => ['OnAfterMessagesAdd', 'OnAfterMessagesUpdate', 'OnAfterMessagesDelete'], 'tasks' => ['OnTaskUpdate', 'OnAfterCommentAdd', 'OnTaskCommentAdd']]);

$taskId = make_task('p05 чат задачи ' . date('H:i:s'));
$chat = db_row("SELECT ID, TYPE, ENTITY_TYPE, ENTITY_ID FROM b_im_chat WHERE ENTITY_TYPE = 'TASKS_TASK' AND ENTITY_ID = '$taskId'");
out('1. задача создана, её чат', ['taskId' => $taskId, 'chat' => $chat, 'events' => probe_names(probe_take())]);
$chatId = (int) $chat['ID'];

/** как im.v2.Chat.Message.send */
function send(int $chatId, string $text, int $userId = 1): int
{
    global $USER;
    $USER->Authorize($userId);
    $imChat = \Bitrix\Im\V2\Chat::getInstance($chatId);
    $res = (new FieldsValidationService($imChat, ['MESSAGE' => $text], null))->prepareFields(null);
    if (!$res->isSuccess()) {
        out('send: ошибка валидации', $res->getErrorMessages());
    }
    $fields = $res->getResult();
    $fields['SKIP_USER_CHECK'] = 'Y';
    $fields['WAIT_FULL_EXECUTION'] = 'N';

    return (int) \CIMMessenger::Add($fields);
}

flush_jobs();
out('1a. отложенные события после создания задачи', probe_names(probe_take()));
$msgId = send($chatId, 'Комментарий пользователя p05');
flush_jobs();
$ev = probe_take();
out('2. сообщение пользователя в чат задачи', ['messageId' => $msgId, 'events' => $ev]);

$upd = (new UpdateService(new Message($msgId)))->update(['MESSAGE' => 'Комментарий p05 (изменён)']);
$afterUpd = db_row("SELECT MESSAGE, DATE_CREATE FROM b_im_message WHERE ID = $msgId");
flush_jobs();
out('3. правка сообщения (UpdateService, как im.v2.Chat.Message.update)', ['ok' => $upd->isSuccess(), 'db_after' => $afterUpd, 'errors' => $upd->getErrorMessages(), 'events' => probe_take()]);

$del = (new DeleteService(new MessageCollection([$msgId])))->delete();
flush_jobs();
$row = db_row("SELECT ID, MESSAGE, AUTHOR_ID FROM b_im_message WHERE ID = $msgId");
$params = db_all("SELECT PARAM_NAME, PARAM_VALUE FROM b_im_message_param WHERE MESSAGE_ID = $msgId AND PARAM_NAME IN ('IS_DELETED')");
out('4. удаление сообщения (DeleteService, как im.v2.Chat.Message.delete)', ['ok' => $del->isSuccess(), 'row_after' => $row, 'params' => $params, 'events' => probe_take()]);

// мягкое удаление: сообщение уже прочитал второй участник → текст заменяется, строка остаётся
$u2 = ensure_user('p05_reader', 'Читатель');
\CTaskItem::getInstance($taskId, 1)->update(['AUDITORS' => [$u2]]);
flush_jobs();
probe_take();
$msg2 = send($chatId, 'Сообщение, которое прочитают');
flush_jobs();
probe_take();
$read = new \Bitrix\Im\V2\Message\ReadService($u2);
// im 26.1500: readTo() убран — «прочитать до» заменяет readAllInChat (сообщение последнее в чате)
method_exists($read, 'readTo') ? $read->readTo(new Message($msg2)) : $read->readAllInChat($chatId);
$USER->Authorize(1);
$del2 = (new DeleteService(new MessageCollection([$msg2])))->delete();
flush_jobs();
out('4a. удаление прочитанного другим сообщения (мягкое)', ['ok' => $del2->isSuccess(),
    'row_after' => db_row("SELECT ID, AUTHOR_ID, MESSAGE FROM b_im_message WHERE ID = $msg2"),
    'params' => db_all("SELECT PARAM_NAME, PARAM_VALUE FROM b_im_message_param WHERE MESSAGE_ID = $msg2"),
    'events' => probe_take()]);

// системные сообщения задачи: смена крайнего срока и статуса → сообщения в чат от системы
$task = \CTaskItem::getInstance($taskId, 1);
$task->update(['DEADLINE' => \Bitrix\Main\Type\DateTime::createFromTimestamp(time() + 86400 * 3), 'PRIORITY' => 2]);
$task->startExecution();
flush_jobs();
$sys = probe_take();
out('5. изменения задачи → системные сообщения в чат', ['events' => probe_names($sys), 'im_add_events' => array_values(array_filter($sys, fn ($e) => $e['event'] === 'OnAfterMessagesAdd'))]);
out('5a. последние сообщения чата в БД', db_all("SELECT m.ID, m.AUTHOR_ID, LEFT(m.MESSAGE, 80) MESSAGE, m.NOTIFY_EVENT,
    (SELECT GROUP_CONCAT(CONCAT(p.PARAM_NAME,'=',LEFT(p.PARAM_VALUE,40))) FROM b_im_message_param p WHERE p.MESSAGE_ID = m.ID) PARAMS
    FROM b_im_message m WHERE m.CHAT_ID = $chatId ORDER BY m.ID"));

// комментарий через API задач (CTaskCommentItem / tasks.task.comment.add) → тоже в чат?
try {
    $cid = \CTaskCommentItem::add(\CTaskItem::getInstance($taskId, 1), ['POST_MESSAGE' => 'Комментарий через API задач']);
    flush_jobs();
    out('6. CTaskCommentItem::add (старый API комментариев)', ['result' => is_object($cid) ? get_class($cid) : $cid, 'events' => probe_take(),
        'last_chat_message' => db_row("SELECT ID, AUTHOR_ID, LEFT(MESSAGE,80) M FROM b_im_message WHERE CHAT_ID = $chatId ORDER BY ID DESC LIMIT 1"),
        'forum_messages_for_task' => db_row("SELECT COUNT(*) C FROM b_forum_message m JOIN b_forum_topic t ON t.ID = m.TOPIC_ID WHERE t.XML_ID = 'TASK_$taskId'")]);
} catch (\Throwable $e) {
    out('6. CTaskCommentItem::add (старый API комментариев)', ['exception' => get_class($e) . ': ' . $e->getMessage(), 'events' => probe_take()]);
}

// сообщение в обычном личном чате: тоже придёт OnAfterMessagesAdd → фильтр нужен
$dialog = \CIMMessenger::Add(['FROM_USER_ID' => 1, 'TO_USER_ID' => 1, 'MESSAGE' => 'личное сообщение p05', 'MESSAGE_TYPE' => IM_MESSAGE_PRIVATE]);
$ev = probe_take();
out('7. личное сообщение (не задача)', ['messageId' => $dialog, 'events' => $ev]);
