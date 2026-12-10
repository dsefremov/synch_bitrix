<?php

declare(strict_types=1);

use Bitrix\Main\Config\Option;
use Bitrix\Main\EventManager;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\ModuleManager;

Loc::loadMessages(__FILE__);

/**
 * Модуль «Новогоднее настроение» (efremoz.newyear).
 * Установка/удаление: Настройки → Настройки продукта → Модули → «Новогоднее настроение».
 * При установке регистрируется обработчик main:OnProlog, который через \Bitrix\Main\Page\Asset
 * подключает assets/newyear.css и assets/newyear.js (копии лежат в /local/js/efremoz.newyear). Ядро и шаблоны не меняются.
 * Настройки (период, стиль по умолчанию, активность): options.php; при удалении модуля удаляются.
 */
class efremoz_newyear extends CModule
{
    public $MODULE_ID = 'efremoz.newyear';
    public $MODULE_VERSION;
    public $MODULE_VERSION_DATE;
    public $MODULE_NAME;
    public $MODULE_DESCRIPTION;
    public $PARTNER_NAME = 'efremoz';
    public $PARTNER_URI = '';

    private const HANDLERS = [
        ['main', 'OnProlog', 'Efremoz\\Newyear\\EventHandler', 'onProlog'],
    ];

    public function __construct()
    {
        $arModuleVersion = [];
        include __DIR__ . '/version.php';
        $this->MODULE_VERSION = $arModuleVersion['VERSION'];
        $this->MODULE_VERSION_DATE = $arModuleVersion['VERSION_DATE'];
        $this->MODULE_NAME = Loc::getMessage('EFREMOZ_NEWYEAR_MODULE_NAME');
        $this->MODULE_DESCRIPTION = Loc::getMessage('EFREMOZ_NEWYEAR_MODULE_DESCRIPTION');
    }

    public function DoInstall(): bool
    {
        ModuleManager::registerModule($this->MODULE_ID);
        $this->InstallEvents();
        $this->InstallFiles();

        return true;
    }

    public function DoUninstall(): bool
    {
        $this->UnInstallEvents();
        $this->UnInstallFiles();
        $this->UnInstallOptions();
        ModuleManager::unRegisterModule($this->MODULE_ID);

        return true;
    }

    /**
     * Штатный nginx Битрикс24 закрывает /local/modules/ от прямого доступа (location internal),
     * поэтому JS и CSS копируются в /local/js/efremoz.newyear/ (вне ядра /bitrix).
     */
    public const PUBLIC_ASSETS_DIR = '/local/js/efremoz.newyear';

    public function InstallFiles(): bool
    {
        CopyDirFiles(__DIR__ . '/../assets', $_SERVER['DOCUMENT_ROOT'] . self::PUBLIC_ASSETS_DIR, true, true);

        return true;
    }

    public function UnInstallFiles(): bool
    {
        DeleteDirFilesEx(self::PUBLIC_ASSETS_DIR);

        return true;
    }

    /** Настройки модуля (b_option) удаляются вместе с модулем. */
    public function UnInstallOptions(): bool
    {
        Option::delete($this->MODULE_ID);

        return true;
    }

    public function InstallEvents(): bool
    {
        $em = EventManager::getInstance();
        foreach (self::HANDLERS as [$from, $event, $class, $method]) {
            // сначала снять, чтобы повторная установка не плодила дубли
            $em->unRegisterEventHandler($from, $event, $this->MODULE_ID, $class, $method);
            $em->registerEventHandlerCompatible($from, $event, $this->MODULE_ID, $class, $method);
        }

        return true;
    }

    public function UnInstallEvents(): bool
    {
        $em = EventManager::getInstance();
        foreach (self::HANDLERS as [$from, $event, $class, $method]) {
            $em->unRegisterEventHandler($from, $event, $this->MODULE_ID, $class, $method);
        }

        return true;
    }
}
