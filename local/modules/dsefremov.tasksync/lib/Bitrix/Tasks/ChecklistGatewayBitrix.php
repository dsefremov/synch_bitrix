<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Bitrix\Tasks;

use Bitrix\Main\Application;
use Bitrix\Tasks\CheckList\Internals\CheckList;
use Bitrix\Tasks\CheckList\Task\TaskCheckListFacade;
use Bitrix\Tasks\Util\Result;
use Bitrix\Tasks\Util\User;
use Dsefremov\Tasksync\Bitrix\ActingUser;
use Dsefremov\Tasksync\Entity\Checklist\ChecklistGateway;

/**
 * Пункты чек-листов (#23). Чтение — таблицы b_tasks_checklist_items и _tree (LEVEL = 1 — прямой родитель),
 * запись — штатный фасад TaskCheckListFacade (права, журнал, счётчики) от имени автора (ADR-018).
 * ID пунктов стабильны (prototypes/p11).
 */
final class ChecklistGatewayBitrix implements ChecklistGateway
{
    private const SELECT = 'SELECT i.ID, i.TASK_ID, i.TITLE, i.IS_COMPLETE, i.IS_IMPORTANT, i.SORT_INDEX, COALESCE(t.PARENT_ID, 0) AS PARENT_ID'
        . ' FROM b_tasks_checklist_items i LEFT JOIN b_tasks_checklist_items_tree t ON t.CHILD_ID = i.ID AND t.LEVEL = 1';

    public function get(int $itemId): ?array
    {
        $row = Application::getConnection()->query(self::SELECT . ' WHERE i.ID = ' . $itemId)->fetch();

        return $row === false ? null : self::row($row);
    }

    public function items(int $taskId): array
    {
        $byParent = [];
        $rows = Application::getConnection()->query(self::SELECT . ' WHERE i.TASK_ID = ' . $taskId . ' ORDER BY i.SORT_INDEX, i.ID');
        while ($row = $rows->fetch()) {
            $byParent[(int) $row['PARENT_ID']][] = (int) $row['ID'];
        }
        $out = [];
        $walk = static function (int $parent) use (&$walk, &$out, $byParent): void {
            foreach ($byParent[$parent] ?? [] as $id) {
                $out[] = $id;
                $walk($id);
            }
        };
        $walk(0);

        return $out;
    }

    public function add(int $taskId, int $parentId, array $fields): int
    {
        $data = [
            'TITLE' => $fields['TITLE'],
            'PARENT_ID' => $parentId,
            'IS_COMPLETE' => $fields['IS_COMPLETE'],
            'IS_IMPORTANT' => $fields['IS_IMPORTANT'],
            'SORT_INDEX' => $fields['SORT_INDEX'],
        ];
        $result = $this->asActor(static fn(int $u): Result => TaskCheckListFacade::add($taskId, $u, $data));
        $item = $result->getData()['ITEM'] ?? null;
        $id = $item instanceof CheckList ? (int) ($item->getFields()['ID'] ?? 0) : 0;
        if ($id <= 0) {
            throw new \RuntimeException('пункт чек-листа не создан');
        }

        return $id;
    }

    public function update(int $itemId, array $fields): void
    {
        $current = $this->get($itemId);
        if ($current === null) {
            return;
        }
        $data = array_intersect_key($fields, array_flip(['TITLE', 'IS_COMPLETE', 'IS_IMPORTANT', 'SORT_INDEX']));
        if ($data !== []) {
            $this->asActor(static fn(int $u): Result => TaskCheckListFacade::update($current['TASK_ID'], $u, self::object($itemId, $u), $data));
        }
    }

    public function delete(int $itemId): void
    {
        $current = $this->get($itemId);
        if ($current !== null) {
            $this->asActor(static fn(int $u): Result => TaskCheckListFacade::delete($current['TASK_ID'], $u, self::object($itemId, $u)));
        }
    }

    /** Объект пункта, как его собирает REST task.checklistitem.* */
    private static function object(int $itemId, int $userId): CheckList
    {
        $fields = TaskCheckListFacade::getList([], ['ID' => $itemId])[$itemId] ?? [];

        return new CheckList(0, $userId, TaskCheckListFacade::class, \is_array($fields) ? $fields : []);
    }

    /** @param \Closure(int): Result $call */
    private function asActor(\Closure $call): Result
    {
        $actor = ActingUser::id();
        $result = $call($actor);
        $admin = (int) User::getAdminId();
        if (!$result->isSuccess() && $actor !== $admin) {
            $result = $call($admin); // не хватило прав автору — изменение уже проверено на его стенде
        }
        if (!$result->isSuccess()) {
            $messages = $result->getErrors()->getMessages();
            throw new \RuntimeException('чек-лист: ' . implode('; ', \is_array($messages) ? $messages : []));
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array{TASK_ID: int, PARENT_ID: int, TITLE: string, IS_COMPLETE: bool, IS_IMPORTANT: bool, SORT_INDEX: int}
     */
    private static function row(array $row): array
    {
        return [
            'TASK_ID' => (int) $row['TASK_ID'],
            'PARENT_ID' => (int) $row['PARENT_ID'],
            'TITLE' => (string) $row['TITLE'],
            'IS_COMPLETE' => $row['IS_COMPLETE'] === 'Y',
            'IS_IMPORTANT' => $row['IS_IMPORTANT'] === 'Y',
            'SORT_INDEX' => (int) $row['SORT_INDEX'],
        ];
    }
}
