<?php

declare(strict_types=1);

// #11 Стабильность ID пунктов чек-листа и пользовательские поля у пунктов (UF-сущность TASKS_TASK_CHECKLIST):
// переименование, выполнение, перенос в другой чек-лист, сохранение всего списка (mergeNodes), копия задачи.
require __DIR__ . '/bootstrap.php';

use Bitrix\Tasks\V2\Internal\DI\Container;
use Bitrix\Tasks\V2\Internal\Service\CheckList\CheckListService;
use Bitrix\Tasks\V2\Public\Provider\CheckListProvider;
use Bitrix\Tasks\V2\Internal\Entity\CheckList\Type;
use Dsefremov\Tasksync\Guid\Uuid;

out('stand', stand() . ' tasks=' . \Bitrix\Main\ModuleManager::getVersion('tasks'));

// UF на пунктах чек-листа
$uf = db_row("SELECT ID FROM b_user_field WHERE ENTITY_ID = 'TASKS_TASK_CHECKLIST' AND FIELD_NAME = 'UF_SYNC_UID'");
if (!$uf) {
    (new \CUserTypeEntity())->Add(['ENTITY_ID' => 'TASKS_TASK_CHECKLIST', 'FIELD_NAME' => 'UF_SYNC_UID', 'USER_TYPE_ID' => 'string',
        'XML_ID' => 'tasksync_guid', 'MULTIPLE' => 'N', 'SHOW_IN_LIST' => 'N', 'EDIT_IN_LIST' => 'N', 'SHOW_FILTER' => 'N', 'IS_SEARCHABLE' => 'N']);
}
out('1. UF на пунктах чек-листа', db_all("SELECT ID, ENTITY_ID, FIELD_NAME, USER_TYPE_ID FROM b_user_field WHERE ENTITY_ID = 'TASKS_TASK_CHECKLIST'"));

$svc = Container::getInstance()->get(CheckListService::class);
$provider = Container::getInstance()->get(CheckListProvider::class);
$cur = static fn (int $t): array => $provider->getByEntity(entityId: $t, userId: 1, type: Type::Task)->toArray();

function snapshot(int $taskId): array
{
    $rows = db_all("SELECT i.ID, COALESCE(t.PARENT_ID, 0) P, i.TITLE, i.IS_COMPLETE C, u.UF_SYNC_UID G
        FROM b_tasks_checklist_items i
        LEFT JOIN b_tasks_checklist_items_tree t ON t.CHILD_ID = i.ID AND t.LEVEL = 1
        LEFT JOIN b_uts_tasks_task_checklist u ON u.VALUE_ID = i.ID
        WHERE i.TASK_ID = $taskId ORDER BY i.ID");

    return array_map(static fn ($r) => "{$r['ID']} p={$r['P']} {$r['C']} «{$r['TITLE']}» guid=" . ($r['G'] ? substr($r['G'], 0, 8) : '-'), $rows);
}

$taskId = make_task('p11 ID чек-листа ' . date('H:i:s'));
$svc->save([
    ['nodeId' => 'a', 'title' => 'Список A', 'parentId' => 0, 'sortIndex' => 0],
    ['nodeId' => 'a1', 'parentNodeId' => 'a', 'title' => 'A1', 'sortIndex' => 0],
    ['nodeId' => 'a2', 'parentNodeId' => 'a', 'title' => 'A2', 'sortIndex' => 1],
    ['nodeId' => 'b', 'title' => 'Список B', 'parentId' => 0, 'sortIndex' => 1],
    ['nodeId' => 'b1', 'parentNodeId' => 'b', 'title' => 'B1', 'sortIndex' => 0],
], $taskId, 1);
global $USER_FIELD_MANAGER;
foreach (db_all("SELECT ID FROM b_tasks_checklist_items WHERE TASK_ID = $taskId") as $r) {
    $USER_FIELD_MANAGER->Update('TASKS_TASK_CHECKLIST', (int) $r['ID'], ['UF_SYNC_UID' => Uuid::v4()]);
}
out('2. создан чек-лист, каждому пункту записан GUID через $USER_FIELD_MANAGER', snapshot($taskId));

$list = $cur($taskId);
foreach ($list as &$i) {
    if ($i['title'] === 'A1') {
        $i['title'] = 'A1 (переименован)';
        $i['isComplete'] = true;
    }
}
unset($i);
$svc->save($list, $taskId, 1);
out('3. V2 save: переименование + выполнение A1', snapshot($taskId));

$list = $cur($taskId);
$bId = null;
foreach ($list as $i) {
    if ($i['title'] === 'Список B') {
        $bId = $i['id'];
        $bNode = $i['nodeId'];
    }
}
foreach ($list as &$i) {
    if ($i['title'] === 'A2') {
        $i['parentId'] = $bId;
        $i['parentNodeId'] = $bNode;
        $i['sortIndex'] = 5;
    }
}
unset($i);
$svc->save($list, $taskId, 1);
out('4. V2 save: перенос A2 из списка A в список B', snapshot($taskId));

$b1 = (int) db_row("SELECT ID FROM b_tasks_checklist_items WHERE TASK_ID = $taskId AND TITLE = 'B1'")['ID'];
// так REST-контроллер task.checklistitem.update собирает объект пункта
$fields = \Bitrix\Tasks\CheckList\Task\TaskCheckListFacade::getList([], ['ID' => $b1])[$b1] ?? [];
$item = new \Bitrix\Tasks\CheckList\Internals\CheckList(0, 1, \Bitrix\Tasks\CheckList\Task\TaskCheckListFacade::class, $fields);
\Bitrix\Tasks\CheckList\Task\TaskCheckListFacade::update($taskId, 1, $item, ['TITLE' => 'B1 (фасад)']);
out('5. старый фасад: переименование B1', snapshot($taskId));

$list = array_map(static function (array $i): array {
    unset($i['id']); // клиент без ID (например, вставка списка заново)

    return $i;
}, $cur($taskId));
try {
    $svc->save($list, $taskId, 1);
} catch (\Throwable $e) {
    out('6: ошибка', $e->getMessage());
}
out('6. V2 save того же списка без id (как новый)', snapshot($taskId));

ensure_task_uf();
$USER_FIELD_MANAGER->Update('TASKS_TASK', $taskId, ['UF_SYNC_UID' => $taskGuid = Uuid::v4()]);
$copy = (new \CTaskItem($taskId, 1))->duplicate();
$first = is_array($copy) ? reset($copy) : $copy;
$copyId = is_object($first) ? (int) $first->getId() : (int) $first;
out('7. копия задачи (CTaskItem::duplicate): пункты получают новые ID; копируются ли GUID', [
    'copyId' => $copyId,
    'items' => $copyId ? snapshot($copyId) : null,
    'task_guid_original' => $taskGuid,
    'task_guid_copy' => $copyId ? task_uf($copyId) : null,
]);
out('taskId', $taskId);
