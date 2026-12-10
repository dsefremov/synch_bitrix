<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Bitrix\Tasks;

use Dsefremov\Tasksync\Bitrix\ActingUser;
use Dsefremov\Tasksync\Bitrix\ServiceFactory;
use Dsefremov\Tasksync\Entity\Group\GroupHandler;
use Dsefremov\Tasksync\Envelope\Envelope;
use Dsefremov\Tasksync\Module;
use Dsefremov\Tasksync\Sync\SyncContext;

/**
 * Рабочие группы (ADR-033): правка группы (название, описание, видимость, открытость, владелец) и состав участников.
 * Записываются только группы, уже известные модулю (в них есть синхронизируемые задачи), — прочие группы портала
 * пиру не уходят.
 */
final class GroupEvents
{
    /** @param array<string, mixed> $fields */
    public static function onGroupUpdate(mixed $id, mixed &$fields = [], mixed $changed = []): void
    {
        self::record((int) $id);
    }

    /** @param array<string, mixed> $fields */
    public static function onUserToGroupAdd(mixed $id, mixed $fields = []): void
    {
        self::record(self::groupOf($id, $fields));
    }

    /** @param array<string, mixed> $fields */
    public static function onUserToGroupUpdate(mixed $id, mixed $fields = [], mixed $old = []): void
    {
        $group = \is_array($old) ? (int) ($old['GROUP_ID'] ?? 0) : 0;
        self::record($group > 0 ? $group : self::groupOf($id, $fields));
    }

    /**
     * Событие приходит до удаления связи (socialnetwork 26.x): снимок — в конце хита, когда связи уже нет.
     *
     * @param array<string, mixed> $relation
     */
    public static function onUserToGroupDelete(mixed $id, mixed $relation = []): void
    {
        $group = \is_array($relation) ? (int) ($relation['GROUP_ID'] ?? 0) : 0;
        if ($group <= 0 || SyncContext::isApplying()) {
            return;
        }
        $user = ActingUser::current();
        \Bitrix\Main\Application::getInstance()->addBackgroundJob(static function () use ($group, $user): void {
            self::record($group, $user);
        });
    }

    private static function groupOf(mixed $relationId, mixed $fields): int
    {
        if (\is_array($fields) && (int) ($fields['GROUP_ID'] ?? 0) > 0) {
            return (int) $fields['GROUP_ID'];
        }
        $row = \Bitrix\Socialnetwork\UserToGroupTable::getList(['select' => ['GROUP_ID'], 'filter' => ['=ID' => (int) $relationId]])->fetch();

        return (int) ($row['GROUP_ID'] ?? 0);
    }

    private static function record(int $group, ?int $user = null): void
    {
        if ($group <= 0 || SyncContext::isApplying()) {
            return;
        }
        try {
            $f = ServiceFactory::get();
            if ($f->node->registry->findByLocal(GroupHandler::TYPE, $group) !== null) {
                $f->recorder->onLocalChange(GroupHandler::TYPE, $group, Envelope::OP_UPSERT, $user ?? ActingUser::current());
            }
        } catch (\Throwable $e) {
            AddMessage2Log(sprintf('[tasksync] группа %d: %s', $group, $e->getMessage()), Module::ID);
        }
    }
}
