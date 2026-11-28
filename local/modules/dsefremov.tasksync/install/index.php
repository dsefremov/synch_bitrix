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

        return true;
    }

    public function DoUninstall(): bool
    {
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
        // На этапе «Ядро» здесь появится выбор «сохранить таблицы» (реестр GUID нельзя терять случайно).
        Application::getConnection()->executeSqlBatch(file_get_contents(__DIR__ . '/db/mysql/uninstall.sql'));

        return true;
    }

    public function InstallEvents(): bool
    {
        // Обработчики tasks/im/disk регистрируются на этапе «Ядро» (EntityHandlerInterface, ARCH 3.10).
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
