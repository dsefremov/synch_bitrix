<?php

// Состояние пары и алерты (#31, #32) — то же, что страница «Состояние» админки (ServiceFactory::pairStatus/alerts).
//   php -f cli/status.php            JSON: состояние, отставание, очереди, лимиты, эпохи, последняя сверка, алерты
// Код выхода: 0 — алертов уровня error нет, 3 — есть (для внешнего мониторинга).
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
use Dsefremov\Tasksync\Bitrix\ServiceFactory;

Loader::includeModule('dsefremov.tasksync') || exit(1);
try {
    PortalMigration::runIfBehind();
    $s = ServiceFactory::get();
    $status = $s->pairStatus();
    $status['alerts'] = $s->alerts($status);
    echo json_encode($status, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), "\n";
    exit(in_array('error', array_column($status['alerts'], 'level'), true) ? 3 : 0);
} catch (Throwable $e) {
    fwrite(STDERR, 'status: ' . $e->getMessage() . "\n");
    exit(1);
}
