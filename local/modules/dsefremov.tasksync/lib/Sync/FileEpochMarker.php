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

    public const DEFAULT_RELATIVE = '/upload/dsefremov.tasksync/epoch.json';

    public static function defaultPath(string $documentRoot): string
    {
        return rtrim($documentRoot, '/') . self::DEFAULT_RELATIVE;
    }

    /**
     * Метка под DOCUMENT_ROOT попадает в бэкап файлов сайта: восстановление «БД + файлы» вернёт и её, и стенд сам
     * откат не увидит (останется только обнаружение пиром по счётчикам). null — путь вне DOCUMENT_ROOT.
     */
    public static function backupWarning(string $path, string $documentRoot): ?string
    {
        if (trim($documentRoot) === '') {
            return null;
        }
        $root = self::normalize($documentRoot);
        $file = self::normalize($path);
        if ($file !== $root && !str_starts_with($file, $root === '/' ? '/' : $root . '/')) {
            return null;
        }

        return sprintf('метка эпохи %s лежит под DOCUMENT_ROOT (%s) и попадёт в бэкап файлов сайта: восстановление из бэкапа стенд сам не увидит. Задайте epoch_marker_path вне бэкапа БД и файлов', $path, $documentRoot);
    }

    private static function normalize(string $path): string
    {
        $out = [];
        foreach (explode('/', str_replace('\\', '/', $path)) as $part) {
            if ($part === '' || $part === '.') {
                continue;
            }
            if ($part === '..') {
                array_pop($out);
                continue;
            }
            $out[] = $part;
        }

        return '/' . implode('/', $out);
    }
}
