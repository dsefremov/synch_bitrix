<?php

declare(strict_types=1);

namespace Efremoz\Newyear;

/**
 * Минимальные требования модуля. Проверяются при установке (install/index.php).
 *
 * PHP 8.2: с 01.02.2026 это минимум для обновлений коробочных продуктов 1С-Битрикс.
 * main 22.100.0: используемые API ядра (Asset и AssetLocation::AFTER_CSS, CurrentUser, Option, EventManager,
 * Loc, ModuleManager, Context) доступны с main 14.9.4 и старше, но работа ядра на PHP 8.x гарантируется только с
 * main 22.100.0 (в этой версии исправлена фатальная ошибка записи в $GLOBALS на PHP 8). Модуль не использует SQL и
 * собственные таблицы, настройки хранит штатный Option, поэтому от СУБД (MySQL, PostgreSQL) не зависит.
 */
final class Requirements
{
    public const MIN_PHP = '8.2.0';
    public const MIN_PHP_ID = 80200;
    public const MIN_MAIN = '22.100.0';

    /**
     * Не выполненные требования: 'PHP' и/или 'MAIN'. Пустой список — установка возможна.
     *
     * @return list<string>
     */
    public static function unmet(int $phpVersionId, string $mainVersion): array
    {
        $unmet = [];
        if ($phpVersionId < self::MIN_PHP_ID) {
            $unmet[] = 'PHP';
        }
        // версия main не определена (пусто) — не блокируем установку: ядро уже доказало работоспособность самим запуском
        if ($mainVersion !== '' && version_compare($mainVersion, self::MIN_MAIN, '<')) {
            $unmet[] = 'MAIN';
        }

        return $unmet;
    }
}
