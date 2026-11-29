<?php

declare(strict_types=1);

// #12 Создание зеркального пользователя без писем: CUser::Add в разных вариантах.
// Смотрим почтовые события (b_event, OnBeforeEventAdd), уведомления im, записи живой ленты, обязательные поля.
require __DIR__ . '/bootstrap.php';

use Bitrix\Main\Config\Option;

out('stand', stand() . ' main=' . \Bitrix\Main\ModuleManager::getVersion('main') . ' intranet=' . \Bitrix\Main\ModuleManager::getVersion('intranet'));
probe_listen(['main' => ['OnBeforeUserAdd', 'OnAfterUserAdd', 'OnBeforeEventAdd', 'OnBeforeMailSend', 'OnAfterUserRegister'], 'im' => ['OnAfterMessagesAdd']]);
out('1. настройки main, влияющие на создание', [
    'new_user_email_required' => Option::get('main', 'new_user_email_required', 'Y'),
    'new_user_registration_email_confirmation' => Option::get('main', 'new_user_registration_email_confirmation', 'N'),
    'new_user_email_uniq_check' => Option::get('main', 'new_user_email_uniq_check', 'N'),
    'event_log_register' => Option::get('main', 'event_log_register', 'N'),
    'users_total' => (int) db_row('SELECT COUNT(*) C FROM b_user')['C'],
]);

function counters(): array
{
    return [
        'b_event' => (int) db_row('SELECT COUNT(*) C FROM b_event')['C'],
        'b_sonet_log' => (int) db_row('SELECT COUNT(*) C FROM b_sonet_log')['C'],
        'b_im_message' => (int) db_row('SELECT COUNT(*) C FROM b_im_message')['C'],
    ];
}

$suffix = date('His');
$cases = [
    '2. активный сотрудник (UF_DEPARTMENT), случайный пароль' => ['ACTIVE' => 'Y', 'UF_DEPARTMENT' => [1], 'EMAIL' => "sync.a.$suffix@example.test"],
    '3. неактивный сотрудник' => ['ACTIVE' => 'N', 'UF_DEPARTMENT' => [1], 'EMAIL' => "sync.b.$suffix@example.test"],
    '4. без EMAIL' => ['ACTIVE' => 'Y', 'UF_DEPARTMENT' => [1]],
    '5. без отдела (не сотрудник интранета)' => ['ACTIVE' => 'Y', 'EMAIL' => "sync.c.$suffix@example.test"],
    '6. EXTERNAL_AUTH_ID=tasksync (служебный тип)' => ['ACTIVE' => 'Y', 'UF_DEPARTMENT' => [1], 'EMAIL' => "sync.d.$suffix@example.test", 'EXTERNAL_AUTH_ID' => 'tasksync'],
];
$n = 0;
foreach ($cases as $title => $f) {
    $n++;
    $before = counters();
    $pass = bin2hex(random_bytes(16)) . 'Aa1!';
    $user = new \CUser();
    $id = (int) $user->Add($f + [
        'LOGIN' => "sync_{$suffix}_$n", 'NAME' => 'Зеркало', 'LAST_NAME' => "Тест $n", 'PASSWORD' => $pass, 'CONFIRM_PASSWORD' => $pass,
        'XML_ID' => 'tasksync:b24b.test:' . (100 + $n), 'LID' => 's1',
    ]);
    flush_jobs();
    $ev = probe_take();
    $after = counters();
    $mailEvents = array_values(array_map(static fn ($e) => $e['args'][0] ?? null, array_filter($ev, static fn ($e) => $e['event'] === 'OnBeforeEventAdd')));
    out($title, [
        'id' => $id,
        'error' => $id ? null : trim(strip_tags((string) $user->LAST_ERROR)),
        'events' => probe_names($ev),
        'mail_event_types' => $mailEvents,
        'delta' => array_map(static fn ($k) => $after[$k] - $before[$k], array_combine(array_keys($after), array_keys($after))),
        'row' => $id ? db_row("SELECT ID, ACTIVE, EMAIL, EXTERNAL_AUTH_ID, XML_ID FROM b_user WHERE ID = $id") : null,
        'in_employee_list' => $id ? (bool) \Bitrix\Main\UserTable::getList(['select' => ['ID'], 'filter' => ['=ID' => $id, '=ACTIVE' => 'Y', '!UF_DEPARTMENT' => false, '=IS_REAL_USER' => 'Y']])->fetch() : null,
    ]);
}
out('7. последние почтовые события в b_event', array_map(static fn ($r) => $r['EVENT_NAME'] . ' ' . (string) $r['DATE_INSERT'], db_all('SELECT EVENT_NAME, DATE_INSERT FROM b_event ORDER BY ID DESC LIMIT 5')));

// приём без записи в ленту: создать неактивным, затем включить
$inactive = (int) db_row("SELECT ID FROM b_user WHERE LOGIN = 'sync_{$suffix}_2'")['ID'];
$before = counters();
(new \CUser())->Update($inactive, ['ACTIVE' => 'Y']);
flush_jobs();
$ev = probe_take();
$after = counters();
out('8. включить ранее неактивного (CUser::Update ACTIVE=Y)', [
    'id' => $inactive,
    'events' => probe_names($ev),
    'delta' => array_map(static fn ($k) => $after[$k] - $before[$k], array_combine(array_keys($after), array_keys($after))),
]);
