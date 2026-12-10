<?php

declare(strict_types=1);

// Общий старт CLI-сценариев прототипов на стенде: ядро, модули, регистратор событий, хелперы вывода.
$_SERVER['DOCUMENT_ROOT'] = '/opt/www';
define('NO_KEEP_STATISTIC', true);
define('NOT_CHECK_PERMISSIONS', true);
define('BX_NO_ACCELERATOR_RESET', true);
require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/prolog_before.php';
require_once __DIR__ . '/probe.php';

use Bitrix\Main\Loader;

foreach (['tasks', 'im', 'forum', 'socialnetwork', 'recyclebin', 'disk', 'dsefremov.tasksync'] as $m) {
    Loader::includeModule($m);
}
// действуем от администратора портала (ID 1), как пользователь в интерфейсе
global $USER;
$USER->Authorize(1);

function out(string $title, mixed $data = null): void
{
    echo "\n### ", $title, "\n";
    if ($data !== null) {
        echo is_string($data) ? $data : json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), "\n";
    }
}

function db_row(string $sql): ?array
{
    return \Bitrix\Main\Application::getConnection()->query($sql)->fetch() ?: null;
}

function db_all(string $sql): array
{
    return \Bitrix\Main\Application::getConnection()->query($sql)->fetchAll();
}

function stand(): string
{
    return (string) \Bitrix\Main\Config\Option::get('main', 'server_name');
}

/** Задача через классический API (то же, что REST tasks.task.add) */
function make_task(string $title, array $extra = []): int
{
    $task = \CTaskItem::add(['TITLE' => $title, 'RESPONSIBLE_ID' => 1, 'CREATED_BY' => 1] + $extra, 1);

    return (int) $task->getId();
}

function task_row(int $id): ?array
{
    $row = db_row("SELECT ID, TITLE, CHANGED_DATE, CHANGED_BY, ZOMBIE, ACTIVITY_DATE FROM b_tasks WHERE ID = $id");

    return $row === null ? null : array_map(static fn ($v) => is_object($v) ? (string) $v : $v, $row);
}

/** Выполнить отложенные фоновые задания (в веб-запросе ядро делает это после ответа) */
function flush_jobs(): void
{
    global $USER;
    $id = \is_object($USER) ? (int) $USER->GetID() : 1;
    $app = \Bitrix\Main\Application::getInstance();
    $m = new \ReflectionMethod($app, 'runBackgroundJobs');
    $m->invoke($app);
    // main 26.1100: фоновые задания ядра в CLI оставляют глобальный $USER = null — вернуть того же пользователя
    if (!\is_object($USER)) {
        $USER = new \CUser();
        $USER->Authorize($id > 0 ? $id : 1);
    }
}

/** Тестовый сотрудник (без письма; приём из #12). Возвращает ID */
function ensure_user(string $login, string $name = 'Тест'): int
{
    $row = db_row("SELECT ID FROM b_user WHERE LOGIN = '" . addslashes($login) . "'");
    if ($row) {
        return (int) $row['ID'];
    }
    $pass = bin2hex(random_bytes(12)) . 'Aa1!';
    $user = new \CUser();
    $id = (int) $user->Add([
        'LOGIN' => $login, 'EMAIL' => $login . '@example.test', 'NAME' => $name, 'LAST_NAME' => $login,
        'ACTIVE' => 'Y', 'PASSWORD' => $pass, 'CONFIRM_PASSWORD' => $pass,
        'UF_DEPARTMENT' => [1], 'GROUP_ID' => [3, 4, 12],
    ]);
    if (!$id) {
        throw new \RuntimeException('user add failed: ' . $user->LAST_ERROR);
    }

    return $id;
}

/** Скрытое пользовательское поле задачи (приём из #10). Возвращает ID поля */
function ensure_task_uf(string $name = 'UF_SYNC_UID'): int
{
    $row = db_row("SELECT ID FROM b_user_field WHERE ENTITY_ID = 'TASKS_TASK' AND FIELD_NAME = '" . addslashes($name) . "'");
    if ($row) {
        return (int) $row['ID'];
    }
    $uf = new \CUserTypeEntity();
    $id = (int) $uf->Add([
        'ENTITY_ID' => 'TASKS_TASK', 'FIELD_NAME' => $name, 'USER_TYPE_ID' => 'string', 'XML_ID' => 'tasksync_guid',
        'MULTIPLE' => 'N', 'MANDATORY' => 'N', 'SHOW_FILTER' => 'N', 'SHOW_IN_LIST' => 'N', 'EDIT_IN_LIST' => 'N',
        'IS_SEARCHABLE' => 'N', 'SETTINGS' => ['SIZE' => 36, 'MAX_LENGTH' => 36],
        'EDIT_FORM_LABEL' => ['ru' => 'GUID синхронизации', 'en' => 'Sync GUID'],
    ]);
    if (!$id) {
        global $APPLICATION;
        $ex = $APPLICATION->GetException();
        throw new \RuntimeException('uf add failed: ' . ($ex ? $ex->GetString() : '?'));
    }

    return $id;
}

function task_uf(int $taskId, string $name = 'UF_SYNC_UID'): ?string
{
    $row = db_row("SELECT $name V FROM b_uts_tasks_task WHERE VALUE_ID = $taskId");

    return $row['V'] ?? null;
}
