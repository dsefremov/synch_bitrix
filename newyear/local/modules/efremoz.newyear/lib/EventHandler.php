<?php

declare(strict_types=1);

namespace Efremoz\Newyear;

use Bitrix\Main\Application;
use Bitrix\Main\Context;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Page\Asset;

/**
 * Подключает JS и CSS «Новогоднего настроения» на страницах публичной части портала.
 * Не подключается: в админке (/bitrix/admin, ADMIN_SECTION), в AJAX-запросах, в REST (/rest/, /bitrix/services/),
 * в служебных скриптах (/bitrix/tools/, /bitrix/components/), для неавторизованных.
 */
final class EventHandler
{
    public const MODULE_ID = 'efremoz.newyear';

    /** Окно показа эффектов (дата браузера пользователя): с 1 декабря по 15 января включительно. */
    public const SEASON_START_MONTH = 12;
    public const SEASON_START_DAY = 1;
    public const SEASON_END_MONTH = 1;
    public const SEASON_END_DAY = 15;

    /** Число снежинок на площади 1440×900: десктоп и мобильный (ширина < 768 или pointer: coarse). */
    public const SNOW_COUNT_DESKTOP = 90;
    public const SNOW_COUNT_MOBILE = 25;

    public const MOBILE_MAX_WIDTH = 767;

    public static function onProlog(): void
    {
        try {
            if (!self::shouldInclude()) {
                return;
            }
            $root = rtrim((string) ($_SERVER['DOCUMENT_ROOT'] ?? ''), '/');
            $base = '/local/js/' . self::MODULE_ID;
            $css = $base . '/newyear.css';
            $js = $base . '/newyear.js';
            if (!is_file($root . $js) || !is_file($root . $css)) {
                return;
            }

            $config = [
                'season' => [
                    'startMonth' => self::SEASON_START_MONTH,
                    'startDay' => self::SEASON_START_DAY,
                    'endMonth' => self::SEASON_END_MONTH,
                    'endDay' => self::SEASON_END_DAY,
                ],
                'snowDesktop' => self::SNOW_COUNT_DESKTOP,
                'snowMobile' => self::SNOW_COUNT_MOBILE,
                'mobileMaxWidth' => self::MOBILE_MAX_WIDTH,
                'storageKey' => 'efremoz.newyear.enabled',
            ];

            $asset = Asset::getInstance();
            $asset->addCss($css . '?v=' . self::mtime($root . $css));
            $asset->addString(
                '<script data-skip-moving="true">window.EFREMOZ_NEWYEAR=' . json_encode($config, JSON_UNESCAPED_SLASHES) . ';</script>',
                true,
                \Bitrix\Main\Page\AssetLocation::AFTER_JS
            );
            $asset->addJs($js . '?v=' . self::mtime($root . $js));
        } catch (\Throwable $e) {
            // Эффекты — украшение: любая ошибка не должна ломать страницу портала.
        }
    }

    private static function mtime(string $file): string
    {
        return is_file($file) ? (string) filemtime($file) : '1';
    }

    private static function shouldInclude(): bool
    {
        if (defined('ADMIN_SECTION') && ADMIN_SECTION === true) {
            return false;
        }
        if (defined('BX_PUBLIC_MODE') && BX_PUBLIC_MODE == 1) {
            return false;
        }
        if (defined('STOP_STATISTICS') && PHP_SAPI === 'cli') {
            return false;
        }
        $request = Context::getCurrent()->getRequest();
        if ($request->isAjaxRequest() || $request->get('AJAX_CALL') === 'Y' || $request->getPost('AJAX_CALL') === 'Y') {
            return false;
        }
        if (!empty($_SERVER['HTTP_BX_AJAX']) || strtolower((string) ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest') {
            return false;
        }
        $path = (string) Application::getInstance()->getContext()->getRequest()->getRequestedPageDirectory() . '/';
        $script = (string) ($_SERVER['SCRIPT_NAME'] ?? '');
        $uri = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
        foreach ([$script, $uri, $path] as $p) {
            if (preg_match('#^/(bitrix/(admin|services|tools|components|gadgets)|rest|api)(/|$)#', $p)) {
                return false;
            }
        }
        $user = CurrentUser::get();
        if (!$user || !$user->getId()) {
            return false;
        }

        return true;
    }
}
