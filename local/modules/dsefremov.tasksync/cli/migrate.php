<?php

// Миграции схемы модуля без переустановки (ADR-023): шаг выкладки новой версии файлов модуля.
//   php -f /home/bitrix/www/local/modules/dsefremov.tasksync/cli/migrate.php [-- --status]
// Идемпотентно: повторный запуск ничего не меняет. Воркер и агент делают то же сами, если схема отстала.
// Код возврата 0 — схема актуальна, 1 — ошибка.
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit(1);
}
$_SERVER['DOCUMENT_ROOT'] = $_SERVER['DOCUMENT_ROOT'] ?? '';
if ($_SERVER['DOCUMENT_ROOT'] === '') {
    $_SERVER['DOCUMENT_ROOT'] = dirname(__DIR__, 4);
}
define('NO_KEEP_STATISTIC', true);
define('NOT_CHECK_PERMISSIONS', true);
define('BX_NO_ACCELERATOR_RESET', true);
define('BX_CRONTAB', true);
require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/prolog_before.php';

use Bitrix\Main\Loader;
use Dsefremov\Tasksync\Bitrix\Install\PortalMigration;
use Dsefremov\Tasksync\Install\Migrator;

Loader::includeModule('dsefremov.tasksync') || exit(1);
$opts = getopt('', ['status']);
$migrator = PortalMigration::migrator();
$from = $migrator->currentSchema();
printf("schema: %s (%d), код модуля: %s (%d)\n", Migrator::VERSIONS[$from] ?? 'нет', $from, Migrator::VERSIONS[Migrator::SCHEMA], Migrator::SCHEMA);
if (isset($opts['status'])) {
    exit(0);
}
try {
    $log = PortalMigration::run();
} catch (Throwable $e) {
    echo 'migrate: ошибка: ', $e->getMessage(), "\n";
    exit(1);
}
foreach ($log as $line) {
    echo 'migrate: ', $line, "\n";
}
echo $log === [] ? "migrate: схема актуальна, изменений нет\n" : sprintf("migrate: выполнено действий: %d\n", count($log));
