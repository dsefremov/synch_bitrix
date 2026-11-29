<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Tests\Support;

use Dsefremov\Tasksync\Entity\File\FileGateway;

/** Диск стенда: файлы — во временной папке; store — папка модуля, copy — копия в папку чата */
final class FakeFiles implements FileGateway
{
    /** @var array<int, array{NAME: string, MIME: string, PATH: string, FOLDER: string}> */
    public array $rows = [];
    private int $nextId = 500;
    private readonly string $dir;

    public function __construct()
    {
        $this->dir = sys_get_temp_dir() . '/tasksync-files-' . bin2hex(random_bytes(6));
        mkdir($this->dir);
    }

    public function __destruct()
    {
        foreach (glob($this->dir . '/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($this->dir);
    }

    /** Пользователь загрузил файл */
    public function upload(string $name, string $content, string $folder = 'user', string $mime = 'text/plain'): int
    {
        $id = $this->nextId++;
        $path = $this->dir . '/' . $id;
        file_put_contents($path, $content);
        $this->rows[$id] = ['NAME' => $name, 'MIME' => $mime, 'PATH' => $path, 'FOLDER' => $folder];

        return $id;
    }

    public function content(int $id): string
    {
        return (string) file_get_contents($this->rows[$id]['PATH']);
    }

    public function copy(int $id): int
    {
        return $this->upload($this->rows[$id]['NAME'], $this->content($id), 'chat', $this->rows[$id]['MIME']);
    }

    public function get(int $fileId): ?array
    {
        $f = $this->rows[$fileId] ?? null;
        if ($f === null) {
            return null;
        }
        clearstatcache(true, $f['PATH']);

        return ['NAME' => $f['NAME'], 'SIZE' => (int) filesize($f['PATH']), 'MIME' => $f['MIME'], 'PATH' => $f['PATH']];
    }

    public function findBySize(int $size, bool $attachableOnly = false): array
    {
        $out = [];
        foreach (array_keys($this->rows) as $id) {
            if (($this->get($id)['SIZE'] ?? -1) === $size && (!$attachableOnly || $this->rows[$id]['FOLDER'] === 'tasksync')) {
                $out[] = $id;
            }
        }

        return $out;
    }

    public function store(string $name, string $mime, string $tmpPath): int
    {
        return $this->upload($name, (string) file_get_contents($tmpPath), 'tasksync', $mime);
    }

    public function rename(int $fileId, string $name): void
    {
        $this->rows[$fileId]['NAME'] = $name;
    }

    public function replaceContent(int $fileId, string $tmpPath): void
    {
        file_put_contents($this->rows[$fileId]['PATH'], (string) file_get_contents($tmpPath));
    }
}
