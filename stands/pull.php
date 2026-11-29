<?php
// Включить Push-сервер стенда (env-docker README, «Push & pull»): блок 'pull' в /bitrix/.settings.php.
// Ключ подписи — из временного файла (pull.sh кладёт его из .env_push каталога стенда), файл удаляется; не печатается.
// Без push-сервера im отключает файлы в чатах (CIMDisk::Enabled) и правку сообщений CIMMessenger::Update.
//   stands/pull.sh <stand> <http-порт>
declare(strict_types=1);
$_SERVER['DOCUMENT_ROOT'] = '/opt/www';
define('NO_KEEP_STATISTIC', true);
define('NOT_CHECK_PERMISSIONS', true);
require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/prolog_before.php';

$keyFile = '/tmp/tasksync-pull.key';
$key = trim((string) @file_get_contents($keyFile));
@unlink($keyFile);
$port = (int) getenv('STAND_PORT');
if ($key === '' || $port <= 0) {
    exit("нужны ключ и STAND_PORT\n");
}
$host = '127.0.0.1:' . $port;
$cfg = \Bitrix\Main\Config\Configuration::getInstance();
$cfg->add('pull', [
    'path_to_listener' => "http://$host/bitrix/sub/",
    'path_to_listener_secure' => "https://$host/bitrix/sub/",
    'path_to_modern_listener' => "http://$host/bitrix/sub/",
    'path_to_modern_listener_secure' => "https://$host/bitrix/sub/",
    'path_to_mobile_listener' => "http://$host/bitrix/sub/",
    'path_to_mobile_listener_secure' => "https://$host/bitrix/sub/",
    'path_to_websocket' => "ws://$host/bitrix/subws/",
    'path_to_websocket_secure' => "wss://$host/bitrix/subws/",
    // публикация — изнутри сети стенда, через nginx
    'path_to_publish' => 'http://nginx/bitrix/pub/',
    'path_to_publish_web' => "http://$host/bitrix/rest/",
    'path_to_publish_web_secure' => "https://$host/bitrix/rest/",
    'path_to_json_rpc' => 'http://nginx/bitrix/api/',
    'nginx_version' => '4',
    'nginx_command_per_hit' => '100',
    'nginx' => 'Y',
    'nginx_headers' => 'N',
    'push' => 'Y',
    'websocket' => 'Y',
    'signature_key' => $key,
    'signature_algo' => 'sha1',
    'guest' => 'N',
]);
$cfg->saveConfiguration();
$saved = (array) \Bitrix\Main\Config\Configuration::getValue('pull');
echo 'pull: nginx=', $saved['nginx'] ?? '?', ' push=', $saved['push'] ?? '?', ' publish=', $saved['path_to_publish'] ?? '?', "\n";
