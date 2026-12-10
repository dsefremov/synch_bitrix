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
        // подписки, агент воркера и номер схемы — те же миграции, что при обновлении (ADR-023)
        \Bitrix\Main\Loader::includeModule($this->MODULE_ID);
        $this->InstallEvents();
        // push-сервер обязателен (файлы в чатах задач): нет — предупреждение в админке, установка не блокируется
        \Dsefremov\Tasksync\Bitrix\PushServer::notifyIfMissing($this->MODULE_ID, (string) Loc::getMessage('DSEFREMOV_TASKSYNC_PUSH_REQUIRED'));

        return true;
    }

    public function DoUninstall(): bool
    {
        CAgent::RemoveModuleAgents($this->MODULE_ID);
        CAdminNotify::DeleteByTag('dsefremov_tasksync_push_server');
        CAdminNotify::DeleteByModule($this->MODULE_ID);
        $this->UnInstallFiles();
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
        // Удаление модуля стирает реестр GUID; обновление версии — только миграциями (ADR-023), без переустановки.
        Application::getConnection()->executeSqlBatch(file_get_contents(__DIR__ . '/db/mysql/uninstall.sql'));
        // метка эпохи вне БД (#29): со старой меткой новая установка выглядела бы восстановлением из бэкапа
        $marker = trim((string) \Bitrix\Main\Config\Option::get($this->MODULE_ID, 'epoch_marker_path', ''));
        $marker = $marker !== '' ? $marker : rtrim((string) ($_SERVER['DOCUMENT_ROOT'] ?? ''), '/') . '/upload/' . $this->MODULE_ID . '/epoch.json';
        if (is_file($marker)) {
            @unlink($marker);
        }

        return true;
    }

    /** Подписки модуля: список — Install\Events::LIST (его же сверяют миграции, ADR-023) */

    /** Обновление модуля — не переустановка: cli/migrate.php или воркер догоняют схему сами (ADR-023) */
    public function InstallEvents(): bool
    {
        \Dsefremov\Tasksync\Bitrix\Install\PortalMigration::run();

        return true;
    }

    /** Страницы админки (#31, #32): файлы-подключения в /bitrix/admin; их же ставит миграция (PortalMigration) */
    public function InstallFiles(): bool
    {
        // без автозагрузки модуля (удаление из CLI или до includeModule) — класс подключается напрямую
        require_once dirname(__DIR__) . '/lib/Bitrix/Admin/AdminFiles.php';
        \Dsefremov\Tasksync\Bitrix\Admin\AdminFiles::install((string) $_SERVER['DOCUMENT_ROOT'], (string) getLocalPath('modules/' . $this->MODULE_ID));

        return true;
    }

    public function UnInstallFiles(): bool
    {
        // без автозагрузки модуля (удаление из CLI или до includeModule) — класс подключается напрямую
        require_once dirname(__DIR__) . '/lib/Bitrix/Admin/AdminFiles.php';
        \Dsefremov\Tasksync\Bitrix\Admin\AdminFiles::uninstall((string) $_SERVER['DOCUMENT_ROOT']);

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
