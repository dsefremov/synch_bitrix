<?php

// Меню модуля в админке (#31, #32): раздел «Сервисы → Синхронизация задач»; виден при праве модуля не ниже R
declare(strict_types=1);

use Bitrix\Main\Localization\Loc;

/** @var CMain $APPLICATION */
if (!isset($APPLICATION) || $APPLICATION->GetGroupRight('dsefremov.tasksync') < 'R') {
    return false;
}
Loc::loadMessages(__DIR__ . '/messages.php');
$page = static fn(string $name): string => 'dsefremov_tasksync_' . $name . '.php?lang=' . LANGUAGE_ID;
$items = [];
foreach (['status', 'journal', 'conflicts', 'deadletter', 'candidates', 'signals'] as $name) {
    $items[] = [
        'text' => Loc::getMessage('DSEFREMOV_TASKSYNC_ADM_MENU_' . strtoupper($name)),
        'url' => $page($name),
        'more_url' => [],
        'title' => Loc::getMessage('DSEFREMOV_TASKSYNC_ADM_MENU_' . strtoupper($name)),
    ];
}

return [
    'parent_menu' => 'global_menu_services',
    'section' => 'dsefremov_tasksync',
    'sort' => 900,
    'text' => Loc::getMessage('DSEFREMOV_TASKSYNC_ADM_MENU'),
    'title' => Loc::getMessage('DSEFREMOV_TASKSYNC_ADM_MENU'),
    'icon' => 'sys_menu_icon',
    'page_icon' => 'sys_page_icon',
    'items_id' => 'menu_dsefremov_tasksync',
    'items' => $items,
];
