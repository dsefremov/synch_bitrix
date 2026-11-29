<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Bitrix\Tasks;

use Bitrix\Main\ORM\Event;
use Dsefremov\Tasksync\Bitrix\ActingUser;
use Dsefremov\Tasksync\Bitrix\ServiceFactory;
use Dsefremov\Tasksync\Entity\Checklist\ChecklistHandler;
use Dsefremov\Tasksync\Envelope\Envelope;
use Dsefremov\Tasksync\Module;
use Dsefremov\Tasksync\Sync\SyncContext;

/**
 * Быстрый путь чек-листов (#23, ADR-001): ORM CheckList::OnAfterAdd/OnAfterUpdate — добавление,
 * переименование, отметка, порядок. Удаление события не даёт — его находит сверка (TaskEvents, ночная).
 */
final class ChecklistEvents
{
    public const ORM_ADD = '\Bitrix\Tasks\Internals\Task\CheckList::OnAfterAdd';
    public const ORM_UPDATE = '\Bitrix\Tasks\Internals\Task\CheckList::OnAfterUpdate';

    public static function onAfterAdd(Event $event): void
    {
        self::record($event);
    }

    public static function onAfterUpdate(Event $event): void
    {
        self::record($event);
    }

    private static function record(Event $event): void
    {
        if (SyncContext::isApplying()) {
            return;
        }
        $p = $event->getParameter('id');
        $id = (int) (\is_array($p) ? ($p['ID'] ?? 0) : $p);
        if ($id <= 0) {
            return;
        }
        try {
            $f = ServiceFactory::get();
            if ($f->node->handlers->has(ChecklistHandler::TYPE)) {
                $f->recorder->onLocalChange(ChecklistHandler::TYPE, $id, Envelope::OP_UPSERT, ActingUser::current());
            }
        } catch (\Throwable $e) {
            AddMessage2Log(sprintf('[tasksync] пункт чек-листа %d: %s', $id, $e->getMessage()), Module::ID);
        }
    }
}
