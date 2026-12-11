<?php

declare(strict_types=1);

namespace Efremoz\Newyear;

use Bitrix\Main\Config\Option;
use Bitrix\Main\Localization\Loc;

Loc::loadMessages(__FILE__);

/**
 * Настройки модуля «Новогоднее настроение» (хранятся в b_option через Option) и решение «показывать ли сейчас».
 */
final class Settings
{
    public const MODULE_ID = 'efremoz.newyear';

    public const DEFAULT_ACTIVE = 'Y';
    public const DEFAULT_FROM = '01.12 00:00';
    public const DEFAULT_TO = '15.01 23:59';
    public const DEFAULT_STYLE = 'simple';
    /** «Снег у сотрудников по умолчанию»: Y — включён, N — выключен. */
    public const DEFAULT_SNOW_ENABLED = 'Y';
    /** «Гирлянда у сотрудников по умолчанию»: Y — включена, N — выключена. */
    public const DEFAULT_GARLAND_ENABLED = 'Y';
    /** «Показывать сотрудникам кнопку управления»: Y — да, N — нет. */
    public const DEFAULT_SHOW_BUTTON = 'Y';

    /** Идентификаторы стилей снега (порядок = порядок в меню и списке настроек). Совпадают с assets/newyear.js. */
    public const STYLES = ['simple', 'crystals', 'sparkle', 'icy', 'festive', 'balls'];

    /** @return array{active:string,from:string,to:string,style:string,snowDefault:string,garlandDefault:string,showButton:string} */
    public static function get(): array
    {
        $from = Period::normalize(Option::get(self::MODULE_ID, 'period_from', self::DEFAULT_FROM));
        $to = Period::normalize(Option::get(self::MODULE_ID, 'period_to', self::DEFAULT_TO));
        $style = Option::get(self::MODULE_ID, 'default_style', self::DEFAULT_STYLE);
        $snowDefault = Option::get(self::MODULE_ID, 'default_enabled', self::DEFAULT_SNOW_ENABLED);
        $garlandDefault = Option::get(self::MODULE_ID, 'default_garland', self::DEFAULT_GARLAND_ENABLED);
        $showButton = Option::get(self::MODULE_ID, 'show_button', self::DEFAULT_SHOW_BUTTON);

        return [
            'active' => Option::get(self::MODULE_ID, 'active', self::DEFAULT_ACTIVE) === 'N' ? 'N' : 'Y',
            // испорченное значение в b_option не должно ломать портал: берём значение по умолчанию
            'from' => $from ?? self::DEFAULT_FROM,
            'to' => $to ?? self::DEFAULT_TO,
            // удалённые стили (fluffy, depth) и любой мусор в b_option → «Простой»
            'style' => self::sanitizeStyle($style),
            'snowDefault' => $snowDefault === 'N' ? 'N' : 'Y',
            // при обновлении с 1.1.2 этих опций ещё нет → значения по умолчанию; мусор в b_option → значение по умолчанию
            'garlandDefault' => $garlandDefault === 'N' ? 'N' : 'Y',
            'showButton' => $showButton === 'N' ? 'N' : 'Y',
        ];
    }

    /** Стиль из списка STYLES, иначе DEFAULT_STYLE. Без исключений для любого значения из b_option. */
    public static function sanitizeStyle(mixed $style): string
    {
        return is_string($style) && in_array($style, self::STYLES, true) ? $style : self::DEFAULT_STYLE;
    }

