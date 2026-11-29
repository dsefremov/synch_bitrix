<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Sync;

use Dsefremov\Tasksync\Envelope\Capabilities;
use Dsefremov\Tasksync\Envelope\EnvelopeException;
use Dsefremov\Tasksync\Transport\AuthException;
use Dsefremov\Tasksync\Transport\RequestVerifier;

/**
 * Единая точка входа запросов пира (ADR-010): одна базовая процедура для всех действий —
 * метод → подпись HMAC, HTTPS, IP → только затем разбор тела и работа. Действие без записи в ROUTES
 * не вызывается; D7-контроллер лишь передаёт сюда запрос (тест проверяет оба списка).
 */
final class Endpoint
{
    /** действие → HTTP-метод */
    public const ROUTES = [
        'receive' => 'POST',
        'hello' => 'POST',
        'capabilities' => 'GET',
    ];

    /** @var list<string> строки для журнала портала */
    public array $log = [];

    public function __construct(
        private readonly Node $node,
        private readonly RequestVerifier $verifier,
    ) {}

    /**
     * @param array<string, string> $headers
     *
     * @return array{status: int, body: array<mixed>}
     */
    public function handle(string $action, string $method, string $path, array $headers, string $raw, string $remoteIp, bool $https, int $now): array
    {
        $expected = self::ROUTES[$action] ?? null;
        if ($expected === null) {
            return self::out(404, ['error' => 'Not Found']);
        }
        if ($method !== $expected) {
            return self::out(405, ['error' => 'Method Not Allowed']);
        }
        try {
            $this->verifier->verify($method, $path, $headers, $raw, $remoteIp, $https, $now);
        } catch (AuthException $e) {
            $this->log[] = sprintf('отказ %d: %s', $e->status, $e->reason);

            return self::out($e->status, ['error' => $e->getMessage()]);
        }
        // проверка пульса воркера — при каждом подписанном запросе пира (hello идёт раз в минуту)
        Heartbeat::check($this->node);
        $body = $raw === '' ? [] : json_decode($raw, true);
        if (!\is_array($body)) {
            return self::out(400, ['error' => 'Bad Request: ожидается JSON-объект']);
        }
        try {
            return match ($action) {
                'receive' => $this->receive($body),
                'hello' => $this->hello($body),
                default => self::out(200, Capabilities::describe($this->node->nodeId, $this->node->handlers, $this->node->primaryNode)),
            };
        } catch (EnvelopeException|\InvalidArgumentException $e) {
            return self::out(400, ['error' => 'Bad Request: ' . $e->getMessage()]);
        }
    }

    /**
     * @param array<mixed> $body
     *
     * @return array{status: int, body: array<mixed>}
     */
    private function receive(array $body): array
    {
        if (Hello::blocked($this->node)) {
            return self::out(409, ['error' => 'Conflict: primary_node mismatch']);
        }
        $receiver = new Receiver($this->node);
        $result = $receiver->receive($body);
        array_push($this->log, ...$receiver->log);

        return self::out(200, $result);
    }

    /**
     * @param array<mixed> $body
     *
     * @return array{status: int, body: array<mixed>}
     */
    private function hello(array $body): array
    {
        try {
            Hello::accept($this->node, $body);
        } catch (PrimaryNodeMismatchException) {
            return self::out(409, ['error' => 'Conflict: primary_node mismatch']);
        }

        return self::out(200, Hello::build($this->node));
    }

    /**
     * @param array<mixed> $body
     *
     * @return array{status: int, body: array<mixed>}
     */
    private static function out(int $status, array $body): array
    {
        return ['status' => $status, 'body' => $body];
    }
}
