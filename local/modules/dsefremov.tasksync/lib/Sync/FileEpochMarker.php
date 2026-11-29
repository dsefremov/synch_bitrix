<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Sync;

/** Метка эпохи в файле (JSON, без секретов); каталог создаётся при первой записи */
final class FileEpochMarker implements EpochMarker
{
    public function __construct(private readonly string $path) {}

    public function read(): ?array
    {
        if (!is_file($this->path)) {
            return null;
        }
        $d = json_decode((string) file_get_contents($this->path), true);

        return \is_array($d) && \is_int($d['epoch'] ?? null) && \is_int($d['out_seq'] ?? null) ? ['epoch' => $d['epoch'], 'out_seq' => $d['out_seq']] : null;
    }

    public function write(array $data): void
    {
        $dir = \dirname($this->path);
        if (!is_dir($dir)) {
            @mkdir($dir, 0o775, true);
        }
        $tmp = $this->path . '.tmp';
        if (@file_put_contents($tmp, json_encode($data, JSON_THROW_ON_ERROR)) !== false) {
            @rename($tmp, $this->path);
        }
    }

    public function clear(): void
    {
        if (is_file($this->path)) {
            @unlink($this->path);
        }
    }
}
