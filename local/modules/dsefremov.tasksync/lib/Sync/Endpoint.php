<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Sync;

use Dsefremov\Tasksync\Entity\File\FileHandler;
use Dsefremov\Tasksync\Envelope\Capabilities;
use Dsefremov\Tasksync\Envelope\EnvelopeException;
use Dsefremov\Tasksync\Guid\Uuid;
use Dsefremov\Tasksync\Initial\InitialSync;
use Dsefremov\Tasksync\Initial\PeerInventory;
use Dsefremov\Tasksync\Observe\SqlSignalLog;
use Dsefremov\Tasksync\Transport\AuthException;
use Dsefremov\Tasksync\Transport\PeerFileFetcher;
use Dsefremov\Tasksync\Transport\RequestVerifier;

/**
 * Единая точка входа запросов пира (ADR-010): одна базовая процедура для всех действий —
 * метод → подпись HMAC, HTTPS, IP → только затем разбор тела и работа. Действие без записи в ROUTES
 * не вызывается; D7-контроллер лишь передаёт сюда запрос (тест проверяет оба списка).
 */
final class Endpoint
{
    private const AUTH_SIGNALLED = 'auth_failed_signalled';

    /** действие → HTTP-метод */
    public const ROUTES = [
        'receive' => 'POST',
        'hello' => 'POST',
        'capabilities' => 'GET',
        // содержимое файла по короткоживущей подписанной ссылке (#25, ARCH 3.7)
        'file' => 'GET',
        // первичная выгрузка (#27): снимки по GUID для сопоставления на стенде 2 и его «готов»
        'inventory' => 'POST',
        'ready' => 'POST',
        // догонка (#28): получатель просит прислать текущее состояние зависимостей, которых ждёт дольше 10 минут
        'request' => 'POST',
        // полная пересинхронизация (#29): корзины хэшей, их элементы и фазы применения (координатор — стенд 1)
        'buckets' => 'POST',
        'items' => 'POST',
        'resync' => 'POST',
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
     * @return array{status: int, body: array<mixed>, file?: string} file — путь к двоичному ответу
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
            // ошибки подписи — алерт (ARCH 3.13.8); сигнал не чаще раза в 10 минут: эндпоинт открыт, журнал не засорить
            if ($now - $this->node->cursors->get(self::AUTH_SIGNALLED) >= 600) {
                $this->node->cursors->set(self::AUTH_SIGNALLED, $now);
                $this->node->signal(SqlSignalLog::AUTH_FAILED, sprintf('отказ %d запросу %s с %s: %s', $e->status, $action, $remoteIp, $e->reason));
            }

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
                'file' => $this->file($path, $now),
                'inventory' => self::out(200, (new PeerInventory($this->node))->page(
                    \is_string($body['type'] ?? null) ? $body['type'] : '',
                    \is_string($body['after'] ?? null) ? $body['after'] : '',
                    \is_int($body['limit'] ?? null) ? $body['limit'] : 200,
                )),
                'ready' => $this->ready(),
                'request' => self::out(200, DependencyRequests::accept($this->node, $body)),
                'buckets', 'items', 'resync' => self::out(200, Resync::serve($this->node, $action, $body)),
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

    /** @return array{status: int, body: array<mixed>, file?: string} */
    private function file(string $path, int $now): array
    {
        parse_str((string) parse_url($path, PHP_URL_QUERY), $q);
        $guid = \is_string($q['guid'] ?? null) ? $q['guid'] : '';
        $exp = \is_string($q['exp'] ?? null) && ctype_digit($q['exp']) ? (int) $q['exp'] : 0;
        if ($exp < $now || $exp > $now + PeerFileFetcher::TTL + 60) {
            return self::out(403, ['error' => 'Forbidden: ссылка просрочена']);
        }
        $record = Uuid::isValid($guid) ? $this->node->registry->findByGuid($this->node->registry->canonical($guid)) : null;
        $handler = $this->node->handlers->has(FileHandler::TYPE) ? $this->node->handlers->get(FileHandler::TYPE) : null;
        $filePath = $record !== null && $record->entityType === FileHandler::TYPE && $record->localId !== null && !$record->isDeleted() && $handler instanceof FileHandler
            ? $handler->pathOf($record->localId) : null;
        if ($filePath === null) {
            return self::out(404, ['error' => 'Not Found']);
        }

        return ['status' => 200, 'body' => [], 'file' => $filePath];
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

    /** @return array{status: int, body: array<mixed>} */
    private function ready(): array
    {
        $this->node->cursors->set(InitialSync::PEER_READY, $this->node->now());
        $this->log[] = 'первичная выгрузка: пир сопоставлен и выгружен';

        return self::out(200, ['ok' => true]);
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
