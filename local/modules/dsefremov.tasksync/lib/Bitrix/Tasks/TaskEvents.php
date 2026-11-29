<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Bitrix\Tasks;

use Bitrix\Main\ORM\Event;
use Dsefremov\Tasksync\Bitrix\ActingUser;
use Dsefremov\Tasksync\Bitrix\ServiceFactory;
use Dsefremov\Tasksync\Entity\Task\TaskHandler;
use Dsefremov\Tasksync\Envelope\Envelope;
use Dsefremov\Tasksync\Module;
use Dsefremov\Tasksync\Sync\SyncContext;

/**
 * Обработчики событий модуля tasks (регистрируются в install/index.php, #21–#22). Ошибка модуля никогда
 * не ломает действие пользователя: исключения — в журнал портала.
 *
 * Восстановление из корзины не порождает OnTaskAdd/OnTaskUpdate: модуль tasks вставляет строку заново и
 * сохраняет её через ORM (прототип этапа 3, main 26.150 / tasks 25.950). Поэтому restore ловится ORM-событием
 * Task::OnAfterUpdate — только если задача в реестре помечена удалённой (ADR-011).
 */
final class TaskEvents
{
    public const ORM_UPDATE = '\Bitrix\Tasks\Internals\Task::OnAfterUpdate';

    public static function onTaskAdd(mixed $id): void
    {
        self::record((int) $id, Envelope::OP_UPSERT);
    }

    public static function onTaskUpdate(mixed $id): void
    {
        self::record((int) $id, Envelope::OP_UPSERT);
    }

    public static function onTaskDelete(mixed $id): void
    {
        self::record((int) $id, Envelope::OP_DELETE);
    }

    public static function onOrmAfterUpdate(Event $event): void
    {
        if (SyncContext::isApplying()) {
            return;
        }
        $p = $event->getParameter('id');
        $id = (int) (\is_array($p) ? ($p['ID'] ?? 0) : $p);
        $fields = $event->getParameter('fields');
        try {
            $f = ServiceFactory::get();
            if (!$f->node->handlers->has(TaskHandler::TYPE)) {
                return;
            }
            $record = $f->node->registry->findByLocal(TaskHandler::TYPE, $id);
            if ($record?->isDeleted()) {
                $f->recorder->onLocalChange(TaskHandler::TYPE, $id, Envelope::OP_RESTORE, ActingUser::current());
            } elseif ($record !== null && \is_array($fields) && \array_key_exists('ACTIVITY_DATE', $fields)) {
                // активность задачи (чек-лист, чат): удаление пункта чек-листа события не даёт — сверка (ADR-001)
                $f->checklists?->reconcile($id, ActingUser::current());
            }
        } catch (\Throwable $e) {
            AddMessage2Log('[tasksync] restore задачи ' . $id . ': ' . $e->getMessage(), Module::ID);
        }
    }

    private static function record(int $id, string $op): void
    {
        if ($id <= 0 || SyncContext::isApplying()) {
            return;
        }
        try {
            ServiceFactory::get()->recorder->onLocalChange(TaskHandler::TYPE, $id, $op, ActingUser::current()); // автор — на пире от его имени (ADR-018)
        } catch (\Throwable $e) {
            AddMessage2Log(sprintf('[tasksync] %s задачи %d: %s', $op, $id, $e->getMessage()), Module::ID);
        }
    }
}
