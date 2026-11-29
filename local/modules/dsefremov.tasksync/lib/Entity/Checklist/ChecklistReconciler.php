<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Entity\Checklist;

use Dsefremov\Tasksync\Conflict\FieldVersion;
use Dsefremov\Tasksync\Entity\Task\TaskHandler;
use Dsefremov\Tasksync\Envelope\Envelope;
use Dsefremov\Tasksync\State\SqlOwnerStore;
use Dsefremov\Tasksync\Sync\ChangeRecorder;
use Dsefremov\Tasksync\Sync\Node;

/**
 * Сверка чек-листов задачи (ADR-001): по Task::OnAfterUpdate с ACTIVITY_DATE и ночью. Текущие пункты —
 * в outbox (неизменённые отсекает проверка эха), известные здесь, но пропавшие из таблицы — удалены.
 * Пункт, у которого сменился родитель (перенос в другой чек-лист), — сигнал checklist_parent_changed:
 * v1 перенос не синхронизирует, расхождение структуры видно администратору (README «Ограничения v1»).
 */
final class ChecklistReconciler
{
    public function __construct(
        private readonly Node $node,
        private readonly ChangeRecorder $recorder,
        private readonly ChecklistGateway $items,
        private readonly SqlOwnerStore $owners,
    ) {}

    /** @return array{recorded: int, deleted: int} */
    public function reconcile(int $taskId, ?int $actorId = null): array
    {
        $task = $this->node->registry->findByLocal(TaskHandler::TYPE, $taskId);
        if ($task === null || $task->isDeleted()) {
            return ['recorded' => 0, 'deleted' => 0]; // удалённая задача уносит пункты с собой (корзина)
        }
        $recorded = 0;
        $current = $this->items->items($taskId);
        $handler = $this->node->handlers->has(ChecklistHandler::TYPE) ? $this->node->handlers->get(ChecklistHandler::TYPE) : null;
        foreach ($current as $id) {
            if ($handler instanceof ChecklistHandler) {
                $this->detectParentChange($handler, $id);
            }
            if ($this->recorder->onLocalChange(ChecklistHandler::TYPE, $id, Envelope::OP_UPSERT, $actorId) === ChangeRecorder::RECORDED) {
                ++$recorded;
            }
        }
        $deleted = 0;
        foreach (array_diff($this->owners->children(ChecklistHandler::TYPE, $taskId), $current) as $gone) {
            if ($this->recorder->onLocalChange(ChecklistHandler::TYPE, $gone, Envelope::OP_DELETE, $actorId) === ChangeRecorder::RECORDED) {
                ++$deleted;
            }
            $this->owners->remove(ChecklistHandler::TYPE, $gone);
        }

        return ['recorded' => $recorded, 'deleted' => $deleted];
    }

    /** Родитель сейчас не тот, что был синхронизирован последним (версия поля PARENT в FIELD_STATE) */
    private function detectParentChange(ChecklistHandler $handler, int $id): void
    {
        $record = $this->node->registry->findByLocal(ChecklistHandler::TYPE, $id);
        if ($record === null || $record->isDeleted()) {
            return;
        }
        $known = $this->node->state->fields($record->guid)['PARENT'] ?? null;
        $parent = $handler->parentGuid($id);
        if ($known !== null && $known->valueHash !== FieldVersion::hash($parent)) {
            $handler->reportParentChange($id, 'последний синхронизированный', $parent, 'на этом стенде');
        }
    }
}
