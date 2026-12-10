<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Entity\File;

/** Скачивание содержимого файла у пира по короткоживущей подписанной ссылке (ARCH 3.7) */
interface FileFetcher
{
    /**
     * Содержимое пишется потоком в $destPath (не в память).
     *
     * @throws FetchUnavailableException сеть, 5xx, 429 — пир недоступен
     * @throws \RuntimeException отказ пира (4xx), больше $maxBytes
     */
    public function fetch(string $guid, string $destPath, int $maxBytes): void;
}
