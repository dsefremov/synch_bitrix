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
// агенты — только из cron-контейнера (env-docker: cron_events.php раз в минуту)
Option::set('main', 'agents_use_crontab', 'N');
Option::set('main', 'check_agents', 'N');
$dbconn = $_SERVER['DOCUMENT_ROOT'] . '/bitrix/php_interface/dbconn.php';
$src = file_get_contents($dbconn);
if (!str_contains($src, 'BX_CRONTAB_SUPPORT')) {
    file_put_contents($dbconn, rtrim($src) . "\ndefine(\"BX_CRONTAB_SUPPORT\", true);\n");
}
echo "$name: server_name={$name}.test, update_autocheck=off, agents on cron\n";
