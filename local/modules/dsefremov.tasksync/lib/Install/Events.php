<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Install;

/**
 * Подписки модуля на события портала. Установщик и миграции (ADR-023) приводят b_module_to_module ровно к этому
 * списку: недостающее регистрируется, лишние обработчики модуля снимаются.
 */
final class Events
{
    /** @var list<array{0: string, 1: string, 2: string, 3: string}> [модуль, событие, класс-обработчик, метод] */
    public const LIST = [
        ['tasks', 'OnTaskAdd', \Dsefremov\Tasksync\Bitrix\Tasks\TaskEvents::class, 'onTaskAdd'],
        ['tasks', 'OnTaskUpdate', \Dsefremov\Tasksync\Bitrix\Tasks\TaskEvents::class, 'onTaskUpdate'],
        ['tasks', 'OnTaskDelete', \Dsefremov\Tasksync\Bitrix\Tasks\TaskEvents::class, 'onTaskDelete'],
        // восстановление из корзины и активность (чек-листы, чат) приходят только ORM-событием (см. TaskEvents)
        ['tasks', '\\Bitrix\\Tasks\\Internals\\Task::OnAfterUpdate', \Dsefremov\Tasksync\Bitrix\Tasks\TaskEvents::class, 'onOrmAfterUpdate'],
        // чек-листы (#23): быстрый путь; удаления — сверкой по ACTIVITY_DATE (TaskEvents) и ночью
        ['tasks', '\\Bitrix\\Tasks\\Internals\\Task\\CheckList::OnAfterAdd', \Dsefremov\Tasksync\Bitrix\Tasks\ChecklistEvents::class, 'onAfterAdd'],
        ['tasks', '\\Bitrix\\Tasks\\Internals\\Task\\CheckList::OnAfterUpdate', \Dsefremov\Tasksync\Bitrix\Tasks\ChecklistEvents::class, 'onAfterUpdate'],
        // чат задачи (#24, ADR-006/007)
        ['im', 'OnAfterMessagesAdd', \Dsefremov\Tasksync\Bitrix\Im\ChatEvents::class, 'onAfterMessagesAdd'],
        ['im', 'OnAfterMessagesUpdate', \Dsefremov\Tasksync\Bitrix\Im\ChatEvents::class, 'onAfterMessagesUpdate'],
        ['im', 'OnAfterMessagesDelete', \Dsefremov\Tasksync\Bitrix\Im\ChatEvents::class, 'onAfterMessagesDelete'],
        // файлы (#25): новая версия и переименование синхронизируемого файла
        ['disk', 'onAfterAddVersion', \Dsefremov\Tasksync\Bitrix\Disk\DiskEvents::class, 'onAfterAddVersion'],
        ['disk', 'onAfterRenameObject', \Dsefremov\Tasksync\Bitrix\Disk\DiskEvents::class, 'onAfterRenameObject'],
        // ADR-032: файл вложения в корзину и обратно
        ['disk', 'onAfterMarkDeletedObject', \Dsefremov\Tasksync\Bitrix\Disk\DiskEvents::class, 'onObjectTrashed'],
        ['disk', 'onAfterRestoreObject', \Dsefremov\Tasksync\Bitrix\Disk\DiskEvents::class, 'onObjectTrashed'],
        // склеенная версия (тот же автор в течение 5 минут) приходит без onAfterAddVersion — ORM-событие файла
        ['disk', '\\Bitrix\\Disk\\Internals\\File::OnAfterUpdate', \Dsefremov\Tasksync\Bitrix\Disk\DiskEvents::class, 'onFileUpdate'],
        // вложение задачи сохраняется после OnTaskUpdate
        ['disk', '\\Bitrix\\Disk\\Internals\\AttachedObject::OnAfterAdd', \Dsefremov\Tasksync\Bitrix\Disk\DiskEvents::class, 'onAttachedObjectAdd'],
        ['disk', '\\Bitrix\\Disk\\Internals\\AttachedObject::OnDelete', \Dsefremov\Tasksync\Bitrix\Disk\DiskEvents::class, 'onAttachedObjectDelete'],
        ['disk', '\\Bitrix\\Disk\\Internals\\AttachedObject::OnAfterDelete', \Dsefremov\Tasksync\Bitrix\Disk\DiskEvents::class, 'onAttachedObjectAfterDelete'],
        // рабочие группы (ADR-033): поля и участники групп, известных модулю
        ['socialnetwork', 'OnSocNetGroupUpdate', \Dsefremov\Tasksync\Bitrix\Tasks\GroupEvents::class, 'onGroupUpdate'],
        ['socialnetwork', 'OnSocNetUserToGroupAdd', \Dsefremov\Tasksync\Bitrix\Tasks\GroupEvents::class, 'onUserToGroupAdd'],
        ['socialnetwork', 'OnSocNetUserToGroupUpdate', \Dsefremov\Tasksync\Bitrix\Tasks\GroupEvents::class, 'onUserToGroupUpdate'],
        ['socialnetwork', 'OnSocNetUserToGroupDelete', \Dsefremov\Tasksync\Bitrix\Tasks\GroupEvents::class, 'onUserToGroupDelete'],
        // новый пользователь — пир перепроверит ожидающие записи (ADR-019)
        ['main', 'OnAfterUserAdd', \Dsefremov\Tasksync\Bitrix\Tasks\UserEvents::class, 'onAfterUserAdd'],
    ];
}
