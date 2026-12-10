<?php
// Проверка подписанного транспорта на живом стенде (#16): stands/transport-check.sh <stand>
// Шлёт на второй стенд запросы с разными нарушениями и печатает коды ответа. Секрет не печатается.
declare(strict_types=1);
$_SERVER['DOCUMENT_ROOT'] = '/opt/www';
define('NO_KEEP_STATISTIC', true);
define('NOT_CHECK_PERMISSIONS', true);
require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/prolog_before.php';

use Bitrix\Main\Loader;
use Dsefremov\Tasksync\Bitrix\ServiceFactory;
use Dsefremov\Tasksync\Transport\CurlPeerClient;
use Dsefremov\Tasksync\Transport\Signer;

Loader::includeModule('dsefremov.tasksync') || exit(1);
$c = ServiceFactory::get()->config;
$path = CurlPeerClient::PATH . 'capabilities';
$send = static function (string $base, array $headers) use ($path): string {
    $ch = curl_init($base . $path);
    $h = [];
    foreach ($headers as $k => $v) {
        $h[] = "$k: $v";
    }
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $h, CURLOPT_TIMEOUT => 10]);
    $body = (string) curl_exec($ch);

    return curl_getinfo($ch, CURLINFO_RESPONSE_CODE) . ' ' . substr($body, 0, 60);
};
$sign = static fn (int $ts, ?string $nonce = null, ?string $secret = null, string $keyId = '') =>
    Signer::headers($keyId ?: $c->signKeyId, $secret ?? $c->signSecret(), 'GET', $path, '', $ts, $nonce);
$nonce = bin2hex(random_bytes(16));
$cases = [
    'без подписи' => [$c->peerUrl, []],
    'плохая подпись' => [$c->peerUrl, [Signer::H_SIGNATURE => str_repeat('0', 64)] + $sign(time())],
    'чужой ключ' => [$c->peerUrl, $sign(time(), null, str_repeat('f', 64), 'k9')],
    'старая метка (−301 с)' => [$c->peerUrl, $sign(time() - 301)],
    'верная подпись' => [$c->peerUrl, $sign(time(), $nonce)],
    'повтор nonce' => [$c->peerUrl, $sign(time(), $nonce)],
    'верная подпись по HTTP' => [str_replace('https://', 'http://', $c->peerUrl), $sign(time())],
];
foreach ($cases as $name => [$base, $headers]) {
    printf("%-26s → %s\n", $name, $send($base, $headers));
}
