<?php

declare(strict_types=1);

// #7 События чек-листа задачи: добавление, переименование, выполнение, перестановка, удаление
// через V2 CheckListService (его вызывает SaveCheckListCommand новой карточки) и через старый фасад
// (REST task.checklistitem.*). Смотрим ORM-события CheckListTable, OnTaskUpdate, CHANGED_DATE задачи.
require __DIR__ . '/bootstrap.php';

use Bitrix\Tasks\CheckList\Task\TaskCheckListFacade;
use Bitrix\Tasks\V2\Internal\DI\Container;
use Bitrix\Tasks\V2\Internal\Service\CheckList\CheckListService;

out('stand', stand() . ' tasks=' . \Bitrix\Main\ModuleManager::getVersion('tasks'));
probe_listen([
    'tasks' => [
        'OnTaskUpdate', 'OnBeforeTaskUpdate',
        '\\Bitrix\\Tasks\\Internals\\Task::OnAfterUpdate',
        '\\Bitrix\\Tasks\\Internals\\Task\\CheckList::OnAfterAdd',
        '\\Bitrix\\Tasks\\Internals\\Task\\CheckList::OnAfterUpdate',
        '\\Bitrix\\Tasks\\Internals\\Task\\CheckList::OnAfterDelete',
    ],
    'im' => ['OnAfterMessagesAdd'],
]);

/** Сжатый вывод события: имя + ID/поля из ORM-события */
function ev_short(array $events): array
{
    $r = [];
    foreach ($events as $e) {
        $p = $e['args'][0]['params'] ?? [];
        $id = $p['id']['ID'] ?? $p['id'] ?? $p['primary']['ID'] ?? ($e['args'][0] ?? null);
        $fields = isset($p['fields']) && is_array($p['fields']) ? implode(',', array_keys($p['fields'])) : '';
        $r[] = $e['module'] . ':' . $e['event'] . (is_scalar($id) ? " id=$id" : '') . ($fields ? " [$fields]" : '');
    }

    return $r;
}

function items(int $taskId): array
{
    return db_all("SELECT i.ID, COALESCE(t.PARENT_ID, 0) PARENT_ID, i.TITLE, i.IS_COMPLETE, i.SORT_INDEX
        FROM b_tasks_checklist_items i LEFT JOIN b_tasks_checklist_items_tree t ON t.CHILD_ID = i.ID AND t.LEVEL = 1
        WHERE i.TASK_ID = $taskId ORDER BY PARENT_ID, i.SORT_INDEX");
}

function step(string $title, int $taskId, callable $fn): void
{
    $before = task_row($taskId);
    sleep(1); // чтобы изменение CHANGED_DATE было видно
    try {
        $fn();
    } catch (\Throwable $e) {
        out("$title: ошибка", get_class($e) . ': ' . $e->getMessage());
    }
    flush_jobs();
    $after = task_row($taskId);
    out($title, [
        'events' => ev_short(probe_take()),
        'task.CHANGED_DATE' => $before['CHANGED_DATE'] . ' → ' . $after['CHANGED_DATE'],
        'task.ACTIVITY_DATE' => $before['ACTIVITY_DATE'] . ' → ' . $after['ACTIVITY_DATE'],
        'items' => items($taskId),
    ]);
}

$svc = Container::getInstance()->get(CheckListService::class);
$taskId = make_task('p07 чек-лист ' . date('H:i:s'));
flush_jobs();
probe_take();
out('task', $taskId);


/** текущий чек-лист как массив V2 (как его отдаёт карточка) */
function v2_current(int $taskId): array
{
    $provider = Container::getInstance()->get(\Bitrix\Tasks\V2\Public\Provider\CheckListProvider::class);

    return $provider->getByEntity(entityId: $taskId, userId: 1, type: \Bitrix\Tasks\V2\Internal\Entity\CheckList\Type::Task)->toArray();
}

step('1. V2 save: новый чек-лист из 3 пунктов', $taskId, function () use ($svc, $taskId) {
    $svc->save([
        ['nodeId' => 'root1', 'title' => 'Чек-лист p07', 'parentId' => 0, 'sortIndex' => 0],
        ['nodeId' => 'n1', 'parentNodeId' => 'root1', 'title' => 'Пункт 1', 'sortIndex' => 0],
        ['nodeId' => 'n2', 'parentNodeId' => 'root1', 'title' => 'Пункт 2', 'sortIndex' => 1],
        ['nodeId' => 'n3', 'parentNodeId' => 'root1', 'title' => 'Пункт 3', 'sortIndex' => 2],
    ], $taskId, 1);
});

$ids = array_column(array_filter(items($taskId), static fn ($i) => (int) $i['PARENT_ID'] > 0), 'ID', 'TITLE');

step('2. V2 save: переименовать «Пункт 2»', $taskId, function () use ($svc, $taskId) {
    $list = v2_current($taskId);
    foreach ($list as &$i) {
        if ($i['title'] === 'Пункт 2') {
            $i['title'] = 'Пункт 2 (переименован)';
        }
    }
    $svc->save($list, $taskId, 1);
});

step('3. V2 complete: отметить «Пункт 1» выполненным', $taskId, function () use ($svc, $ids) {
    $svc->complete([(int) $ids['Пункт 1']], 1);
});

step('4. V2 save: переставить «Пункт 3» в начало', $taskId, function () use ($svc, $taskId) {
    $list = v2_current($taskId);
    foreach ($list as &$i) {
        if ((int) ($i['parentId'] ?? 0) > 0) {
            $i['sortIndex'] = $i['title'] === 'Пункт 3' ? 0 : ((int) $i['sortIndex'] + 1);
        }
    }
    $svc->save($list, $taskId, 1);
});

step('5. V2 save: удалить «Пункт 3» (отправить список без него)', $taskId, function () use ($svc, $taskId) {
    $list = array_values(array_filter(v2_current($taskId), static fn ($i) => $i['title'] !== 'Пункт 3'));
    $svc->save($list, $taskId, 1);
});

step('6. старый фасад (REST task.checklistitem.add/update/complete/delete)', $taskId, function () use ($taskId) {
    $root = items($taskId)[0];
    $add = TaskCheckListFacade::add($taskId, 1, ['TITLE' => 'Пункт через фасад', 'PARENT_ID' => (int) $root['ID']]);
    $item = $add->getData()['ITEM'];
    TaskCheckListFacade::update($taskId, 1, $item, ['TITLE' => 'Пункт через фасад (изм.)']);
    TaskCheckListFacade::complete($taskId, 1, $item);
    TaskCheckListFacade::delete($taskId, 1, $item);
});

out('7. UF у пунктов чек-листа', [
    'CheckListTable::getUfId()' => \Bitrix\Tasks\Internals\Task\CheckListTable::getUfId(),
    'uf_fields' => db_all("SELECT FIELD_NAME, USER_TYPE_ID FROM b_user_field WHERE ENTITY_ID = 'TASKS_TASK_CHECKLIST'"),
]);
