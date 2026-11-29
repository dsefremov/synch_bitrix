<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Bitrix\Controller;

use Bitrix\Main\Engine\Controller;
use Bitrix\Main\HttpResponse;
use Dsefremov\Tasksync\Bitrix\ServiceFactory;
use Dsefremov\Tasksync\Envelope\Capabilities;
use Dsefremov\Tasksync\Envelope\EnvelopeException;
use Dsefremov\Tasksync\Sync\Hello;
use Dsefremov\Tasksync\Sync\Receiver;
use Dsefremov\Tasksync\Transport\AuthException;
use Dsefremov\Tasksync\Transport\Signer;

/**
 * Эндпоинт обмена между стендами (#14–#16):
 *   POST …/ajax.php?action=dsefremov:tasksync.api.receive       пачка конвертов
 *   POST …/ajax.php?action=dsefremov:tasksync.api.hello         hello ↔ hello
 *   GET  …/ajax.php?action=dsefremov:tasksync.api.capabilities  типы и версии схемы
 * Штатные префильтры (сессия, CSRF) сняты: доступ только по подписи HMAC, HTTPS и списку IP.
 * Проверка выполняется до разбора тела, ответ на отказ — только 401/403 без деталей.
 */
final class Api extends Controller
{
    protected function getDefaultPreFilters(): array
    {
        return [];
    }

    public function configureActions(): array
    {
        return [
            'receive' => ['prefilters' => []],
            'hello' => ['prefilters' => []],
            'capabilities' => ['prefilters' => []],
        ];
    }

    public function receiveAction(): HttpResponse
    {
        return $this->guarded('POST', static function (ServiceFactory $s, array $body): array {
            $receiver = new Receiver($s->node);
            $result = $receiver->receive($body);
            foreach ($receiver->log as $line) {
                AddMessage2Log('[tasksync] ' . $line, 'dsefremov.tasksync');
            }

            return $result;
        });
    }

    public function helloAction(): HttpResponse
    {
        return $this->guarded('POST', static function (ServiceFactory $s, array $body): array {
            Hello::accept($s->node, $body);

            return Hello::build($s->node);
        });
    }

    public function capabilitiesAction(): HttpResponse
    {
        return $this->guarded('GET', static fn(ServiceFactory $s): array => Capabilities::describe($s->node->nodeId, $s->handlers));
    }

    /** @param callable(ServiceFactory, array<mixed>): array<mixed> $fn */
    private function guarded(string $method, callable $fn): HttpResponse
    {
        $request = $this->getRequest();
        $raw = (string) $request->getInput();
        try {
            if ($request->getRequestMethod() !== $method) {
                return self::json(405, ['error' => 'Method Not Allowed']);
            }
            $services = ServiceFactory::get();
            $headers = [];
            foreach ([Signer::H_KEY_ID, Signer::H_TIMESTAMP, Signer::H_NONCE, Signer::H_SIGNATURE] as $name) {
                $value = $request->getServer()->get('HTTP_' . strtoupper(str_replace('-', '_', $name)));
                if (\is_string($value)) {
                    $headers[$name] = $value;
                }
            }
            $services->verifier()->verify(
                $method,
                (string) $request->getRequestUri(),
                $headers,
                $raw,
                (string) $request->getRemoteAddress(),
                $request->isHttps(),
                time(),
            );
            $body = $raw === '' ? [] : json_decode($raw, true);
            if (!\is_array($body)) {
                return self::json(400, ['error' => 'Bad Request: ожидается JSON-объект']);
            }

            return self::json(200, $fn($services, $body));
        } catch (AuthException $e) {
            AddMessage2Log(sprintf('[tasksync] отказ %d: %s', $e->status, $e->reason), 'dsefremov.tasksync');

            return self::json($e->status, ['error' => $e->getMessage()]);
        } catch (EnvelopeException|\InvalidArgumentException $e) {
            return self::json(400, ['error' => 'Bad Request: ' . $e->getMessage()]);
        } catch (\Throwable $e) {
            AddMessage2Log('[tasksync] ошибка эндпоинта: ' . $e->getMessage(), 'dsefremov.tasksync');

            return self::json(500, ['error' => 'Internal Server Error']);
        }
    }

    /** @param array<mixed> $data */
    private static function json(int $status, array $data): HttpResponse
    {
        $response = new HttpResponse();
        $response->setStatus($status);
        $response->addHeader('Content-Type', 'application/json; charset=UTF-8');
        $response->setContent((string) json_encode($data, JSON_UNESCAPED_UNICODE));

        return $response;
    }
}
