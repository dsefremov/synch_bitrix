<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Tests\Support;

use Dsefremov\Tasksync\Sync\Endpoint;
use Dsefremov\Tasksync\Transport\CurlPeerClient;
use Dsefremov\Tasksync\Transport\PeerClient;
use Dsefremov\Tasksync\Transport\PeerResponse;
use Dsefremov\Tasksync\Transport\RequestVerifier;
use Dsefremov\Tasksync\Transport\Signer;

/**
 * Клиент «по проводу» без сети: подписывает запрос как CurlPeerClient и прогоняет его через
 * Endpoint второго стенда (подпись → действие) — тот же путь, что у D7-контроллера модуля.
 */
final class LoopbackClient implements PeerClient
{
    public bool $down = false;
    /** @var list<string> все вызванные действия (calls — только receive) */
    public array $actions = [];
    /** @var list<string> журнал эндпоинта пира */
    public array $log = [];
    public int $calls = 0;
    /** @var list<string> */
    public array $bodies = [];
    public ?string $tamper = null;
    /** испортить скачиваемое содержимое (проверка sha256 у получателя) */
    public bool $corruptDownloads = false;
    public int $downloads = 0;
    /** @var (\Closure(): void)|null проверка в момент скачивания (например, что транзакция получателя закрыта) */
    public ?\Closure $onDownload = null;
    /** ответ пира на скачивание вместо файла (503 — пир недоступен, 404 — нет файла) */
    public ?int $downloadStatus = null;

    public function __construct(
        private readonly TestNode $peer,
        private readonly RequestVerifier $verifier,
        private readonly string $keyId,
        private readonly string $secret,
        private readonly string $fromIp = '10.10.10.5',
    ) {}

    public function call(string $action, ?string $body): PeerResponse
    {
        if ($action === 'receive') {
            ++$this->calls;
        }
        $this->actions[] = $action;
        if ($this->down) {
            return new PeerResponse(0, '', 'Connection refused');
        }
        $method = $body === null ? 'GET' : 'POST';
        $path = CurlPeerClient::PATH . $action;
        $payload = $body ?? '';
        $headers = Signer::headers($this->keyId, $this->secret, $method, $path, $payload, intdiv($this->peer->time->ms, 1000));
        if ($this->tamper !== null) {
            $payload = $this->tamper;
        }
        if ($action === 'receive') {
            $this->bodies[] = $payload;
        }
        $endpoint = new Endpoint($this->peer->node, $this->verifier);
        $result = $endpoint->handle($action, $method, $path, $headers, $payload, $this->fromIp, true, intdiv($this->peer->time->ms, 1000));
        array_push($this->log, ...$endpoint->log);

        return new PeerResponse($result['status'], (string) json_encode($result['body']));
    }

    public function download(string $action, array $query, string $destPath, int $maxBytes): PeerResponse
    {
        $this->actions[] = $action;
        if ($this->down) {
            return new PeerResponse(0, '', 'Connection refused');
        }
        $path = CurlPeerClient::PATH . $action . '&' . http_build_query($query);
        $now = intdiv($this->peer->time->ms, 1000);
        $headers = Signer::headers($this->keyId, $this->secret, 'GET', $path, '', $now);
        $endpoint = new Endpoint($this->peer->node, $this->verifier);
        $result = $endpoint->handle($action, 'GET', $path, $headers, '', $this->fromIp, true, $now);
        array_push($this->log, ...$endpoint->log);
        if (!isset($result['file'])) {
            return new PeerResponse($result['status'], (string) json_encode($result['body']));
        }
        if (filesize($result['file']) > $maxBytes) {
            return new PeerResponse(413, '', 'больше лимита');
        }
        if ($this->onDownload !== null) {
            ($this->onDownload)();
        }
        if ($this->downloadStatus !== null) {
            return new PeerResponse($this->downloadStatus, '', 'HTTP ' . $this->downloadStatus);
        }
        ++$this->downloads;
        $content = (string) file_get_contents($result['file']);
        file_put_contents($destPath, $this->corruptDownloads ? strrev($content) . 'x' : $content);

        return new PeerResponse(200, '');
    }
}
