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
// Действия выполняются штатным API (CTaskItem, CUser, CSocNetGroup) — события модуля пишут outbox как в UI.
declare(strict_types=1);
$_SERVER['DOCUMENT_ROOT'] = '/opt/www';
define('NO_KEEP_STATISTIC', true);
define('NOT_CHECK_PERMISSIONS', true);
require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/prolog_before.php';

use Bitrix\Main\Loader;
use Bitrix\Main\UserTable;
use Bitrix\Socialnetwork\WorkgroupTable;
use Bitrix\Tasks\Internals\TaskTable;
use Dsefremov\Tasksync\Bitrix\ServiceFactory;
use Dsefremov\Tasksync\Bitrix\Tasks\ClassicTaskGateway;

foreach (['dsefremov.tasksync', 'tasks', 'socialnetwork', 'recyclebin'] as $m) {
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
switch ($action) {
    case 'user_add':
        $p = bin2hex(random_bytes(10)) . 'Aa1!';
        $u = new CUser();
        $out['id'] = (int) $u->Add(['LOGIN' => $args['login'], 'EMAIL' => $args['email'] ?? '', 'XML_ID' => $args['xml_id'] ?? '', 'NAME' => $args['name'] ?? ucfirst((string) $args['login']),
            'LAST_NAME' => $args['last_name'] ?? 'Тестов', 'ACTIVE' => ($args['active'] ?? true) ? 'Y' : 'N', 'PASSWORD' => $p, 'CONFIRM_PASSWORD' => $p]) ?: exit('CUser::Add: ' . $u->LAST_ERROR . "\n");
        break;
    case 'group_add':
        $subject = CSocNetGroupSubject::GetList(['SORT' => 'ASC'], [], false, false, ['ID'])->Fetch();
        $out['id'] = (int) CSocNetGroup::CreateGroup($userId($args['owner'] ?? 'admin'), ['SITE_ID' => CSite::GetDefSite(), 'NAME' => $args['name'], 'DESCRIPTION' => $args['description'] ?? '',
            'VISIBLE' => 'Y', 'OPENED' => 'N', 'SUBJECT_ID' => (int) $subject['ID'], 'INITIATE_PERMS' => 'E', 'SPAM_PERMS' => 'K']);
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
            $f['DEADLINE'] = \Bitrix\Main\Type\DateTime::createFromTimestamp((int) strtotime($args['deadline']));
        }
        $out['id'] = CTaskItem::add($f, 1)->getId();
        $out['guid'] = $s->node->registry->findByLocal('task', (int) $out['id'])?->guid;
        break;
    case 'task_update':
        $f = $args['fields'] ?? [];
        foreach (['AUDITORS', 'ACCOMPLICES'] as $k) {
            if (isset($f[$k])) {
                $f[$k] = array_map($userId, $f[$k]);
            }
        }
        foreach (['RESPONSIBLE_ID', 'CREATED_BY'] as $k) {
            if (isset($f[$k])) {
                $f[$k] = $userId($f[$k]);
            }
        }
        (new CTaskItem($taskByGuid($args), 1))->update($f);
        break;
    case 'task_delete':
        (new CTaskItem($taskByGuid($args), 1))->delete();
        break;
    case 'task_restore':
        $id = (int) ($s->node->registry->findByGuid((string) $args['guid'])?->localId ?? exit("guid не найден\n"));
        $bin = \Bitrix\Recyclebin\Internals\Models\RecyclebinTable::getList(['filter' => ['=ENTITY_ID' => $id, '=ENTITY_TYPE' => 'tasks_task'], 'order' => ['ID' => 'DESC']])->fetch();
        $r = \Bitrix\Recyclebin\Recyclebin::restore((int) $bin['ID'], ['skipAdminRightsCheck' => true]);
        $out['restored'] = is_object($r) ? $r->isSuccess() : (bool) $r;
        break;
    case 'limit': // защитный лимит автосоздания пользователей (#20): {"value":N}
        \Bitrix\Main\Config\Option::set('dsefremov.tasksync', 'autocreate_user_limit', (string) (int) $args['value']);
        $out['limit'] = (int) $args['value'];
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
        foreach (['guid', 'guid_alias', 'state', 'field_state', 'outbox', 'inbox', 'conflict_log', 'nonce', 'cursor', 'signal', 'dirty', 'set_state'] as $t) {
            $s->db->execute('DELETE FROM b_tasksync_' . $t);
        }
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
    $out['tasks'][] = ['ID' => (int) $row['ID'], 'GUID' => $guid('task', (int) $row['ID']), 'TITLE' => $t['TITLE'], 'DESCRIPTION' => $t['DESCRIPTION'], 'STATUS' => $t['STATUS'],
        'PRIORITY' => $t['PRIORITY'], 'DEADLINE' => $t['DEADLINE'], 'CREATED_BY' => $login($t['CREATED_BY']), 'RESPONSIBLE' => $login($t['RESPONSIBLE_ID']),
        'AUDITORS' => $members($t['AUDITORS']), 'ACCOMPLICES' => $members($t['ACCOMPLICES']), 'TAGS' => $tags, 'GROUP' => $group, 'PARENT' => $parent, 'UF' => $t['UF']];
}
$out['bin'] = array_map(static fn(array $b): int => (int) $b['ENTITY_ID'], \Bitrix\Recyclebin\Internals\Models\RecyclebinTable::getList(['select' => ['ENTITY_ID'], 'filter' => ['=ENTITY_TYPE' => 'tasks_task']])->fetchAll());
$out['users'] = array_map(static fn(array $u): array => $u + ['GUID' => $guid('user', (int) $u['ID'])], UserTable::getList(['select' => ['ID', 'LOGIN', 'EMAIL', 'XML_ID', 'ACTIVE', 'UF_DEPARTMENT'], 'filter' => ['=EXTERNAL_AUTH_ID' => null], 'order' => ['ID' => 'ASC']])->fetchAll());
$out['groups'] = array_map(static fn(array $g): array => $g + ['GUID' => $guid('group', (int) $g['ID'])], WorkgroupTable::getList(['select' => ['ID', 'NAME', 'OWNER_ID', 'DESCRIPTION'], 'order' => ['ID' => 'ASC']])->fetchAll());
$out['outbox'] = $db->fetchAll('SELECT ID, SEQ, ENTITY_TYPE, OP, STATUS, ATTEMPTS, LAST_ERROR FROM b_tasksync_outbox ORDER BY ID');
$out['inbox'] = $db->fetchAll('SELECT SEQ, ENTITY_TYPE, STATUS, RESULT FROM b_tasksync_inbox ORDER BY ID');
$out['conflicts'] = $db->fetchAll('SELECT ENTITY_TYPE, FIELD, RULE_CODE, LOSER_VALUE FROM b_tasksync_conflict_log ORDER BY ID');
$out['signals'] = $db->fetchAll('SELECT CODE, MESSAGE FROM b_tasksync_signal ORDER BY ID');
$out['registry'] = $db->fetchAll("SELECT LOWER(HEX(GUID)) AS GUID, ENTITY_TYPE, LOCAL_ID, ORIGIN_NODE, STATE FROM b_tasksync_guid ORDER BY ID");
echo json_encode($out, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), "\n";
