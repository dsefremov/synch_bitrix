<?php

declare(strict_types=1);

namespace Efremoz\Newyear;

use Bitrix\Main\Application;
use Bitrix\Main\Context;
use Bitrix\Main\Engine\CurrentUser;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Page\Asset;

Loc::loadMessages(__FILE__);

/**
 * Подключает JS и CSS «Новогоднего настроения» на страницах публичной части портала.
 * Не подключается: если модуль выключен в настройках или сейчас вне периода показа (по часовому поясу портала);
 * в админке (/bitrix/admin, ADMIN_SECTION), в AJAX-запросах, в REST (/rest/, /bitrix/services/),
 * в служебных скриптах (/bitrix/tools/, /bitrix/components/), для неавторизованных.
 */
final class EventHandler
{
    public const MODULE_ID = 'efremoz.newyear';

    /** Бюджет частиц на одном canvas: потолок на десктопе и на мобильном (ширина ≤ 767 px или pointer: coarse). */
    public const PARTICLES_DESKTOP = 100;
    public const PARTICLES_MOBILE = 20;

    public const MOBILE_MAX_WIDTH = 767;

    public static function onProlog(): void
    {
        try {
            if (!self::shouldInclude() || !Settings::isShowing()) {
                return;
            }
            $root = rtrim((string) ($_SERVER['DOCUMENT_ROOT'] ?? ''), '/');
            $base = Assets::PUBLIC_DIR; // публичная копия не зависит от того, где лежит модуль (/bitrix/modules или /local/modules)
            $css = $base . '/newyear.css';
            $js = $base . '/newyear.js';
            if (!is_file($root . $js) || !is_file($root . $css)) {
                return;
            }

            // В браузер уходит только то, что нужно JS: стиль по умолчанию, момент окончания периода и тексты.
            // Решение «показывать или нет» принято здесь, на сервере, по часам портала.
            $settings = Settings::get();
            $now = Settings::now();
            $end = Period::nextEnd($settings['to'], $now);
            $config = [
                'defaultStyle' => $settings['style'],
                'defaultEnabled' => $settings['snowDefault'] === 'Y',
                'defaultGarland' => $settings['garlandDefault'] === 'Y',
                'showButton' => $settings['showButton'] === 'Y',
                'expiresAt' => $end !== null ? $end->getTimestamp() * 1000 : 0,
                'particlesDesktop' => self::PARTICLES_DESKTOP,
                'particlesMobile' => self::PARTICLES_MOBILE,
                'mobileMaxWidth' => self::MOBILE_MAX_WIDTH,
                'storageKey' => 'efremoz.newyear.enabled',
                'styleKey' => 'efremoz.newyear.style',
                'garlandKey' => 'efremoz.newyear.garland',
                'messages' => self::messages(),
            ];

            $asset = Asset::getInstance();
            $asset->addCss($css . '?v=' . self::mtime($root . $css));
            $asset->addString(
                '<script data-skip-moving="true">window.EFREMOZ_NEWYEAR=' . json_encode($config, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . ';</script>',
                true,
                \Bitrix\Main\Page\AssetLocation::AFTER_CSS // строго до любых JS-файлов, иначе newyear.js не увидит настройки
            );
            $asset->addJs($js . '?v=' . self::mtime($root . $js));
        } catch (\Throwable $e) {
            // Эффекты — украшение: любая ошибка не должна ломать страницу портала.
        }
    }

    /** @return array<string,mixed> тексты интерфейса для JS (lang/ru/lib/EventHandler.php и Settings.php) */
    private static function messages(): array
    {
        $keys = ['TITLE', 'HINT', 'DEFAULT', 'TIP', 'TOGGLE_ON', 'TOGGLE_OFF', 'MENU', 'SNOW', 'GARLAND'];
        $m = [];
        foreach ($keys as $k) {
            $m[strtolower($k)] = (string) Loc::getMessage('EFREMOZ_NEWYEAR_JS_' . $k);
        }
        $m['styles'] = Settings::styleLabels();

        return $m;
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
