<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Tests\Support;

use Dsefremov\Tasksync\Envelope\Capabilities;
use Dsefremov\Tasksync\Sync\Hello;
use Dsefremov\Tasksync\Transport\AuthException;
use Dsefremov\Tasksync\Transport\CurlPeerClient;
use Dsefremov\Tasksync\Transport\PeerClient;
use Dsefremov\Tasksync\Transport\PeerResponse;
use Dsefremov\Tasksync\Transport\RequestVerifier;
use Dsefremov\Tasksync\Transport\Signer;

/**
 * Клиент «по проводу» без сети: подписывает запрос как CurlPeerClient и прогоняет его через
 * RequestVerifier и Receiver второго стенда — как это делает D7-контроллер модуля.
 */
final class LoopbackClient implements PeerClient
{
    public bool $down = false;
    public int $calls = 0;
    /** @var list<string> */
    public array $bodies = [];
    public ?string $tamper = null;

    public function __construct(
        private readonly TestNode $peer,
        private readonly RequestVerifier $verifier,
        private readonly string $keyId,
        private readonly string $secret,
        private readonly string $fromIp = '10.10.10.5',
    ) {}

    public function call(string $action, ?string $body): PeerResponse
    {
        ++$this->calls;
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
        $this->bodies[] = $payload;
        try {
            $this->verifier->verify($method, $path, $headers, $payload, $this->fromIp, true, intdiv($this->peer->time->ms, 1000));
        } catch (AuthException $e) {
            return new PeerResponse($e->status, (string) json_encode(['error' => $e->getMessage()]));
        }
        $data = json_decode($payload, true);
        $result = match ($action) {
            'receive' => $this->peer->receiver->receive(\is_array($data) ? $data : []),
            'hello' => (function () use ($data): array {
                Hello::accept($this->peer->node, \is_array($data) ? $data : []);

                return Hello::build($this->peer->node);
            })(),
            default => Capabilities::describe($this->peer->node->nodeId, $this->peer->node->handlers),
        };

        return new PeerResponse(200, (string) json_encode($result));
    }
}
