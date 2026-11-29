<?php

declare(strict_types=1);

use Bitrix\Main\Loader;

// PSR-4 (имена файлов в исходном регистре): тот же маппинг, что в composer.json для тестов.
Loader::registerNamespace('Dsefremov\\Tasksync', __DIR__ . '/lib');

// Ядро ищет D7-контроллеры по имени из action в нижнем регистре (…\Controller\api), а файлы у нас
// в регистре класса (Api.php): запасной автозагрузчик сопоставляет имя без учёта регистра.
spl_autoload_register(static function (string $class): void {
    static $map = null;
    $prefix = 'dsefremov\\tasksync\\';
    if (!str_starts_with(strtolower($class), $prefix)) {
        return;
    }
    if ($map === null) {
        $map = [];
        $lib = __DIR__ . '/lib/';
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($lib, FilesystemIterator::SKIP_DOTS));
        foreach ($it as $file) {
            if ($file->getExtension() === 'php') {
                $relative = substr($file->getPathname(), strlen($lib), -4);
                $map[$prefix . strtolower(str_replace('/', '\\', $relative))] = $file->getPathname();
            }
        }
    }
    $file = $map[strtolower(ltrim($class, '\\'))] ?? null;
    if ($file !== null) {
        require_once $file;
    }
});