    /**
     * Проверка введённых значений. Возвращает [нормализованные значения, список ошибок].
     *
     * @param array<string,mixed> $input
     * @return array{0:array{active:string,from:string,to:string,style:string,snowDefault:string,garlandDefault:string,showButton:string},1:list<string>}
     */
    public static function validate(array $input): array
    {
        $errors = [];
        $active = ($input['active'] ?? 'N') === 'Y' ? 'Y' : 'N';

        $fromRaw = trim((string) ($input['from'] ?? ''));
        $toRaw = trim((string) ($input['to'] ?? ''));
        $from = Period::normalize($fromRaw);
        $to = Period::normalize($toRaw);
        if ($from === null) {
            $errors[] = Loc::getMessage('EFREMOZ_NEWYEAR_ERR_FROM') ?: 'Некорректное значение «Показывать с».';
        }
        if ($to === null) {
            $errors[] = Loc::getMessage('EFREMOZ_NEWYEAR_ERR_TO') ?: 'Некорректное значение «Скрыть после».';
        }

        $style = (string) ($input['style'] ?? '');
        if (!in_array($style, self::STYLES, true)) {
            $errors[] = Loc::getMessage('EFREMOZ_NEWYEAR_ERR_STYLE') ?: 'Неизвестный стиль снега.';
            $style = self::DEFAULT_STYLE;
        }

        $snowDefault = $input['snowDefault'] ?? self::DEFAULT_SNOW_ENABLED;
        if ($snowDefault !== 'Y' && $snowDefault !== 'N') {
            $errors[] = Loc::getMessage('EFREMOZ_NEWYEAR_ERR_SNOW_DEFAULT') ?: 'Некорректное значение «Снег у сотрудников по умолчанию».';
            $snowDefault = self::DEFAULT_SNOW_ENABLED;
        }

        $garlandDefault = self::validateYesNo($input, 'garlandDefault', self::DEFAULT_GARLAND_ENABLED, 'EFREMOZ_NEWYEAR_ERR_GARLAND_DEFAULT', 'Некорректное значение «Гирлянда у сотрудников по умолчанию».', $errors);
        $showButton = self::validateYesNo($input, 'showButton', self::DEFAULT_SHOW_BUTTON, 'EFREMOZ_NEWYEAR_ERR_SHOW_BUTTON', 'Некорректное значение «Показывать сотрудникам кнопку управления».', $errors);

        return [
            [
                'active' => $active,
                'from' => $from ?? $fromRaw,
                'to' => $to ?? $toRaw,
                'style' => $style,
                'snowDefault' => $snowDefault,
                'garlandDefault' => $garlandDefault,
                'showButton' => $showButton,
            ],
            $errors,
        ];
    }

    /**
     * Поле «Y»/«N»: нет в форме → значение по умолчанию; не строка или другое значение → ошибка и значение по умолчанию.
     *
     * @param array<string,mixed> $input
     * @param list<string> $errors
     */
    private static function validateYesNo(array $input, string $key, string $default, string $messageCode, string $fallback, array &$errors): string
    {
        if (!array_key_exists($key, $input) || $input[$key] === null) {
            return $default;
        }
        $v = $input[$key];
        if ($v === 'Y' || $v === 'N') {
            return $v;
        }
        $errors[] = Loc::getMessage($messageCode) ?: $fallback;

        return $default;
    }

    /** @param array{active:string,from:string,to:string,style:string,snowDefault?:string,garlandDefault?:string,showButton?:string} $values уже проверенные значения */
    public static function save(array $values): void
    {
        Option::set(self::MODULE_ID, 'active', $values['active']);
        Option::set(self::MODULE_ID, 'period_from', $values['from']);
        Option::set(self::MODULE_ID, 'period_to', $values['to']);
        Option::set(self::MODULE_ID, 'default_style', $values['style']);
        Option::set(self::MODULE_ID, 'default_enabled', ($values['snowDefault'] ?? self::DEFAULT_SNOW_ENABLED) === 'N' ? 'N' : 'Y');
        Option::set(self::MODULE_ID, 'default_garland', ($values['garlandDefault'] ?? self::DEFAULT_GARLAND_ENABLED) === 'N' ? 'N' : 'Y');
        Option::set(self::MODULE_ID, 'show_button', ($values['showButton'] ?? self::DEFAULT_SHOW_BUTTON) === 'N' ? 'N' : 'Y');
    }

    /** Вернуть значения по умолчанию (стереть сохранённые настройки). */
    public static function reset(): void
    {
        Option::delete(self::MODULE_ID);
    }

    /** Часовой пояс портала: «Часовой пояс по умолчанию» (main:default_time_zone), иначе часовой пояс PHP сервера. */
    public static function portalTimeZone(): \DateTimeZone
    {
        $name = trim((string) Option::get('main', 'default_time_zone', ''));
        if ($name !== '') {
            try {
                return new \DateTimeZone($name);
            } catch (\Throwable $e) {
                // некорректное имя — падаем на пояс сервера
            }
        }

        return new \DateTimeZone(date_default_timezone_get());
    }

    public static function now(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('now', self::portalTimeZone());
    }

    /** Нужно ли сейчас показывать эффекты: модуль активен и «сейчас» по часам портала внутри периода. */
    public static function isShowing(?\DateTimeImmutable $now = null): bool
    {
        $s = self::get();

        return $s['active'] === 'Y' && Period::contains($s['from'], $s['to'], $now ?? self::now());
    }

    /** @return array<string,string> id стиля → название */
    public static function styleLabels(): array
    {
        $labels = [];
        foreach (self::STYLES as $id) {
            $labels[$id] = (string) Loc::getMessage('EFREMOZ_NEWYEAR_STYLE_' . strtoupper($id));
        }

        return $labels;
    }
}
