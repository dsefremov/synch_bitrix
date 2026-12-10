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

    echo $fail === 0 ? "OK: {$total} проверок\n" : "ПРОВАЛЕНО: {$fail} из {$total}\n";
    exit($fail === 0 ? 0 : 1);
}
