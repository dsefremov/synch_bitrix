<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Entity\File;

/** Скачивание содержимого файла у пира по короткоживущей подписанной ссылке (ARCH 3.7) */
interface FileFetcher
{
    /** @throws \RuntimeException сеть, отказ пира, больше $maxBytes */
    public function fetch(string $guid, string $destPath, int $maxBytes): void;
}
