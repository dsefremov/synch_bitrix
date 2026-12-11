<?php

declare(strict_types=1);

/**
 * Юнит-проверки настроек модуля (Settings) без ядра Битрикс: заглушки Bitrix\Main\Config\Option и Loc.
 *   php newyear/tests/settings_test.php
 */

namespace Bitrix\Main\Config {
    final class Option
    {
        /** @var array<string,array<string,string>> */
        public static array $store = [];

        public static function get(string $module, string $name, string $default = ''): string
        {
            return self::$store[$module][$name] ?? $default;
        }

        public static function set(string $module, string $name, string $value): void
        {
            self::$store[$module][$name] = $value;
        }

        public static function delete(string $module): void
        {
            unset(self::$store[$module]);
        }
    }
}

namespace Bitrix\Main\Localization {
    final class Loc
    {
        public static function loadMessages(string $file): void
        {
            include_once $file;
            // как в Битрикс: рядом подхватывается языковой файл lang/<язык>/... (в глобальную область, чтобы $MESS был виден)
            $lang = str_replace('/efremoz.newyear/lib/', '/efremoz.newyear/lang/ru/lib/', $file);
            if ($lang !== $file && is_file($lang)) {
                global $MESS;
                include_once $lang;
            }
        }

        public static function getMessage(string $code): ?string
        {
            return isset($GLOBALS['MESS'][$code]) ? (string) $GLOBALS['MESS'][$code] : null;
        }
    }
}

namespace {
    require __DIR__ . '/../local/modules/efremoz.newyear/lib/Period.php';
    require __DIR__ . '/../local/modules/efremoz.newyear/lib/Settings.php';

    use Bitrix\Main\Config\Option;
    use Efremoz\Newyear\Settings;

    $fail = 0;
    $total = 0;
    $check = static function (string $name, $actual, $expected) use (&$fail, &$total): void {
        $total++;
        if ($actual !== $expected) {
            $fail++;
            fwrite(STDERR, "FAIL {$name}: ожидалось " . var_export($expected, true) . ', получено ' . var_export($actual, true) . "\n");
        }
    };
    $M = Settings::MODULE_ID;
    $reset = static function () use ($M): void {
        Option::$store = [];
    };

    // список стилей
    $check('6 стилей', Settings::STYLES, ['simple', 'crystals', 'sparkle', 'icy', 'festive', 'balls']);
    $check('подписи стилей: только 6', array_keys(Settings::styleLabels()), Settings::STYLES);
    $check('подпись balls', Settings::styleLabels()['balls'] ?? null, 'Ёлочные шары');

    // значения по умолчанию
    $reset();
    $s = Settings::get();
    $check('по умолчанию: снег у сотрудников включён', $s['snowDefault'], 'Y');
    $check('по умолчанию: стиль simple', $s['style'], 'simple');

    // стиль по умолчанию в Option: удалённые и невалидные
    foreach (['fluffy', 'depth'] as $removed) {
        $reset();
        Option::set($M, 'default_style', $removed);
        $check("Option default_style={$removed} → simple", Settings::get()['style'], 'simple');
    }
    foreach (['bogus', '', 'SIMPLE', ' simple'] as $bad) {
        $reset();
        Option::set($M, 'default_style', $bad);
        $check('Option default_style=' . var_export($bad, true) . ' → simple', Settings::get()['style'], 'simple');
    }
    foreach (Settings::STYLES as $ok) {
        $reset();
        Option::set($M, 'default_style', $ok);
        $check("Option default_style={$ok} сохраняется", Settings::get()['style'], $ok);
    }

    // снег у сотрудников по умолчанию в Option
    foreach (['Y' => 'Y', 'N' => 'N', 'n' => 'Y', '' => 'Y', 'bogus' => 'Y', '0' => 'Y'] as $v => $exp) {
        $reset();
        Option::set($M, 'default_enabled', (string) $v);
        $check('Option default_enabled=' . var_export((string) $v, true), Settings::get()['snowDefault'], $exp);
    }

