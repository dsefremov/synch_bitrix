<?php
// Проверка задач, пользователей и групп на стенде (#20–#22): stands/tasks.sh <stand> <action> [json]
//   user_add {"login":..,"email":..,"xml_id":..,"active":true}   group_add {"name":..,"owner":"login"}
//   task_add {"title":..,"description":..,"created_by":"login","responsible":"login","auditors":[logins],
//             "accomplices":[logins],"tags":[..],"group":"name","parent":"title","deadline":"ISO"}
//   task_update {"guid":..,"fields":{"TITLE":..,"TAGS":[..],"AUDITORS":[logins],"STATUS":N,...}}
//   task_delete {"guid":..} — штатно, в корзину   task_restore {"guid":..} — из корзины (Recyclebin::restore)
//   state — задачи (ссылки логинами/названиями), корзина, тестовые пользователи и группы, реестр, очереди, журналы
//   limit {"value":N} — лимит автосоздания пользователей
//   reset — только тестовые стенды: задачи (и корзина), пользователи ts_*, группы «TS *», таблицы модуля
//   forget — только таблицы модуля (кроме номера схемы): портал «с данными до установки модуля» (#26, #27)
//   cl_add {"guid":task,"title":..,"parent":"название"|null,"important":bool}  cl_update {"guid":task,"title":..,"fields":{TITLE,IS_COMPLETE,..}}
//   cl_delete_v2 {"guid":task,"title":..} — как новая карточка: сохранение списка без пункта (события пункта нет)
//   reconcile — ночная сверка (cli/reconcile.php --full)
//   msg_post {"guid":task,"text":..} — сообщение в чат задачи от "as"   msg_edit {"guid":task,"text":..,"new":..}
//   msg_delete {"guid":task,"text":..} — как в чате (мягкое удаление)
//   file_upload {"name":..,"content":..|"size":байт} — файл в «Загруженные файлы» пользователя "as"
//   task_update {"fields":{"FILES":[имена файлов]}} — прикрепить к задаче; msg_post {"files":[имена]} — в сообщение
//   file_limit {"mb":N} — лимит файла (max_file_size_mb)
//   file_version {"name":..,"content":..|"size":байт} — новая версия файла Диска, как правка документа (событие onAfterAddVersion)
//   attach_copy {"guid":задача,"from":задача-источник,"name":..} — как в UI: прикрепить уже прикреплённый к "from" файл;
//                Диск 26.1800 делает копию (UserFieldManager::cloneUfValuesFromAttachedObject, ADR-032)
//   file_trash {"id":ID файла Диска} — удалить файл на Диске в корзину, как в UI (File::markDeleted)
//   cl_move {"guid":task,"title":..,"parent":"название"} — перенос пункта в другой чек-лист сохранением карточки (V2)
//   acting_probe — 14 смен пользователя ActingUser::run без сессии (как приём от пира): обработчики
//                  onRegenerateSessionId не растут, пользователь процесса восстановлен (регрессия: зависание приёма)
//   group_add {"visible":bool,"opened":bool,"members":{"login":"E"|"K"}} — видимость, открытость и участники (ADR-033)
//   group_update {"name":..,"fields":{"VISIBLE":bool,"OPENED":bool,"DESCRIPTION":..}} — как настройки группы (OnSocNetGroupUpdate)
//   group_member {"name":..,"login":..,"role":"E"|"K"|null} — добавить, сменить роль, исключить (OnSocNetUserToGroup*)
//   access {"guid":..,"login":..} — видит ли пользователь задачу: право чтения (TaskAccessController) и список CTasks от его имени
//   rem_add {"guid":..,"login":..,"item":{remindBy,remindVia,recipient,nextRemindTs|"in":секунд,before,rrule}} — напоминание
//          пользователя, как карточка задачи (AddReminderCommand, событие OnTaskReminderAdd)
//   rem_update {"guid":..,"login":..,"index":N,"item":{..}} / rem_delete {"guid":..,"login":..,"index":N} — как карточка
//          (UpdateReminderCommand / DeleteReminderCommand: событий нет, ADR-034); index — по порядку ID
//   im_since {"since":ID} — сообщения im после ID: колокольчик (кому, от кого, событие, текст) и чаты задач (задача, автор,
//          системное ли, метка модуля); "max_id" — последний ID (метка для следующего шага)
//   counters {"logins":[..]} — счётчики задач пользователей (b_tasks_scorer: просроченные и прочие ненулевые)
//   agents_expired — агенты просрочки ядра (Counter\Agent::expired/expiredSoon) по GUID задач
//   outbox_replay {"guid":..} — только стенды: последнюю отправленную запись GUID снова в pending (повтор того же конверта)
//   user_add {"admin":true} — в группе администраторов (может править любую задачу)
//   user_add: пароль из STUB_SECRET (окружение, см. tasks.sh), иначе случайный
//   "as":"login" в любом действии — от имени пользователя (как в браузере), по умолчанию admin
// Задачи — через ClassicTaskGateway модуля (CTaskItem только за шлюзом), пользователи и группы — CUser,
// CSocNetGroup, чек-листы — штатный фасад; события модуля пишут outbox как в UI.
declare(strict_types=1);
$_SERVER['DOCUMENT_ROOT'] = '/opt/www';
define('NO_KEEP_STATISTIC', true);
define('NOT_CHECK_PERMISSIONS', true);
require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/prolog_before.php';

use Bitrix\Main\Loader;
use Bitrix\Main\UserTable;
use Bitrix\Socialnetwork\WorkgroupTable;
use Bitrix\Tasks\Internals\TaskTable;
use Dsefremov\Tasksync\Bitrix\ActingUser;
use Dsefremov\Tasksync\Bitrix\ServiceFactory;
use Dsefremov\Tasksync\Bitrix\Tasks\ChecklistGatewayBitrix;
use Dsefremov\Tasksync\Bitrix\Tasks\ClassicTaskGateway;

