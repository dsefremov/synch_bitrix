<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Transport;

interface PeerClient
{
    /** @param 'receive'|'hello'|'capabilities'|'inventory'|'ready'|'request'|'buckets'|'bucket_items'|'resync' $action */
    public function call(string $action, ?string $body): PeerResponse;

    /**
     * Подписанный GET с двоичным ответом прямо в файл (содержимое файла, ARCH 3.7). $query — параметры
     * ссылки (guid, exp), входят в подписанный путь. Больше $maxBytes — обрыв, status 0.
     *
     * @param array<string, string> $query
     */
    public function download(string $action, array $query, string $destPath, int $maxBytes): PeerResponse;
}
