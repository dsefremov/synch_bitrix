<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Entity\Checklist;

use Dsefremov\Tasksync\Entity\Task\TaskHandler;
use Dsefremov\Tasksync\Sync\Node;

/**
 * Ядро tasks 26.1100: новая карточка сохраняет чек-лист целиком (CheckListService::save), удалённый пункт не даёт ни
 * события пункта, ни смены ACTIVITY_DATE задачи (ADR-031). Каждое такое сохранение увеличивает ревизию чек-листа
 * задачи (b_tasks_checklist_revision). Воркер на каждом проходе сравнивает ревизии с запомненными (курсоры
 * checklist_rev:<ID задачи>) и для изменившихся запускает ту же сверку, что и по ACTIVITY_DATE. Задача без
 * запомненной ревизии сверяется один раз (лишнее отсекает проверка эха). Задачи вне синхронизации пропускаются.
 */
final class ChecklistRevisionWatch
{
    public const CURSOR_PREFIX = 'checklist_rev:';

    /** @param \Closure(): array<int, int> $revisions ID задачи => ревизия чек-листа */
    public function __construct(
        private readonly Node $node,
        private readonly ChecklistReconciler $reconciler,
        private readonly \Closure $revisions,
    ) {}

    /** @return int сколько задач сверено */
    public function tick(): int
    {
        $known = $this->node->cursors->withPrefix(self::CURSOR_PREFIX);
        $reconciled = 0;
        foreach (($this->revisions)() as $taskId => $revision) {
            $taskId = (int) $taskId;
            $revision = (int) $revision;
            if (\array_key_exists($taskId, $known) && $known[$taskId] === $revision) {
                continue;
            }
            $task = $this->node->registry->findByLocal(TaskHandler::TYPE, $taskId);
            if ($task === null || $task->isDeleted()) {
                continue;
            }
            $this->reconciler->reconcile($taskId);
            $this->node->cursors->set(self::CURSOR_PREFIX . $taskId, $revision);
            ++$reconciled;
        }

        return $reconciled;
    }
}
