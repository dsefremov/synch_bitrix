<?php

declare(strict_types=1);

use Bitrix\Main\Config\Option;
use Bitrix\Main\EventManager;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\ModuleManager;
use Efremoz\Newyear\Assets;
use Efremoz\Newyear\Requirements;

// Установщик запускается до подключения модуля (include.php и автозагрузка ещё не работают).
require_once __DIR__ . '/../lib/Assets.php';
require_once __DIR__ . '/../lib/Requirements.php';

Loc::loadMessages(__FILE__);

/**
 * Модуль «Новогоднее настроение» (efremoz.newyear).
 * Установка/удаление: Настройки → Настройки продукта → Модули → «Новогоднее настроение».
 * При установке регистрируется обработчик main:OnProlog, который через \Bitrix\Main\Page\Asset
 * подключает assets/newyear.css и assets/newyear.js (копии лежат в /local/js/efremoz.newyear). Ядро и шаблоны не меняются.
 * Настройки (период, стиль по умолчанию, активность): options.php; при удалении модуля удаляются.
 * Модуль работает и из /bitrix/modules (установка из Маркета), и из /local/modules (ручная установка): публичные копии
 * ассетов всегда берутся из каталога assets рядом с этим установщиком и кладутся в Assets::PUBLIC_DIR.
 * Требования: PHP 8.2+, main 22.100.0+ (Requirements). SQL и собственных таблиц нет, СУБД значения не имеет.
 */
class efremoz_newyear extends CModule
{
    public $MODULE_ID = 'efremoz.newyear';
    public $MODULE_VERSION;
    public $MODULE_VERSION_DATE;
    public $MODULE_NAME;
    public $MODULE_DESCRIPTION;
    public $PARTNER_NAME;
    public $PARTNER_URI;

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
        // Маркет проверяет, что PARTNER_NAME и PARTNER_URI присваиваются в конструкторе (двойные кавычки, как в типовых модулях).
        $this->PARTNER_NAME = "efremoz";
        $this->PARTNER_URI = "https://efremoz.com";
    }

    public function DoInstall(): bool
    {
        global $APPLICATION;

        $unmet = Requirements::unmet(PHP_VERSION_ID, (string) ModuleManager::getVersion('main'));
        if ($unmet !== []) {
            $messages = [];
            foreach ($unmet as $code) {
                $messages[] = (string) Loc::getMessage('EFREMOZ_NEWYEAR_INSTALL_ERR_' . $code);
            }
            $APPLICATION->ThrowException(implode(' ', $messages));

            return false;
        }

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
     * Штатный nginx Битрикс24 закрывает /local/modules/ и /bitrix/modules/ от прямого доступа,
     * поэтому JS и CSS копируются в Assets::PUBLIC_DIR (/local/js/efremoz.newyear/, вне ядра /bitrix).
     * Источник копии — assets рядом с установщиком, где бы ни лежал модуль.
     */
    public function InstallFiles(): bool
    {
        CopyDirFiles(__DIR__ . '/../assets', $_SERVER['DOCUMENT_ROOT'] . Assets::PUBLIC_DIR, true, true);

        return true;
    }

    public function UnInstallFiles(): bool
    {
        DeleteDirFilesEx(Assets::PUBLIC_DIR);
        // каталоги /local/js и /local, если их создали мы и они остались пустыми, не оставляем (rmdir не трогает непустые)
        $root = rtrim((string) $_SERVER['DOCUMENT_ROOT'], '/');
        foreach (['/local/js', '/local'] as $dir) {
            if (is_dir($root . $dir) && count((array) scandir($root . $dir)) === 2) {
                @rmdir($root . $dir);
            }
        }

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