    // сохранение и проверка ввода
    $reset();
    [$v, $e] = Settings::validate(['active' => 'Y', 'from' => '01.12 00:00', 'to' => '15.01 23:59', 'style' => 'icy', 'snowDefault' => 'N']);
    $check('validate: без ошибок', $e, []);
    $check('validate: snowDefault N', $v['snowDefault'], 'N');
    Settings::save($v);
    $check('save: default_enabled=N', Option::get($M, 'default_enabled', '?'), 'N');
    $check('get после save: snowDefault N', Settings::get()['snowDefault'], 'N');

    [$v, $e] = Settings::validate(['active' => 'Y', 'from' => '01.12 00:00', 'to' => '15.01 23:59', 'style' => 'icy', 'snowDefault' => 'Y']);
    Settings::save($v);
    $check('save: default_enabled=Y', Settings::get()['snowDefault'], 'Y');

    [$v, $e] = Settings::validate(['active' => 'Y', 'from' => '01.12 00:00', 'to' => '15.01 23:59', 'style' => 'icy']);
    $check('validate: поля нет → Включён', [$v['snowDefault'], $e], ['Y', []]);

    [$v, $e] = Settings::validate(['active' => 'Y', 'from' => '01.12 00:00', 'to' => '15.01 23:59', 'style' => 'icy', 'snowDefault' => 'maybe']);
    $check('validate: мусор snowDefault → ошибка', count($e), 1);

    foreach (['fluffy', 'depth'] as $removed) {
        [$v, $e] = Settings::validate(['active' => 'Y', 'from' => '01.12 00:00', 'to' => '15.01 23:59', 'style' => $removed, 'snowDefault' => 'Y']);
        $check("validate: удалённый стиль {$removed} → ошибка, simple", [count($e), $v['style']], [1, 'simple']);
    }

    // сброс
    Option::set($M, 'default_enabled', 'N');
    Settings::reset();
    $check('reset → Включён', Settings::get()['snowDefault'], 'Y');

    // 1.1.3: «Гирлянда у сотрудников по умолчанию» и «Показывать сотрудникам кнопку управления»
    $base = ['active' => 'Y', 'from' => '01.12 00:00', 'to' => '15.01 23:59', 'style' => 'icy', 'snowDefault' => 'Y'];
    $reset();
    $s = Settings::get();
    $check('по умолчанию: гирлянда у сотрудников включена', $s['garlandDefault'], 'Y');
    $check('по умолчанию: кнопка управления показывается', $s['showButton'], 'Y');

    // обновление с 1.1.2: в b_option есть старые настройки, новых опций нет
    $reset();
    Option::set($M, 'active', 'Y');
    Option::set($M, 'period_from', '05.12 09:30');
    Option::set($M, 'period_to', '20.01 18:00');
    Option::set($M, 'default_style', 'balls');
    Option::set($M, 'default_enabled', 'N');
    $s = Settings::get();
    $check('обновление 1.1.2 → 1.1.3: старые настройки сохранены', [$s['active'], $s['from'], $s['to'], $s['style'], $s['snowDefault']], ['Y', '05.12 09:30', '20.01 18:00', 'balls', 'N']);
    $check('обновление 1.1.2 → 1.1.3: новые поля получают значения по умолчанию', [$s['garlandDefault'], $s['showButton']], ['Y', 'Y']);

    foreach (['default_garland' => 'garlandDefault', 'show_button' => 'showButton'] as $opt => $key) {
        foreach (['Y' => 'Y', 'N' => 'N', 'n' => 'Y', '' => 'Y', 'bogus' => 'Y', '0' => 'Y', ' N' => 'Y'] as $v => $exp) {
            $reset();
            Option::set($M, $opt, (string) $v);
            $check("Option {$opt}=" . var_export((string) $v, true) . ' → санитизация', Settings::get()[$key], $exp);
        }
    }
    // комбинации снег × гирлянда × кнопка в b_option
    foreach (['Y', 'N'] as $sn) {
        foreach (['Y', 'N'] as $g) {
            foreach (['Y', 'N'] as $b) {
                $reset();
                Option::set($M, 'default_enabled', $sn);
                Option::set($M, 'default_garland', $g);
                Option::set($M, 'show_button', $b);
                $s = Settings::get();
                $check("Option снег={$sn} гирлянда={$g} кнопка={$b}", [$s['snowDefault'], $s['garlandDefault'], $s['showButton']], [$sn, $g, $b]);
            }
        }
    }

