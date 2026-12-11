<?php

declare(strict_types=1);

namespace Efremoz\Newyear;

/**
 * Публичные копии JS и CSS.
 *
 * Каталог модуля (/bitrix/modules или /local/modules) закрыт от прямых запросов, поэтому assets/newyear.js и
 * assets/newyear.css копируются в PUBLIC_DIR. Путь публичной копии не зависит от того, где лежит сам модуль:
 * при установке из Маркета модуль лежит в /bitrix/modules, при ручной установке он может лежать в /local/modules.
 * Источником копии всегда служит каталог assets рядом с загруженным кодом (dirname(__DIR__)), то есть тот модуль,
 * который реально подключён.
 *
 * Копию делают: установка (install/index.php) и апдейтер (install/updater.php, при обновлении через Маркет).
 * Апдейтер запускается до подключения нового кода и не может использовать этот класс, поэтому дублирует константу
 * PUBLIC_DIR; совпадение проверяет юнит-тест tests/market_test.php.
 */
final class Assets
{
    /** Публичный каталог (относительно DOCUMENT_ROOT). */
    public const PUBLIC_DIR = '/local/js/efremoz.newyear';

    /** Файлы, которые должны лежать в публичном каталоге. */
    public const FILES = ['newyear.css', 'newyear.js'];

    /** Каталог assets загруженного модуля (абсолютный путь). */
    public static function sourceDir(): string
    {
        return dirname(__DIR__) . '/assets';
    }

    /**
     * Публичная копия на месте и совпадает с assets модуля (по содержимому).
     * Расхождение значит, что файлы модуля заменили без переустановки или обновления.
     */
    public static function isPublicCopyActual(string $documentRoot, ?string $sourceDir = null): bool
    {
        $source = $sourceDir ?? self::sourceDir();
        $target = rtrim($documentRoot, '/') . self::PUBLIC_DIR;
        foreach (self::FILES as $file) {
            $a = $source . '/' . $file;
            $b = $target . '/' . $file;
            if (!is_file($a) || !is_file($b)) {
                return false;
            }
            if (md5_file($a) !== md5_file($b)) {
                return false;
            }
        }

        return true;
    }
}