foreach (['dsefremov.tasksync', 'tasks', 'socialnetwork', 'recyclebin', 'im', 'disk'] as $m) {
    Loader::includeModule($m) || exit("нет модуля $m\n");
}
$s = ServiceFactory::get();
$gw = new ClassicTaskGateway();
$action = getenv('STUB_ACTION') ?: 'state';
$args = json_decode(getenv('STUB_ARGS') ?: '{}', true) ?: [];
$userId = static fn(string $login): int => (int) (UserTable::getList(['select' => ['ID'], 'filter' => ['=LOGIN' => $login]])->fetch()['ID'] ?? exit("нет пользователя $login\n"));
$login = static fn(int $id): ?string => $id > 0 ? (UserTable::getList(['select' => ['LOGIN'], 'filter' => ['=ID' => $id]])->fetch()['LOGIN'] ?? "#$id") : null;
$groupId = static fn(string $name): int => (int) (WorkgroupTable::getList(['select' => ['ID'], 'filter' => ['=NAME' => $name]])->fetch()['ID'] ?? exit("нет группы $name\n"));
$taskByGuid = static function (array $args) use ($s): int {
    $r = $s->node->registry->findByGuid((string) ($args['guid'] ?? ''));

    return (int) ($r?->localId ?? exit("guid не найден\n"));
};
$out = ['node' => $s->node->nodeId, 'action' => $action];
// участник группы как в интерфейсе: штатные CSocNetUserToGroup::Add/Update/Delete (события OnSocNetUserToGroup*)
$groupMember = static function (int $gid, int $uid, ?string $role): void {
    $rel = \Bitrix\Socialnetwork\UserToGroupTable::getList(['select' => ['ID', 'ROLE'], 'filter' => ['=GROUP_ID' => $gid, '=USER_ID' => $uid]])->fetch();
    $now = \Bitrix\Main\Application::getConnection()->getSqlHelper()->getCurrentDateTimeFunction();
    $ok = match (true) {
        $role === null => !$rel || CSocNetUserToGroup::Delete((int) $rel['ID']),
        !$rel => (bool) CSocNetUserToGroup::Add(['USER_ID' => $uid, 'GROUP_ID' => $gid, 'ROLE' => $role, 'INITIATED_BY_TYPE' => SONET_INITIATED_BY_GROUP,
            'INITIATED_BY_USER_ID' => 1, '=DATE_CREATE' => $now, '=DATE_UPDATE' => $now]),
        default => $rel['ROLE'] === $role || CSocNetUserToGroup::Update((int) $rel['ID'], ['ROLE' => $role, '=DATE_UPDATE' => $now]),
    };
    $ok || exit('участник группы: ' . ($GLOBALS['APPLICATION']->GetException()?->GetString() ?? '') . "\n");
};
$cl = new ChecklistGatewayBitrix();
$itemByTitle = static function (int $taskId, string $title) use ($cl): int {
    foreach ($cl->items($taskId) as $id) {
        if (($cl->get($id)['TITLE'] ?? null) === $title) {
            return $id;
        }
    }
    exit("нет пункта $title\n");
};
// файл Диска по имени (последний загруженный с таким именем)
$fileByName = static fn(string $name): int => (int) (\Bitrix\Main\Application::getConnection()->query(
    "SELECT ID FROM b_disk_object WHERE TYPE = 3 AND DELETED_TYPE = 0 AND NAME = '" . \Bitrix\Main\Application::getConnection()->getSqlHelper()->forSql($name) . "' ORDER BY ID DESC LIMIT 1",
)->fetch()['ID'] ?? exit("нет файла $name\n"));
$fileInfo = static function (int $id): array {
    $f = \Bitrix\Disk\File::loadById($id, ['STORAGE']);
    $path = $_SERVER['DOCUMENT_ROOT'] . \CFile::GetPath((int) $f?->getFileId());

    return ['NAME' => $f?->getName(), 'SIZE' => (int) $f?->getSize(), 'SHA256' => is_file($path) ? substr((string) hash_file('sha256', $path), 0, 16) : null, 'STORAGE' => $f?->getStorage()?->getName(), 'DISK_ID' => $id];
};
$chatOf = static fn(int $taskId): int => (int) (\Bitrix\Main\Application::getConnection()->query("SELECT ID FROM b_im_chat WHERE ENTITY_TYPE = 'TASKS_TASK' AND ENTITY_ID = '" . $taskId . "'")->fetch()['ID'] ?? exit("нет чата задачи\n"));
$messages = static function (int $taskId): array {
    return \Bitrix\Main\Application::getConnection()->query(
        'SELECT m.ID, m.AUTHOR_ID, m.MESSAGE, UNIX_TIMESTAMP(m.DATE_CREATE) AS TS,'
        . " (SELECT PARAM_VALUE FROM b_im_message_param WHERE MESSAGE_ID = m.ID AND PARAM_NAME = 'IS_DELETED' LIMIT 1) AS DEL,"
        . " (SELECT PARAM_VALUE FROM b_im_message_param WHERE MESSAGE_ID = m.ID AND PARAM_NAME = 'TASKSYNC_GUID' LIMIT 1) AS MARKER"
        . " FROM b_im_message m JOIN b_im_chat c ON c.ID = m.CHAT_ID AND c.ENTITY_TYPE = 'TASKS_TASK' AND c.ENTITY_ID = '" . $taskId . "' ORDER BY m.ID",
    )->fetchAll();
};
$msgByText = static function (int $taskId, string $text) use ($messages): array {
    foreach ($messages($taskId) as $m) {
        if ($m['MESSAGE'] === $text && $m['DEL'] !== 'Y') {
            return $m;
        }
    }
    exit("нет сообщения $text\n");
};
// содержимое файла: "content" или "size" случайных байт кусками по 1 МБ (60 МБ не держим в памяти)
$bytes = static function (string $path, array $args): void {
    $fh = fopen($path, 'wb');
    if (isset($args['size'])) {
        for ($left = (int) $args['size']; $left > 0; $left -= 1048576) {
            fwrite($fh, random_bytes(min(1048576, $left)));
        }
    } else {
        fwrite($fh, (string) ($args['content'] ?? ''));
    }
    fclose($fh);
};
$run = static function (\Closure $fn) use ($args, $userId): void {
    // от имени пользователя, как в браузере: события модуля видят автора, корзина — владельца
    ActingUser::run($userId((string) ($args['as'] ?? 'admin')), static function () use ($fn): array {
        $fn();
        $app = \Bitrix\Main\Application::getInstance();
        (new \ReflectionMethod($app, 'runBackgroundJobs'))->invoke($app); // отложенные задания (ACTIVITY_DATE) — как в конце хита

        return [];
    });
};
// таблицы модуля (номер схемы — сохраняется: иначе миграция сочтёт портал версией 0.1.x)
$forget = static function (\Dsefremov\Tasksync\Db\Db $db, ?\Dsefremov\Tasksync\Sync\EpochMarker $marker): void {
    $marker?->clear(); // метка эпохи (#29): иначе пустые таблицы выглядели бы восстановлением из бэкапа
    foreach (['guid', 'guid_alias', 'state', 'field_state', 'outbox', 'inbox', 'conflict_log', 'nonce', 'signal', 'dirty', 'set_state', 'owner', 'file_job', 'file_lineage', 'stamp_progress', 'match_candidate', 'initial_run', 'run', 'reminder_set'] as $t) {
        $db->execute('DELETE FROM b_tasksync_' . $t);
    }
    $db->execute("DELETE FROM b_tasksync_cursor WHERE NAME <> 'schema_version'");
};
if ($action === 'acting_probe') {
    $handlers = static fn(): int => \count(\Bitrix\Main\EventManager::getInstance()->findEventHandlers('main', 'onRegenerateSessionId'));
    global $USER;
    $USER = new \CUser();
    $before = $handlers();
    $t0 = microtime(true);
    for ($i = 0; $i < 14; $i++) {
        ActingUser::run($i % 2 === 0 ? 1 : null, static fn(): array => []);
    }
    echo json_encode(['before' => $before, 'after' => $handlers(), 'current' => ActingUser::current(), 'seconds' => round(microtime(true) - $t0, 2)]), "\n";
    exit;
}
switch ($action) {
    case 'user_add':
        $p = (string) getenv('STUB_SECRET') !== '' ? (string) getenv('STUB_SECRET') : bin2hex(random_bytes(10)) . 'Aa1!';
        $u = new CUser();
        $out['id'] = (int) $u->Add(['LOGIN' => $args['login'], 'EMAIL' => $args['email'] ?? '', 'XML_ID' => $args['xml_id'] ?? '', 'NAME' => $args['name'] ?? ucfirst((string) $args['login']),
            'LAST_NAME' => $args['last_name'] ?? 'Тестов', 'ACTIVE' => ($args['active'] ?? true) ? 'Y' : 'N', 'PASSWORD' => $p, 'CONFIRM_PASSWORD' => $p,
            // сотрудник (подразделение), как на портале: im 26.1500 не пускает экстранет-пользователя без подразделения в чат задачи
            'UF_DEPARTMENT' => [(int) ($args['department'] ?? 1)],
            // "employee":true — в группе «Сотрудники» сайта, как приглашённый через интерфейс: может войти и открыть /company/
            'GROUP_ID' => ($args['admin'] ?? false) ? [1] : (($args['employee'] ?? false) ? [(int) (\Bitrix\Main\GroupTable::getList(['select' => ['ID'], 'filter' => ['=STRING_ID' => 'EMPLOYEES_' . CSite::GetDefSite()]])->fetch()['ID'] ?? 0)] : [])]) ?: exit('CUser::Add: ' . $u->LAST_ERROR . "\n");
        break;
    case 'group_add':
        $subject = CSocNetGroupSubject::GetList(['SORT' => 'ASC'], [], false, false, ['ID'])->Fetch();
        $out['id'] = (int) CSocNetGroup::CreateGroup($userId($args['owner'] ?? 'admin'), ['SITE_ID' => CSite::GetDefSite(), 'NAME' => $args['name'], 'DESCRIPTION' => $args['description'] ?? '',
            'VISIBLE' => ($args['visible'] ?? true) ? 'Y' : 'N', 'OPENED' => ($args['opened'] ?? false) ? 'Y' : 'N', 'SUBJECT_ID' => (int) $subject['ID'], 'INITIATE_PERMS' => 'E', 'SPAM_PERMS' => 'K']);
        foreach ($args['members'] ?? [] as $l => $role) {
            $groupMember($out['id'], $userId((string) $l), (string) $role);
        }
        break;
    case 'group_update':
        $gid = $groupId((string) $args['name']);
        $data = [];
        foreach ($args['fields'] ?? [] as $k => $v) {
            $data[$k] = \is_bool($v) ? ($v ? 'Y' : 'N') : $v;
        }
        $run(static function () use ($gid, $data): void {
            CSocNetGroup::Update($gid, $data) || exit('CSocNetGroup::Update: ' . ($GLOBALS['APPLICATION']->GetException()?->GetString() ?? '') . "\n");
        });
        break;
    case 'group_member':
        $gid = $groupId((string) $args['name']);
        $uid = $userId((string) $args['login']);
        $role = $args['role'] ?? null;
        $run(static function () use ($groupMember, $gid, $uid, $role): void {
            $groupMember($gid, $uid, $role === null ? null : (string) $role);
        });
        break;
    case 'rem_add':
    case 'rem_update':
    case 'rem_delete':
        $id = $taskByGuid($args);
        $uid = $userId((string) $args['login']);
        $item = (array) ($args['item'] ?? []);
        if (isset($item['in'])) {
            $item['nextRemindTs'] = time() + (int) $item['in'];
            unset($item['in']);
        }
        $existing = iterator_to_array(\Bitrix\Tasks\V2\Internal\DI\Container::getInstance()->get(\Bitrix\Tasks\V2\Internal\Repository\ReminderReadRepositoryInterface::class)->getByTaskId($id, $uid), false);
        usort($existing, static fn($a, $b): int => $a->id <=> $b->id);
        $run(static function () use ($action, $id, $uid, $item, $existing, $args, &$out): void {
            $target = $existing[(int) ($args['index'] ?? 0)] ?? null;
            $result = match ($action) {
                'rem_add' => (new \Bitrix\Tasks\V2\Public\Command\Task\Reminder\AddReminderCommand(\Bitrix\Tasks\V2\Internal\Entity\Task\Reminder::mapFromArray($item + ['userId' => $uid, 'taskId' => $id])))->run(),
                'rem_update' => (new \Bitrix\Tasks\V2\Public\Command\Task\Reminder\UpdateReminderCommand(\Bitrix\Tasks\V2\Internal\Entity\Task\Reminder::mapFromArray($item + ['id' => $target?->id ?? exit("нет напоминания\n"), 'userId' => $uid, 'taskId' => $id])))->run(),
                default => (new \Bitrix\Tasks\V2\Public\Command\Task\Reminder\DeleteReminderCommand($target?->id ?? exit("нет напоминания\n")))->run(),
            };
            $out['ok'] = $result->isSuccess();
            $out['errors'] = $result->getErrorMessages();
        });
        break;
    case 'im_since':
        $c = \Bitrix\Main\Application::getConnection();
        $since = (int) ($args['since'] ?? 0);
        $out['max_id'] = (int) ($c->query('SELECT MAX(ID) AS M FROM b_im_message')->fetch()['M'] ?? 0);
        $out['bell'] = [];
        $out['chat'] = [];
        foreach ($c->query('SELECT m.ID, m.AUTHOR_ID, m.NOTIFY_MODULE, m.NOTIFY_EVENT, m.NOTIFY_TAG, m.MESSAGE, ch.TYPE AS CT, ch.AUTHOR_ID AS OWNER, ch.ENTITY_TYPE, ch.ENTITY_ID,'
            . " (SELECT PARAM_VALUE FROM b_im_message_param WHERE MESSAGE_ID = m.ID AND PARAM_NAME = 'TASKSYNC_GUID' LIMIT 1) AS MARKER"
            . ' FROM b_im_message m JOIN b_im_chat ch ON ch.ID = m.CHAT_ID WHERE m.ID > ' . $since . ' ORDER BY m.ID')->fetchAll() as $m) {
            $text = mb_substr(trim(preg_replace('/\s+/u', ' ', strip_tags((string) $m['MESSAGE']))), 0, 160);
            if ($m['CT'] === 'S') {
                $out['bell'][] = ['ID' => (int) $m['ID'], 'TO' => $login((int) $m['OWNER']), 'FROM' => $login((int) $m['AUTHOR_ID']) ?? 'system', 'MODULE' => $m['NOTIFY_MODULE'], 'EVENT' => $m['NOTIFY_EVENT'], 'TAG' => $m['NOTIFY_TAG'], 'TEXT' => $text];
            } elseif ($m['ENTITY_TYPE'] === 'TASKS_TASK') {
                $out['chat'][] = ['ID' => (int) $m['ID'], 'TASK' => $s->node->registry->findByLocal('task', (int) $m['ENTITY_ID'])?->guid, 'AUTHOR' => $login((int) $m['AUTHOR_ID']) ?? 'system', 'SYNCED' => $m['MARKER'] !== null, 'TEXT' => $text];
            }
        }
        break;
    case 'counters':
        $out['counters'] = [];
        foreach ((array) ($args['logins'] ?? []) as $l) {
            $rows = \Bitrix\Main\Application::getConnection()->query('SELECT TYPE, SUM(VALUE) AS V FROM b_tasks_scorer WHERE USER_ID = ' . $userId((string) $l) . " AND VALUE > 0 AND TYPE NOT LIKE 'flag%' GROUP BY TYPE ORDER BY TYPE")->fetchAll();
            $out['counters'][$l] = array_column($rows, 'V', 'TYPE');
        }
        break;
    case 'agents_expired':
        $out['agents'] = [];
        foreach (\Bitrix\Main\Application::getConnection()->query("SELECT NAME FROM b_agent WHERE MODULE_ID = 'tasks' AND NAME LIKE '%Counter%Agent::expired%'")->fetchAll() as $a) {
            if (preg_match('/::(expired|expiredSoon)\((\d+)\);/', (string) $a['NAME'], $m) && ($g = $s->node->registry->findByLocal('task', (int) $m[2])?->guid) !== null) {
                $out['agents'][$g] = $m[1];
            }
        }
        break;
    case 'outbox_replay':
        $g = (string) ($args['guid'] ?? '');
        $row = $s->db->fetchOne("SELECT ID FROM b_tasksync_outbox WHERE GUID = UNHEX(?) AND STATUS = 'sent' ORDER BY ID DESC LIMIT 1", [str_replace('-', '', $g)]);
        $row !== null || exit("нет отправленной записи\n");
        $s->db->execute("UPDATE b_tasksync_outbox SET STATUS = 'pending', ATTEMPTS = 0, NEXT_ATTEMPT_AT = 0 WHERE ID = ?", [(int) $row['ID']]);
        $out['replay'] = (int) $row['ID'];
        break;
    case 'access':
        $id = $taskByGuid($args);
        $uid = $userId((string) $args['login']);
        $out['access'] = [
            'read' => \Bitrix\Tasks\Access\TaskAccessController::can($uid, \Bitrix\Tasks\Access\ActionDictionary::ACTION_TASK_READ, $id),
            'list' => (bool) CTasks::GetList([], ['ID' => $id, 'CHECK_PERMISSIONS' => 'Y'], ['ID'], ['USER_ID' => $uid])->Fetch(),
            'member_of_group' => ($g = (int) (TaskTable::getById($id)->fetch()['GROUP_ID'] ?? 0)) > 0 && \in_array(CSocNetUserToGroup::GetUserRole($uid, $g), [SONET_ROLES_OWNER, SONET_ROLES_MODERATOR, SONET_ROLES_USER], true),
        ];
        break;
    case 'task_add':
        $f = ['TITLE' => $args['title'], 'DESCRIPTION' => $args['description'] ?? '', 'CREATED_BY' => $userId($args['created_by'] ?? 'admin'),
            'RESPONSIBLE_ID' => $userId($args['responsible'] ?? 'admin'), 'AUDITORS' => array_map($userId, $args['auditors'] ?? []),
            'ACCOMPLICES' => array_map($userId, $args['accomplices'] ?? []), 'TAGS' => $args['tags'] ?? []];
        if (isset($args['group'])) {
            $f['GROUP_ID'] = $groupId($args['group']);
        }
        if (isset($args['parent'])) {
            $f['PARENT_ID'] = (int) (TaskTable::getList(['select' => ['ID'], 'filter' => ['=TITLE' => $args['parent']]])->fetch()['ID'] ?? 0);
        }
        if (isset($args['deadline'])) {
            $f['DEADLINE'] = gmdate('Y-m-d\TH:i:s+00:00', (int) strtotime($args['deadline']));
        }
        $run(static function () use ($gw, $f, &$out): void {
            $out['id'] = $gw->add($f);
        });
        $out['guid'] = $s->node->registry->findByLocal('task', (int) $out['id'])?->guid;
        break;
    case 'task_update':
        $f = $args['fields'] ?? [];
        foreach (['AUDITORS', 'ACCOMPLICES'] as $k) {
            if (isset($f[$k])) {
                $f[$k] = array_map($userId, $f[$k]);
            }
        }
        if (isset($f['FILES'])) {
            $f['FILES'] = array_map($fileByName, $f['FILES']);
        }
        foreach (['RESPONSIBLE_ID', 'CREATED_BY'] as $k) {
            if (isset($f[$k])) {
                $f[$k] = $userId($f[$k]);
            }
        }
        $id = $taskByGuid($args);
        $run(static fn() => $gw->update($id, $f));
        break;
    case 'task_delete':
        $id = $taskByGuid($args);
        $run(static fn() => $gw->delete($id));
        break;
    case 'cl_add':
        $taskId = $taskByGuid($args);
        $parent = isset($args['parent']) ? $itemByTitle($taskId, (string) $args['parent']) : 0;
        $run(static function () use ($cl, $taskId, $parent, $args, &$out): void {
            $out['id'] = $cl->add($taskId, $parent, ['TITLE' => (string) $args['title'], 'IS_COMPLETE' => false, 'IS_IMPORTANT' => (bool) ($args['important'] ?? false), 'SORT_INDEX' => (int) ($args['sort'] ?? 0)]);
        });
        break;
    case 'cl_update':
        $taskId = $taskByGuid($args);
        $item = $itemByTitle($taskId, (string) $args['title']);
        $run(static fn() => $cl->update($item, (array) $args['fields']));
        break;
    case 'cl_delete_v2':
        $taskId = $taskByGuid($args);
        $run(static function () use ($taskId, $args, $userId): void {
            $c = \Bitrix\Tasks\V2\Internal\DI\Container::getInstance();
            $list = $c->get(\Bitrix\Tasks\V2\Public\Provider\CheckListProvider::class)
                ->getByEntity(entityId: $taskId, userId: ActingUser::id(), type: \Bitrix\Tasks\V2\Internal\Entity\CheckList\Type::Task)->toArray();
            $list = array_values(array_filter($list, static fn(array $i): bool => ($i['title'] ?? null) !== $args['title']));
            $c->get(\Bitrix\Tasks\V2\Internal\Service\CheckList\CheckListService::class)->save($list, $taskId, ActingUser::id());
        });
        break;
    case 'msg_post':
        $taskId = $taskByGuid($args);
        $chatId = $chatOf($taskId);
        $author = $userId((string) ($args['as'] ?? 'admin'));
        $files = array_map($fileByName, $args['files'] ?? []);
        $run(static function () use ($chatId, $author, $args, $files, &$out): void {
            if ($files !== []) { // как «прикрепить с Диска» в чате
                $r = CIMDisk::UploadFileFromDisk($chatId, array_map(static fn(int $id): string => 'disk' . $id, $files), (string) $args['text'], ['USER_ID' => $author]);
                $out['ok'] = $out['id'] = (int) ($r['MESSAGE_ID'] ?? 0);

                return;
            }
            $out['ok'] = $out['id'] = (int) CIMMessenger::Add(['DIALOG_ID' => 'chat' . $chatId, 'MESSAGE_TYPE' => 'X', 'FROM_USER_ID' => $author, 'MESSAGE' => (string) $args['text']]);
        });
        break;
    case 'msg_edit':
        $m = $msgByText($taskByGuid($args), (string) $args['text']);
        $run(static function () use ($m, $args, &$out): void { // как из чата: с проверкой прав текущего пользователя
            $r = (new \Bitrix\Im\V2\Message\Update\UpdateService(new \Bitrix\Im\V2\Message((int) $m['ID'])))->update(['MESSAGE' => (string) $args['new']]);
            $out['ok'] = $r->isSuccess() ?: $r->getErrorMessages();
        });
        break;
    case 'msg_delete':
        $m = $msgByText($taskByGuid($args), (string) $args['text']);
        $run(static function () use ($m, &$out): void {
            $r = \Bitrix\Im\V2\Message\Delete\DeleteService::getInstanceByMessage(new \Bitrix\Im\V2\Message((int) $m['ID']))
                ->setContext((new \Bitrix\Im\V2\Service\Context())->setUserId(ActingUser::id()))->delete();
            $out['ok'] = $r->isSuccess() ?: $r->getErrorMessages();
        });
        break;
    case 'file_upload':
        $uid = $userId((string) ($args['as'] ?? 'admin'));
        $tmp = (string) tempnam(sys_get_temp_dir(), 'ts');
        $bytes($tmp, $args);
        $arr = CFile::MakeFileArray($tmp);
        $arr['name'] = (string) $args['name'];
        $folder = \Bitrix\Disk\Driver::getInstance()->getStorageByUserId($uid)->getFolderForUploadedFiles();
        $file = $folder->uploadFile($arr, ['NAME' => (string) $args['name'], 'CREATED_BY' => $uid], [], true);
        unlink($tmp);
        $out['id'] = $file ? (int) $file->getId() : implode('; ', array_map(static fn($e) => $e->getMessage(), $folder->getErrors()));
        break;
    case 'file_version':
        $id = $fileByName((string) $args['name']);
        $uid = $userId((string) ($args['as'] ?? 'admin'));
        $tmp = (string) tempnam(sys_get_temp_dir(), 'ts');
        $bytes($tmp, $args);
        $arr = CFile::MakeFileArray($tmp);
        $arr['name'] = (string) $args['name'];
        $run(static function () use ($id, $arr, $uid, &$out): void {
            $v = \Bitrix\Disk\File::loadById($id)?->uploadVersion($arr, $uid);
            $out['version'] = $v ? (int) $v->getId() : null;
        });
        @unlink($tmp);
        break;
    case 'attach_copy':
        $to = $taskByGuid($args);
        $from = $taskByGuid(['guid' => $args['from'] ?? '']);
        $uid = $userId((string) ($args['as'] ?? 'admin'));
        $att = \Bitrix\Main\Application::getConnection()->query(
            "SELECT a.ID FROM b_disk_attached_object a JOIN b_disk_object o ON o.ID = a.OBJECT_ID WHERE a.MODULE_ID = 'tasks' AND a.ENTITY_ID = " . $from
            . " AND o.NAME = '" . \Bitrix\Main\Application::getConnection()->getSqlHelper()->forSql((string) $args['name']) . "' ORDER BY a.ID DESC LIMIT 1",
        )->fetch()['ID'] ?? exit("нет вложения {$args['name']}\n");
        $manager = \Bitrix\Disk\Driver::getInstance()->getUserFieldManager();
        $clone = $manager->cloneUfValuesFromAttachedObject([(int) $att], $uid) ?? exit('копия: ' . implode('; ', array_map(static fn($e) => $e->getMessage(), $manager->getErrors())) . "\n");
        $copyId = (int) substr((string) ($clone[(int) $att] ?? exit("Диск не сделал копию\n")), 1);
        $current = array_map(intval(...), array_column(\Bitrix\Main\Application::getConnection()->query(
            "SELECT OBJECT_ID FROM b_disk_attached_object WHERE MODULE_ID = 'tasks' AND ENTITY_ID = " . $to . ' ORDER BY ID',
        )->fetchAll(), 'OBJECT_ID'));
        $run(static fn() => $gw->update($to, ['FILES' => array_merge($current, [$copyId])]));
        $out['copy'] = $copyId;
        break;
    case 'file_trash':
        $uid = $userId((string) ($args['as'] ?? 'admin'));
        $run(static function () use ($args, $uid, &$out): void {
            $out['ok'] = (bool) \Bitrix\Disk\File::loadById((int) $args['id'])?->markDeleted($uid);
        });
        break;
    case 'cl_move':
        $taskId = $taskByGuid($args);
        $item = $itemByTitle($taskId, (string) $args['title']);
        $parent = $itemByTitle($taskId, (string) $args['parent']);
        $run(static function () use ($taskId, $item, $parent, &$out): void {
            $c = \Bitrix\Tasks\V2\Internal\DI\Container::getInstance();
            $list = $c->get(\Bitrix\Tasks\V2\Public\Provider\CheckListProvider::class)
                ->getByEntity(entityId: $taskId, userId: ActingUser::id(), type: \Bitrix\Tasks\V2\Internal\Entity\CheckList\Type::Task)->toArray();
            $parentNode = null;
            foreach ($list as $i) {
                if (($i['id'] ?? null) === $parent) {
                    $parentNode = $i['nodeId'] ?? null;
                }
            }
            foreach ($list as $k => $i) {
                if (($i['id'] ?? null) === $item) { // дерево сохранения связывается по nodeId
                    $list[$k]['parentId'] = $parent;
                    $list[$k]['parentNodeId'] = $parentNode;
                }
            }
            $c->get(\Bitrix\Tasks\V2\Internal\Service\CheckList\CheckListService::class)->save(array_values($list), $taskId, ActingUser::id());
            $out['moved'] = $item;
        });
        break;
    case 'file_limit':
        \Bitrix\Main\Config\Option::set('dsefremov.tasksync', 'max_file_size_mb', (string) (int) $args['mb']);
        $out['limit_mb'] = (int) $args['mb'];
        break;
    case 'reconcile':
        $out['reconcile'] = shell_exec('php -f ' . escapeshellarg($_SERVER['DOCUMENT_ROOT'] . '/local/modules/dsefremov.tasksync/cli/reconcile.php') . ' -- --full 2>&1');
        break;
    case 'task_restore':
        $id = (int) ($s->node->registry->findByGuid((string) $args['guid'])?->localId ?? exit("guid не найден\n"));
        $bin = \Bitrix\Recyclebin\Internals\Models\RecyclebinTable::getList(['filter' => ['=ENTITY_ID' => $id, '=ENTITY_TYPE' => 'tasks_task'], 'order' => ['ID' => 'DESC']])->fetch();
        $run(static function () use ($bin, &$out): void {
            $r = \Bitrix\Recyclebin\Recyclebin::restore((int) $bin['ID'], ['skipAdminRightsCheck' => true]);
            $out['restored'] = is_object($r) ? $r->isSuccess() : (bool) $r;
        });
        break;
    case 'limit': // защитный лимит автосоздания пользователей (#20): {"value":N}
        \Bitrix\Main\Config\Option::set('dsefremov.tasksync', 'autocreate_user_limit', (string) (int) $args['value']);
        $out['limit'] = (int) $args['value'];
        break;
    case 'dead': // только для стендов: исчерпанные попытки у замороженных записей outbox (как stub.php dead, ADR-012)
        $out['dead'] = [];
        // {"type":"user"} — только записи этого типа (этап 6: потерянная зависимость задачи)
        $deadType = isset($args['type']) ? (string) $args['type'] : null;
        foreach ($s->db->fetchAll("SELECT ID, LOWER(HEX(GUID)) AS H, ENTITY_TYPE FROM b_tasksync_outbox WHERE STATUS = 'pending' AND SEQ IS NOT NULL") as $row) {
            if ($deadType !== null && $row['ENTITY_TYPE'] !== $deadType) {
                continue;
            }
            $status = $s->node->outbox->markRetry((int) $row['ID'], 'стенд: попытки исчерпаны (имитация)', $s->node->now(), new \Dsefremov\Tasksync\Queue\Backoff(maxAttempts: 1));
            if ($status === 'dead') {
                $s->node->dirty->add(\Dsefremov\Tasksync\Guid\Uuid::fromBinary((string) hex2bin((string) $row['H'])), (string) $row['ENTITY_TYPE'], 'dead', $s->node->now());
                $s->node->signal('outbox_dead', sprintf('outbox #%d — dead (имитация на стенде)', (int) $row['ID']));
                $out['dead'][] = (int) $row['ID'];
            }
        }
        break;
    case 'option': // опции догонки и сверки (#28–#30) — только из белого списка: {"name":"outbox_max_rows","value":"10"}
        $allowed = ['outbox_max_rows', 'outbox_retention_days', 'outbox_max_mb', 'reconcile_at', 'dependency_request_minutes'];
        if (!in_array($args['name'] ?? '', $allowed, true)) {
            fwrite(STDERR, 'option: допустимо ' . implode(', ', $allowed) . "\n");
            exit(1);
        }
        \Bitrix\Main\Config\Option::set('dsefremov.tasksync', (string) $args['name'], (string) $args['value']);
        $out['option'] = [$args['name'] => (string) $args['value']];
        break;
    case 'reset': // только для тестовых стендов
        foreach (TaskTable::getList(['select' => ['ID']])->fetchAll() as $t) {
            (new CTasks())->Delete((int) $t['ID'], ['skipRecycleBin' => true]);
        }
        foreach (\Bitrix\Recyclebin\Internals\Models\RecyclebinTable::getList(['select' => ['ID'], 'filter' => ['=ENTITY_TYPE' => 'tasks_task']])->fetchAll() as $b) {
            \Bitrix\Recyclebin\Recyclebin::remove((int) $b['ID'], ['skipAdminRightsCheck' => true]);
        }
        foreach (UserTable::getList(['select' => ['ID'], 'filter' => ['%=LOGIN' => 'ts_%']])->fetchAll() as $u) {
            CUser::Delete((int) $u['ID']);
        }
        foreach (WorkgroupTable::getList(['select' => ['ID'], 'filter' => ['%=NAME' => 'TS %']])->fetchAll() as $g) {
            CSocNetGroup::Delete((int) $g['ID']);
        }
        // полученные файлы в папке модуля на «Общем диске»
        $root = \Bitrix\Disk\Driver::getInstance()->getStorageByCommonId('shared_files_s1')?->getRootObject();
        $folder = $root?->getChild(['=NAME' => \Dsefremov\Tasksync\Bitrix\Disk\FileGatewayBitrix::FOLDER, 'TYPE' => 2]);
        foreach ($folder instanceof \Bitrix\Disk\Folder ? $folder->getChildren(\Bitrix\Disk\Driver::getInstance()->getFakeSecurityContext()) : [] as $child) {
            $child->delete(\Bitrix\Disk\SystemUser::SYSTEM_USER_ID);
        }
        \Bitrix\Main\Config\Option::set('dsefremov.tasksync', 'max_file_size_mb', '100');
        foreach (['outbox_max_rows', 'outbox_retention_days', 'outbox_max_mb', 'reconcile_at', 'dependency_request_minutes'] as $name) {
            \Bitrix\Main\Config\Option::delete('dsefremov.tasksync', ['name' => $name]);
        }
        $forget($s->db, $s->node->epochMarker);
        break;
    case 'raw_title': // этап 6: правка названия задачи напрямую в БД, в обход событий (расхождение для сверки): {"guid","title"}
        $id = $taskByGuid($args);
        \Bitrix\Main\Application::getConnection()->queryExecute('UPDATE b_tasks SET TITLE = \'' . \Bitrix\Main\Application::getConnection()->getSqlHelper()->forSql((string) $args['title']) . '\' WHERE ID = ' . $id);
        if (class_exists(\Bitrix\Tasks\Internals\Registry\TaskRegistry::class) && method_exists(\Bitrix\Tasks\Internals\Registry\TaskRegistry::class, 'drop')) {
            \Bitrix\Tasks\Internals\Registry\TaskRegistry::getInstance()->drop($id);
        }
        $GLOBALS['CACHE_MANAGER']->ClearByTag('tasks_' . $id);
        $out['raw_title'] = $id;
        break;
    case 'forget': // «модуль только что поставлен на портал с данными»: таблицы модуля пусты, данные портала — на месте
        $forget($s->db, $s->node->epochMarker);
        break;
}
$db = $s->db;
$guid = static fn(string $type, int $id): ?string => $s->node->registry->findByLocal($type, $id)?->guid;
$out['tasks'] = [];
foreach (TaskTable::getList(['select' => ['ID'], 'order' => ['ID' => 'ASC']])->fetchAll() as $row) {
    $t = $gw->get((int) $row['ID']);
    if ($t === null) {
        continue;
    }
    $parent = $t['PARENT_ID'] > 0 ? (TaskTable::getById($t['PARENT_ID'])->fetch()['TITLE'] ?? null) : null;
    $group = $t['GROUP_ID'] > 0 ? (WorkgroupTable::getById($t['GROUP_ID'])->fetch()['NAME'] ?? null) : null;
    $members = static function (array $ids) use ($login): array {
        $l = array_map($login, $ids);
        sort($l);

        return $l;
    };
    $tags = $t['TAGS'];
    sort($tags);
    $items = [];
    foreach ($cl->items((int) $row['ID']) as $itemId) {
        $i = (array) $cl->get($itemId);
        $items[] = ['TITLE' => $i['TITLE'], 'PARENT' => $i['PARENT_ID'] > 0 ? ($cl->get($i['PARENT_ID'])['TITLE'] ?? null) : null, 'DONE' => $i['IS_COMPLETE'], 'IMPORTANT' => $i['IS_IMPORTANT'], 'GUID' => $guid('checklist_item', $itemId)];
    }
    $chat = array_map(static fn(array $m): array => ['AUTHOR' => $login((int) $m['AUTHOR_ID']) ?? 'system', 'MESSAGE' => $m['MESSAGE'], 'DELETED' => $m['DEL'] === 'Y',
        'MARKER' => $m['MARKER'], 'DATE' => gmdate('Y-m-d\\TH:i:s\\Z', (int) $m['TS']), 'GUID' => $guid('chat_message', (int) $m['ID']),
        'FILES' => array_map(static fn(array $p): array => $fileInfo((int) $p['PARAM_VALUE']) + ['GUID' => $guid('file', (int) $p['PARAM_VALUE'])],
            \Bitrix\Main\Application::getConnection()->query("SELECT PARAM_VALUE FROM b_im_message_param WHERE PARAM_NAME = 'FILE_ID' AND MESSAGE_ID = " . (int) $m['ID'])->fetchAll())], $messages((int) $row['ID']));
    // напоминания пар (ADR-034): нормальная форма модуля и сырое время ядра
    $rem = [];
    foreach (\Bitrix\Tasks\Internals\Task\ReminderTable::getList(['select' => ['USER_ID', 'REMIND_DATE', 'TYPE'], 'filter' => ['=TASK_ID' => (int) $row['ID']], 'order' => ['ID' => 'ASC']])->fetchAll() as $r) {
        $l = (string) $login((int) $r['USER_ID']);
        $rem[$l] ??= ['ITEMS' => (new \Dsefremov\Tasksync\Bitrix\Tasks\ReminderGatewayBitrix())->items((int) $row['ID'], (int) $r['USER_ID']), 'AT' => []];
        $rem[$l]['AT'][] = $r['REMIND_DATE'] instanceof \Bitrix\Main\Type\DateTime ? $r['REMIND_DATE']->getTimestamp() : null;
    }
    ksort($rem);
    $out['tasks'][] = ['ID' => (int) $row['ID'], 'CHECKLIST' => $items, 'CHAT' => $chat, 'FILES' => array_map(static fn(int $id): array => $fileInfo($id) + ['GUID' => $guid('file', $id)], $t['FILES'] ?? []), 'GUID' => $guid('task', (int) $row['ID']), 'TITLE' => $t['TITLE'], 'DESCRIPTION' => $t['DESCRIPTION'], 'STATUS' => $t['STATUS'],
        'PRIORITY' => $t['PRIORITY'], 'DEADLINE' => $t['DEADLINE'], 'CREATED_BY' => $login($t['CREATED_BY']), 'RESPONSIBLE' => $login($t['RESPONSIBLE_ID']),
        'AUDITORS' => $members($t['AUDITORS']), 'ACCOMPLICES' => $members($t['ACCOMPLICES']), 'TAGS' => $tags, 'GROUP' => $group, 'PARENT' => $parent, 'UF' => $t['UF'], 'REMINDERS' => $rem];
}
$out['bin'] = array_map(static fn(array $b): int => (int) $b['ENTITY_ID'], \Bitrix\Recyclebin\Internals\Models\RecyclebinTable::getList(['select' => ['ENTITY_ID'], 'filter' => ['=ENTITY_TYPE' => 'tasks_task']])->fetchAll());
// владелец записи корзины (кто удалил): 0 — «<Без имени>» (ADR-018)
$out['bin_owners'] = array_map(static fn(array $b): array => ['TASK' => (int) $b['ENTITY_ID'], 'OWNER' => $login((int) $b['USER_ID']) ?? '<Без имени>'], \Bitrix\Recyclebin\Internals\Models\RecyclebinTable::getList(['select' => ['ENTITY_ID', 'USER_ID'], 'filter' => ['=ENTITY_TYPE' => 'tasks_task']])->fetchAll());
$out['users'] = array_map(static fn(array $u): array => $u + ['GUID' => $guid('user', (int) $u['ID'])], UserTable::getList(['select' => ['ID', 'LOGIN', 'EMAIL', 'XML_ID', 'ACTIVE', 'UF_DEPARTMENT'], 'filter' => ['=EXTERNAL_AUTH_ID' => null], 'order' => ['ID' => 'ASC']])->fetchAll());
$out['groups'] = array_map(static function (array $g) use ($guid, $login): array {
    $m = [];
    foreach (\Bitrix\Socialnetwork\UserToGroupTable::getList(['select' => ['USER_ID', 'ROLE'], 'filter' => ['=GROUP_ID' => (int) $g['ID']]])->fetchAll() as $r) {
        $m[(string) $login((int) $r['USER_ID'])] = $r['ROLE'];
    }
    ksort($m);

    return $g + ['OWNER' => $login((int) $g['OWNER_ID']), 'MEMBERS' => $m, 'GUID' => $guid('group', (int) $g['ID'])];
}, WorkgroupTable::getList(['select' => ['ID', 'NAME', 'OWNER_ID', 'DESCRIPTION', 'VISIBLE', 'OPENED'], 'order' => ['ID' => 'ASC']])->fetchAll());
$out['outbox'] = $db->fetchAll('SELECT ID, SEQ, ENTITY_TYPE, OP, STATUS, ATTEMPTS, LAST_ERROR FROM b_tasksync_outbox ORDER BY ID');
$out['inbox'] = $db->fetchAll('SELECT SEQ, ENTITY_TYPE, STATUS, RESULT FROM b_tasksync_inbox ORDER BY ID');
$out['conflicts'] = $db->fetchAll('SELECT ENTITY_TYPE, FIELD, RULE_CODE, LOSER_VALUE FROM b_tasksync_conflict_log ORDER BY ID');
$out['signals'] = $db->fetchAll('SELECT CODE, LEVEL, MESSAGE FROM b_tasksync_signal ORDER BY ID');
$out['aliases'] = $db->fetchAll('SELECT LOWER(HEX(ALIAS_GUID)) AS ALIAS, LOWER(HEX(GUID)) AS GUID FROM b_tasksync_guid_alias');
$out['file_jobs'] = $db->fetchAll('SELECT LOWER(HEX(GUID)) AS GUID, LOCAL_ID, STATUS, ATTEMPTS, LAST_ERROR FROM b_tasksync_file_job ORDER BY ID');
$out['cursors'] = $db->fetchAll("SELECT NAME, VALUE FROM b_tasksync_cursor WHERE NAME LIKE 'file_stream%'");
$out['candidates'] = $s->node->initial->candidates();
// догонка и пересинхронизация (#28, #29): список «грязных» и состояние пары
$out['dirty'] = $db->fetchAll('SELECT LOWER(HEX(GUID)) AS GUID, ENTITY_TYPE, REASON FROM b_tasksync_dirty ORDER BY GUID');
$out['pair'] = [];
foreach ($db->fetchAll("SELECT NAME, VALUE FROM b_tasksync_cursor WHERE NAME IN ('restore_epoch', 'resync_required', 'resync_dry_run_at', 'out_seq', 'outbox_warned') OR NAME LIKE 'applied_seq%' OR NAME LIKE 'peer_acked_seq%' OR NAME LIKE 'peer_restore_epoch%'") as $c) {
    $out['pair'][$c['NAME']] = (int) $c['VALUE'];
}
// этап 6: прогоны сверки/пересинхронизации и ожидающие зависимость
$out['runs'] = (new \Dsefremov\Tasksync\Sync\RunLog($db))->recent(10);
$out['inbox_parked'] = $db->fetchAll("SELECT EVENT_ID, ENTITY_TYPE, LOWER(HEX(GUID)) AS GUID, PARKED_SINCE, REQUESTED_AT FROM b_tasksync_inbox WHERE STATUS = 'parked'");
$out['registry'] = $db->fetchAll("SELECT LOWER(HEX(GUID)) AS GUID, ENTITY_TYPE, LOCAL_ID, ORIGIN_NODE, STATE FROM b_tasksync_guid ORDER BY ID");
echo json_encode($out, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), "\n";
