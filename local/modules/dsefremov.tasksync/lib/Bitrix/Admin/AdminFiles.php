<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Bitrix\Admin;

/**
 * Страницы админки модуля (#31, #32): код — в admin/ модуля, в /bitrix/admin — однострочные файлы-подключения
 * (штатная схема модулей Битрикса). Ставит установщик и миграция (ADR-023: обновление без переустановки);
 * повторный прогон ничего не меняет. Удаляет — деинсталляция.
 */
final class AdminFiles
{
    public const PREFIX = 'dsefremov_tasksync_';
    public const PAGES = ['status', 'journal', 'conflicts', 'deadletter', 'candidates', 'signals'];

    /**
     * @param string $documentRoot корень сайта
     * @param string $moduleWebPath путь модуля от корня сайта (/local/modules/dsefremov.tasksync)
     *
     * @return list<string> что сделано
     */
    public static function install(string $documentRoot, string $moduleWebPath): array
    {
        $dir = rtrim($documentRoot, '/') . '/bitrix/admin';
        if (!is_dir($dir)) {
            return [];
        }
        $log = [];
        foreach (self::PAGES as $page) {
            $file = $dir . '/' . self::PREFIX . $page . '.php';
            $content = self::content($moduleWebPath, $page);
            if (is_file($file) && file_get_contents($file) === $content) {
                continue;
            }
            if (file_put_contents($file, $content) === false) {
                throw new \RuntimeException('не удалось записать ' . $file . ' (права на /bitrix/admin)');
            }
            $log[] = 'страница админки ' . basename($file);
        }

        return $log;
    }

    public static function uninstall(string $documentRoot): void
    {
        foreach (self::PAGES as $page) {
            $file = rtrim($documentRoot, '/') . '/bitrix/admin/' . self::PREFIX . $page . '.php';
            if (is_file($file) && str_contains((string) file_get_contents($file), 'dsefremov.tasksync')) {
                unlink($file);
            }
        }
    }

    public static function content(string $moduleWebPath, string $page): string
    {
        return "<?php\n// dsefremov.tasksync: страница админки (создана установщиком/миграцией модуля, не редактировать)\n"
            . 'require $_SERVER[\'DOCUMENT_ROOT\'] . ' . var_export(rtrim($moduleWebPath, '/') . '/admin/' . $page . '.php', true) . ";\n";
    }
}
