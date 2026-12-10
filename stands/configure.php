<?php
// Настройки стенда после установки (запуск: stands/configure.sh <name>). Идемпотентно.
declare(strict_types=1);
$_SERVER['DOCUMENT_ROOT'] = '/opt/www';
define('NO_KEEP_STATISTIC', true);
define('NOT_CHECK_PERMISSIONS', true);
require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/prolog_before.php';

use Bitrix\Main\Config\Option;

$name = getenv('STAND_NAME');
// адрес портала для ссылок и для второго стенда: <name>.test (без localhost, README env-docker)
Option::set('main', 'server_name', $name . '.test');
(new CSite())->Update('s1', ['SERVER_NAME' => $name . '.test']);
// автообновления выключены на время разработки (ARCH.md 6)
Option::set('main', 'update_autocheck', '');
Option::set('main', 'update_devsrv', 'N');
// агенты — только из cron (штатный рецепт «все агенты на cron»): на хитах не выполняются (check_agents=N);
// их выполняет php_interface/cron_events.php из cron-контейнера (stands/cron.sh). Штатный
// modules/main/tools/cron_events.php агенты не запускает: на main 26.x CheckAgents — фоновое задание
// Application, которое ставится только при check_agents=Y.
Option::set('main', 'agents_use_crontab', 'N');
Option::set('main', 'check_agents', 'N');
$dbconn = $_SERVER['DOCUMENT_ROOT'] . '/bitrix/php_interface/dbconn.php';
$src = file_get_contents($dbconn);
$cond = 'if (!(defined("CHK_EVENT") && CHK_EVENT === true)) define("BX_CRONTAB_SUPPORT", true);';
if (!str_contains($src, $cond)) {
    // скрипт cron (CHK_EVENT) выполняет все агенты, и периодические, и непериодические
    $src = str_replace('define("BX_CRONTAB_SUPPORT", true);', '', $src);
    file_put_contents($dbconn, rtrim($src) . "\n" . $cond . "\n");
}
file_put_contents($_SERVER['DOCUMENT_ROOT'] . '/bitrix/php_interface/cron_events.php', <<<'PHP'
    <?php
    // стенд: агенты и почтовые события из cron (stands/configure.php, stands/cron.sh)
    $_SERVER['DOCUMENT_ROOT'] = realpath(__DIR__ . '/../..');
    $DOCUMENT_ROOT = $_SERVER['DOCUMENT_ROOT'];
    define('NO_KEEP_STATISTIC', true);
    define('NOT_CHECK_PERMISSIONS', true);
    define('CHK_EVENT', true);
    require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/prolog_before.php';
    @set_time_limit(0);
    @ignore_user_abort(true);
    CAgent::CheckAgents();
    define('BX_CRONTAB_SUPPORT', true);
    define('BX_CRONTAB', true);
    \Bitrix\Main\Mail\EventManager::checkEvents();
    // фоновые задания хита (счётчики задач CounterService::proceedEvents после агентов просрочки и т. п.) — как
    // в конце штатного cron_events.php; без этого счётчики «просрочено» не пересчитывались (приёмка #33–34)
    \CMain::FinalActions();

    PHP);
echo "$name: server_name={$name}.test, update_autocheck=off, agents on cron\n";
