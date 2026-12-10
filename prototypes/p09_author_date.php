<?php

declare(strict_types=1);

// #9 Можно ли записать сообщение в чат задачи от имени другого пользователя и с исходной датой
// (зеркалирование комментария с другого портала). CIMMessenger::Add: FROM_USER_ID/AUTHOR_ID, MESSAGE_DATE.
require __DIR__ . '/bootstrap.php';

out('stand', stand() . ' im=' . \Bitrix\Main\ModuleManager::getVersion('im'));
probe_listen(['im' => ['OnAfterMessagesAdd', 'OnBeforeMessagesAdd']]);

$member = ensure_user('p09_member', 'Участник');
$outsider = ensure_user('p09_outsider', 'Посторонний');
$outsider2 = ensure_user('p09_outsider2', 'Посторонний-2');
$taskId = make_task('p09 автор и дата ' . date('H:i:s'), ['AUDITORS' => [$member]]);
$chatId = (int) db_row("SELECT ID FROM b_im_chat WHERE ENTITY_TYPE='TASKS_TASK' AND ENTITY_ID='$taskId'")['ID'];
flush_jobs();
probe_take();

function msg(int $id): ?array
{
    $r = db_row("SELECT ID, CHAT_ID, AUTHOR_ID, DATE_CREATE, MESSAGE FROM b_im_message WHERE ID = $id");

    return $r === null ? null : array_map(static fn ($v) => is_object($v) ? (string) $v : $v, $r);
}

function members(int $chatId): array
{
    return array_map('intval', array_column(db_all("SELECT USER_ID FROM b_im_relation WHERE CHAT_ID = $chatId ORDER BY USER_ID"), 'USER_ID'));
}

$past = (new \Bitrix\Main\Type\DateTime())->add('-3 days')->setTime(10, 15, 0);
out('0. чат задачи', ['taskId' => $taskId, 'chatId' => $chatId, 'members' => members($chatId), 'member' => $member, 'outsider' => $outsider, 'MESSAGE_DATE' => (string) $past]);

$cases = [
    '1. участник чата + MESSAGE_DATE (3 дня назад)' => ['FROM_USER_ID' => $member, 'MESSAGE_DATE' => (string) $past],
    '2. не участник, SKIP_USER_CHECK=Y + MESSAGE_DATE' => ['FROM_USER_ID' => $outsider, 'MESSAGE_DATE' => (string) $past, 'SKIP_USER_CHECK' => 'Y'],
    '3. другой не участник без SKIP_USER_CHECK' => ['FROM_USER_ID' => $outsider2],
    '4. AUTHOR_ID отличается от FROM_USER_ID' => ['FROM_USER_ID' => 1, 'AUTHOR_ID' => $member],
    '5. MESSAGE_DATE в неверном формате' => ['FROM_USER_ID' => $member, 'MESSAGE_DATE' => $past->format('Y-m-d\TH:i:sP')],
];
foreach ($cases as $title => $f) {
    global $APPLICATION;
    $APPLICATION->ResetException();
    try {
        $id = (int) \CIMMessenger::Add($f + ['DIALOG_ID' => 'chat' . $chatId, 'MESSAGE_TYPE' => 'X', 'MESSAGE' => "p09: $title"]);
        $ex = $APPLICATION->GetException();
    } catch (\Throwable $e) {
        $id = 0;
        $ex = new \CApplicationException(get_class($e) . ': ' . $e->getMessage());
    }
    flush_jobs();
    $ev = probe_take();
    out($title, [
        'id' => $id,
        'error' => $ex ? $ex->GetString() : null,
        'db' => $id ? msg($id) : null,
        'event_fields' => array_map(static fn ($e) => array_intersect_key($e['args'][1] ?? [], array_flip(['AUTHOR_ID', 'FROM_USER_ID', 'DATE_CREATE', 'MESSAGE_DATE', 'SYSTEM'])), array_filter($ev, static fn ($e) => $e['event'] === 'OnAfterMessagesAdd')),
        'members_after' => members($chatId),
        'task_members_after' => db_all("SELECT USER_ID, TYPE FROM b_tasks_member WHERE TASK_ID = $taskId ORDER BY USER_ID, TYPE"),
    ]);
}

// запасной вариант: сообщение от технического пользователя с префиксом «Автор, дата»
$id = (int) \CIMMessenger::Add(['DIALOG_ID' => 'chat' . $chatId, 'MESSAGE_TYPE' => 'X', 'FROM_USER_ID' => 1,
    'MESSAGE' => '[B]Иванов Иван (b24b.test), ' . $past->format('d.m.Y H:i') . ':[/B] текст исходного комментария']);
flush_jobs();
probe_take();
out('6. запасной вариант: префикс в тексте', msg($id));
// GUID сообщения в параметре (b_im_message_param): принимается ли произвольный ключ и переживает ли правку
$guid = \Dsefremov\Tasksync\Guid\Uuid::v4();
$id = (int) \CIMMessenger::Add(['DIALOG_ID' => 'chat' . $chatId, 'MESSAGE_TYPE' => 'X', 'FROM_USER_ID' => $member,
    'MESSAGE' => 'p09: сообщение с GUID в PARAMS', 'PARAMS' => ['TASKSYNC_GUID' => $guid]]);
$p1 = db_all("SELECT PARAM_NAME, PARAM_VALUE FROM b_im_message_param WHERE MESSAGE_ID = $id");
(new \Bitrix\Im\V2\Message\Update\UpdateService(new \Bitrix\Im\V2\Message($id)))->update(['MESSAGE' => 'p09: сообщение с GUID в PARAMS (изменено)']);
$p2 = db_all("SELECT PARAM_NAME, PARAM_VALUE FROM b_im_message_param WHERE MESSAGE_ID = $id");
flush_jobs();
probe_take();
out('6b. PARAMS[TASKSYNC_GUID] у сообщения', ['id' => $id, 'guid' => $guid, 'params_after_add' => $p1, 'params_after_edit' => $p2]);
out('7. порядок в чате (сортировка по ID, не по дате)', array_map(static fn ($r) => $r['ID'] . ' ' . (string) $r['DATE_CREATE'] . ' a=' . $r['AUTHOR_ID'], db_all("SELECT ID, DATE_CREATE, AUTHOR_ID FROM b_im_message WHERE CHAT_ID = $chatId ORDER BY ID")));
out('taskId', $taskId);