    foreach (['Y', 'N'] as $g) {
        foreach (['Y', 'N'] as $b) {
            $reset();
            [$v, $e] = Settings::validate($base + ['garlandDefault' => $g, 'showButton' => $b]);
            $check("validate: гирлянда {$g}, кнопка {$b}: без ошибок", $e, []);
            $check("validate: гирлянда {$g}, кнопка {$b}", [$v['garlandDefault'], $v['showButton']], [$g, $b]);
            Settings::save($v);
            $check("save: default_garland={$g}, show_button={$b}", [Option::get($M, 'default_garland', '?'), Option::get($M, 'show_button', '?')], [$g, $b]);
            $s = Settings::get();
            $check("get после save: гирлянда {$g}, кнопка {$b}", [$s['garlandDefault'], $s['showButton']], [$g, $b]);
        }
    }
    [$v, $e] = Settings::validate($base);
    $check('validate: новых полей нет в форме → значения по умолчанию', [$v['garlandDefault'], $v['showButton'], $e], ['Y', 'Y', []]);
    foreach (['garlandDefault', 'showButton'] as $key) {
        foreach (['maybe', '', 'n', 'y', '0', ['N'], 0] as $bad) {
            [$v, $e] = Settings::validate($base + [$key => $bad]);
            $check("validate: мусор {$key}=" . var_export($bad, true) . ' → ошибка, значение по умолчанию', [count($e), $v[$key]], [1, 'Y']);
        }
        [$v, $e] = Settings::validate($base + [$key => null]);
        $check("validate: {$key}=null → значение по умолчанию без ошибки", [$v[$key], $e], ['Y', []]);
    }
    [$v, $e] = Settings::validate($base + ['garlandDefault' => 'x', 'showButton' => 'x']);
    $check('validate: мусор в обоих новых полях → две ошибки', count($e), 2);
    $check('validate: текст ошибки гирлянды', $e[0] ?? null, 'Некорректное значение «Гирлянда у сотрудников по умолчанию».');
    $check('validate: текст ошибки кнопки', $e[1] ?? null, 'Некорректное значение «Показывать сотрудникам кнопку управления».');

    // save с мусором напрямую не записывает мусор
    $reset();
    Settings::save($base + ['garlandDefault' => 'oops', 'showButton' => 'oops']);
    $check('save: мусор → Y', [Option::get($M, 'default_garland', '?'), Option::get($M, 'show_button', '?')], ['Y', 'Y']);

    Option::set($M, 'default_garland', 'N');
    Option::set($M, 'show_button', 'N');
    Settings::reset();
    $s = Settings::get();
    $check('reset → гирлянда Включена, кнопка Да', [$s['garlandDefault'], $s['showButton']], ['Y', 'Y']);

    // lang: подписи новых полей
    global $MESS;
    include __DIR__ . '/../local/modules/efremoz.newyear/lang/ru/options.php';
    $check('lang: «Гирлянда у сотрудников по умолчанию»', [$MESS['EFREMOZ_NEWYEAR_OPT_GARLAND_DEFAULT'] ?? null, $MESS['EFREMOZ_NEWYEAR_OPT_GARLAND_DEFAULT_ON'] ?? null, $MESS['EFREMOZ_NEWYEAR_OPT_GARLAND_DEFAULT_OFF'] ?? null], ['Гирлянда у сотрудников по умолчанию:', 'Включена', 'Выключена']);
    $check('lang: «Показывать сотрудникам кнопку управления»', [$MESS['EFREMOZ_NEWYEAR_OPT_SHOW_BUTTON'] ?? null, $MESS['EFREMOZ_NEWYEAR_OPT_SHOW_BUTTON_YES'] ?? null, $MESS['EFREMOZ_NEWYEAR_OPT_SHOW_BUTTON_NO'] ?? null], ['Показывать сотрудникам кнопку управления:', 'Да', 'Нет']);
    include __DIR__ . '/../local/modules/efremoz.newyear/install/version.php';
    $check('version.php 1.1.3', $arModuleVersion['VERSION'] ?? null, '1.1.3');

    echo $fail === 0 ? "OK: {$total} проверок\n" : "ПРОВАЛЕНО: {$fail} из {$total}\n";
    exit($fail === 0 ? 0 : 1);
}
