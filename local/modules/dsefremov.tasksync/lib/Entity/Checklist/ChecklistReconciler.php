<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Entity\Checklist;

use Dsefremov\Tasksync\Entity\Task\TaskHandler;
use Dsefremov\Tasksync\Envelope\Envelope;
use Dsefremov\Tasksync\State\SqlOwnerStore;
use Dsefremov\Tasksync\Sync\ChangeRecorder;
use Dsefremov\Tasksync\Sync\Node;

/**
 * Сверка чек-листов задачи (ADR-001): по Task::OnAfterUpdate с ACTIVITY_DATE и ночью. Текущие пункты —
 * в outbox (неизменённые отсекает проверка эха), известные здесь, но пропавшие из таблицы — удалены.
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
        foreach ($current as $id) {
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
}
