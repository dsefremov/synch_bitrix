<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Transport;

use Dsefremov\Tasksync\Entity\File\FetchUnavailableException;
use Dsefremov\Tasksync\Entity\File\FileFetcher;

/**
 * Содержимое файла — по короткоживущей подписанной ссылке эндпоинта отправителя (ARCH 3.7):
 * GET …api.file&guid=…&exp=… — путь с параметрами подписан HMAC (метка времени, одноразовый nonce),
 * exp — не дольше TTL; эндпоинт отклоняет просроченную ссылку.
 */
final class PeerFileFetcher implements FileFetcher
{
    public const TTL = 300;

    /**
     * @param \Closure(): PeerClient $client
     * @param \Closure(): int $now секунды
     */
    public function __construct(
        private readonly \Closure $client,
        private readonly \Closure $now,
    ) {}

    public function fetch(string $guid, string $destPath, int $maxBytes): void
    {
        $r = ($this->client)()->download('file', ['guid' => $guid, 'exp' => (string) (($this->now)() + self::TTL)], $destPath, $maxBytes);
        if ($r->status === 0 || $r->status === 429 || $r->status >= 500) {
            throw new FetchUnavailableException(sprintf('файл %s: пир недоступен (HTTP %d %s)', $guid, $r->status, $r->error ?? ''));
        }
        if ($r->status !== 200) {
            throw new \RuntimeException(sprintf('файл %s не скачан: HTTP %d %s', $guid, $r->status, $r->error ?? ''));
        }
    }
}
