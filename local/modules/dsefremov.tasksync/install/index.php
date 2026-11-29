<?php

declare(strict_types=1);

use Bitrix\Main\Application;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\ModuleManager;

Loc::loadMessages(__FILE__);

/**
 * Штатный установщик модуля синхронизации задач (ARCH.md v0.2, вариант A + сверка).
 * Ставится/снимается в «Marketplace → Установленные решения» или из PHP: (new dsefremov_tasksync())->DoInstall().
 */
class dsefremov_tasksync extends CModule
{
    public $MODULE_ID = 'dsefremov.tasksync';
    public $MODULE_VERSION;
    public $MODULE_VERSION_DATE;
    public $MODULE_NAME;
    public $MODULE_DESCRIPTION;
    public $PARTNER_NAME;
    public $PARTNER_URI;
    public $MODULE_GROUP_RIGHTS = 'Y';

    public function __construct()
    {
        $arModuleVersion = [];
        include __DIR__ . '/version.php';
        $this->MODULE_VERSION = $arModuleVersion['VERSION'];
        $this->MODULE_VERSION_DATE = $arModuleVersion['VERSION_DATE'];
        $this->MODULE_NAME = Loc::getMessage('DSEFREMOV_TASKSYNC_MODULE_NAME');
        $this->MODULE_DESCRIPTION = Loc::getMessage('DSEFREMOV_TASKSYNC_MODULE_DESCRIPTION');
        $this->PARTNER_NAME = 'dsefremov';
        $this->PARTNER_URI = 'https://github.com/dsefremov/synch_bitrix';
    }

    public function DoInstall(): bool
    {
        global $APPLICATION;
        if (!CheckVersion(ModuleManager::getVersion('main'), '26.100.0')) {
            $APPLICATION->ThrowException(Loc::getMessage('DSEFREMOV_TASKSYNC_MAIN_VERSION_ERROR'));

            return false;
        }
        if (!$this->InstallDB()) {
            return false;
        }
        ModuleManager::registerModule($this->MODULE_ID);
        $this->InstallEvents();
        // воркер синхронизации раз в минуту (агенты стенда выполняет cron); вручную — cli/worker.php
        CAgent::AddAgent('\\Dsefremov\\Tasksync\\Bitrix\\Agent::run();', $this->MODULE_ID, 'N', 60);
        // push-сервер обязателен (файлы в чатах задач): нет — предупреждение в админке, установка не блокируется
        \Bitrix\Main\Loader::includeModule($this->MODULE_ID);
        \Dsefremov\Tasksync\Bitrix\PushServer::notifyIfMissing($this->MODULE_ID, (string) Loc::getMessage('DSEFREMOV_TASKSYNC_PUSH_REQUIRED'));

        return true;
    }

    public function DoUninstall(): bool
    {
        CAgent::RemoveModuleAgents($this->MODULE_ID);
        CAdminNotify::DeleteByTag('dsefremov_tasksync_push_server');
        $this->UnInstallEvents();
        $this->UnInstallDB();
        ModuleManager::unRegisterModule($this->MODULE_ID);

        return true;
    }

    public function InstallDB(): bool
    {
        global $APPLICATION;
        $connection = Application::getConnection();
        $errors = $connection->executeSqlBatch(file_get_contents(__DIR__ . '/db/mysql/install.sql'));
        if (!empty($errors)) {
            $APPLICATION->ThrowException(implode('<br>', $errors));

            return false;
        }

        return true;
    }

    public function UnInstallDB(): bool
    {
        // TODO(админка): выбор «сохранить таблицы» — реестр GUID нельзя терять случайно (в #13–#19 не входит).
        Application::getConnection()->executeSqlBatch(file_get_contents(__DIR__ . '/db/mysql/uninstall.sql'));

        return true;
    }

    /** Обработчики модуля tasks (#21–#22); подписки im/disk добавят этапы чата и файлов */
    /** [модуль, событие, класс-обработчик, метод] */
    public const EVENTS = [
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
        // склеенная версия (тот же автор в течение 5 минут) приходит без onAfterAddVersion — ORM-событие файла
        ['disk', '\\Bitrix\\Disk\\Internals\\File::OnAfterUpdate', \Dsefremov\Tasksync\Bitrix\Disk\DiskEvents::class, 'onFileUpdate'],
        // вложение задачи сохраняется после OnTaskUpdate
        ['disk', '\\Bitrix\\Disk\\Internals\\AttachedObject::OnAfterAdd', \Dsefremov\Tasksync\Bitrix\Disk\DiskEvents::class, 'onAttachedObjectAdd'],
        ['disk', '\\Bitrix\\Disk\\Internals\\AttachedObject::OnDelete', \Dsefremov\Tasksync\Bitrix\Disk\DiskEvents::class, 'onAttachedObjectDelete'],
        ['disk', '\\Bitrix\\Disk\\Internals\\AttachedObject::OnAfterDelete', \Dsefremov\Tasksync\Bitrix\Disk\DiskEvents::class, 'onAttachedObjectAfterDelete'],
        // новый пользователь — пир перепроверит ожидающие записи (ADR-019)
        ['main', 'OnAfterUserAdd', \Dsefremov\Tasksync\Bitrix\Tasks\UserEvents::class, 'onAfterUserAdd'],
    ];

    public function InstallEvents(): bool
    {
        $em = \Bitrix\Main\EventManager::getInstance();
        foreach (self::EVENTS as [$module, $event, $class, $method]) {
            $em->registerEventHandler($module, $event, $this->MODULE_ID, $class, $method);
        }

        return true;
    }

    public function UnInstallEvents(): bool
    {
        // Снимаем все обработчики, которые модуль мог зарегистрировать (b_module_to_module).
        $connection = Application::getConnection();
        $connection->queryExecute(
            'DELETE FROM b_module_to_module WHERE TO_MODULE_ID = \'' . $connection->getSqlHelper()->forSql($this->MODULE_ID) . '\''
        );

        return true;
    }
}
