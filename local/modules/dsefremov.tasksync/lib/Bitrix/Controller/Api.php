<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Bitrix\Controller;

use Bitrix\Main\Engine\Controller;
use Bitrix\Main\HttpResponse;
use Dsefremov\Tasksync\Bitrix\ServiceFactory;
use Dsefremov\Tasksync\Sync\Endpoint;
use Dsefremov\Tasksync\Transport\Signer;

/**
 * Эндпоинт обмена между стендами (#14–#16):
 *   POST …/ajax.php?action=dsefremov:tasksync.api.receive       пачка конвертов
 *   POST …/ajax.php?action=dsefremov:tasksync.api.hello         hello ↔ hello
 *   GET  …/ajax.php?action=dsefremov:tasksync.api.capabilities  типы и версии схемы
 *   GET  …/ajax.php?action=dsefremov:tasksync.api.file&guid=…&exp=…  содержимое файла (#25)
 * Штатные префильтры (сессия, CSRF) сняты: доступ только по подписи HMAC, HTTPS и списку IP.
 * Каждое действие — одна строка `return $this->dispatch('<имя>')`; подпись проверяется в начале
 * Endpoint::handle до разбора тела (ADR-010), ответ на отказ — только 401/403 без деталей.
 * Набор действий = Endpoint::ROUTES = configureActions() (тест EndpointTest).
 */
final class Api extends Controller
{
    protected function getDefaultPreFilters(): array
    {
        return [];
    }

    public function configureActions(): array
    {
        // список действий один — Endpoint::ROUTES
        return array_map(static fn(): array => ['prefilters' => [], 'postfilters' => []], Endpoint::ROUTES);
    }

    public function receiveAction(): HttpResponse
    {
        return $this->dispatch('receive');
    }

    public function helloAction(): HttpResponse
    {
        return $this->dispatch('hello');
    }

    public function capabilitiesAction(): HttpResponse
    {
        return $this->dispatch('capabilities');
    }

    public function fileAction(): HttpResponse
    {
        return $this->dispatch('file');
    }

    public function inventoryAction(): HttpResponse
    {
        return $this->dispatch('inventory');
    }

    public function readyAction(): HttpResponse
    {
        return $this->dispatch('ready');
    }

    public function requestAction(): HttpResponse
    {
        return $this->dispatch('request');
    }

    public function bucketsAction(): HttpResponse
    {
        return $this->dispatch('buckets');
    }

    public function itemsAction(): HttpResponse
    {
        return $this->dispatch('items');
    }

    public function resyncAction(): HttpResponse
    {
        return $this->dispatch('resync');
    }

    /** Общая для всех действий процедура: проверка подписи и работа — внутри Endpoint::handle */
    private function dispatch(string $action): HttpResponse
    {
        $request = $this->getRequest();
        try {
            $services = ServiceFactory::get();
            $headers = [];
            foreach ([Signer::H_KEY_ID, Signer::H_TIMESTAMP, Signer::H_NONCE, Signer::H_SIGNATURE] as $name) {
                $value = $request->getServer()->get('HTTP_' . strtoupper(str_replace('-', '_', $name)));
                if (\is_string($value)) {
                    $headers[$name] = $value;
                }
            }
            $endpoint = new Endpoint($services->node, $services->verifier());
            $result = $endpoint->handle(
                $action,
                (string) $request->getRequestMethod(),
                (string) $request->getRequestUri(),
                $headers,
                (string) $request->getInput(),
                (string) $request->getRemoteAddress(),
                $request->isHttps(),
                time(),
            );
            foreach ($endpoint->log as $line) {
                AddMessage2Log('[tasksync] ' . $line, 'dsefremov.tasksync');
            }

            if (isset($result['file'])) {
                // поток, а не содержимое в памяти (ADR-022); пик памяти — в курсор для диагностики
                $node = $services->node;

                return new FileStreamResponse($result['file'], static function (int $bytes, int $peak) use ($node): void {
                    $node->cursors->set('file_stream_last_bytes', $bytes);
                    $node->cursors->set('file_stream_peak_memory', $peak);
                    AddMessage2Log(sprintf('[tasksync] файл отдан потоком: %d байт, пик памяти %.1f МБ', $bytes, $peak / 1048576), 'dsefremov.tasksync');
                });
            }

            return self::json($result['status'], $result['body']);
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
