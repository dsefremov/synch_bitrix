<?php

declare(strict_types=1);

// #5/#7: меняются ли CHANGED_DATE / ACTIVITY_DATE задачи при сообщении в чате задачи
require __DIR__ . '/bootstrap.php';

probe_listen(['tasks' => ['OnTaskUpdate', '\\Bitrix\\Tasks\\Internals\\Task::OnAfterUpdate']]);
$t = make_task('p05b дата при сообщении'); flush_jobs(); probe_take();
$chat = (int) db_row("SELECT ID FROM b_im_chat WHERE ENTITY_TYPE='TASKS_TASK' AND ENTITY_ID='$t'")['ID'];
$b = task_row($t); sleep(1);
CIMMessenger::Add(['DIALOG_ID' => 'chat' . $chat, 'MESSAGE_TYPE' => 'X', 'FROM_USER_ID' => 1, 'MESSAGE' => 'p05b']); flush_jobs();
$a = task_row($t);
out('сообщение в чат задачи: поля задачи', ['events' => array_map(fn ($e) => $e['event'] . ' [' . implode(',', array_keys($e['args'][0]['params']['fields'] ?? [])) . ']', probe_take()),
 'CHANGED_DATE' => $b['CHANGED_DATE'] . ' → ' . $a['CHANGED_DATE'], 'ACTIVITY_DATE' => $b['ACTIVITY_DATE'] . ' → ' . $a['ACTIVITY_DATE']]);
