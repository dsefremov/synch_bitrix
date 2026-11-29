<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Entity\File;

use Dsefremov\Tasksync\Entity\ContentAddressedHandler;
use Dsefremov\Tasksync\Entity\GuidAwareHandler;
use Dsefremov\Tasksync\Entity\MatchingHandler;
use Dsefremov\Tasksync\Entity\PermanentApplyException;

/**
 * Файлы (#25, ARCH 3.7). В конверте только метаданные: имя, размер, MIME, sha256. Получатель сам скачивает
 * содержимое у отправителя по короткоживущей подписанной ссылке, проверяет размер и sha256 и кладёт файл
 * на Диск. Такой же файл (sha256 + размер) на стенде уже есть — он и получает GUID, ничего не качаем.
 * Больше лимита (100 МБ, настраивается) — failed с понятной причиной; задача и сообщение приходят без него.
 * Удаление файла не синхронизируется: открепление — изменение вложений задачи (ARCH 3.7).
 */
final class FileHandler implements MatchingHandler, GuidAwareHandler, ContentAddressedHandler
{
    public const TYPE = 'file';
    public const DEFAULT_MAX_BYTES = 100 * 1024 * 1024;
    public const SIGNAL_TOO_LARGE = 'file_too_large';

    /** @var array<string, string> путь|mtime|size → sha256 (в пределах запроса) */
    private array $hashes = [];

    public function __construct(
        private readonly FileGateway $files,
        private readonly FileFetcher $fetcher,
        private readonly int $maxBytes = self::DEFAULT_MAX_BYTES,
    ) {}

    public function type(): string
    {
        return self::TYPE;
    }

    public function schemaVersion(): int
    {
        return 1;
    }

    public function supportedSchemaVersions(): array
    {
        return [1];
    }

    public function snapshot(int $localId): ?array
    {
        $f = $this->files->get($localId);
        if ($f === null || !is_file($f['PATH'])) {
            return null;
        }

        return ['NAME' => $f['NAME'], 'SIZE' => $f['SIZE'], 'MIME' => $f['MIME'], 'SHA256' => $this->sha($f['PATH'])];
    }

    public function upgrade(int $fromVersion, array $fields): array
    {
        return $fields;
    }

    /** Дубль по содержимому: одинаковые файлы взаимозаменяемы — берём первый, ручного разрешения не нужно */
    public function match(array $fields): array
    {
        $size = \is_int($fields['SIZE'] ?? null) ? $fields['SIZE'] : -1;
        $sha = \is_string($fields['SHA256'] ?? null) ? $fields['SHA256'] : '';
        foreach ($this->files->findBySize($size, true) as $id) {
            $f = $this->files->get($id);
            if ($f !== null && is_file($f['PATH']) && $this->sha($f['PATH']) === $sha) {
                return [$id];
            }
        }

        return [];
    }

    public function sameContent(int $localId): array
    {
        $f = $this->files->get($localId);
        if ($f === null || !is_file($f['PATH'])) {
            return [];
        }
        $sha = $this->sha($f['PATH']);
        $out = [];
        foreach ($this->files->findBySize($f['SIZE']) as $id) {
            $o = $id === $localId ? null : $this->files->get($id);
            if ($o !== null && is_file($o['PATH']) && $this->sha($o['PATH']) === $sha) {
                $out[] = $id;
            }
        }

        return $out;
    }

    public function applyNew(string $guid, array $fields): int
    {
        $tmp = $this->download($guid, $fields);
        try {
            return $this->files->store(
                \is_string($fields['NAME'] ?? null) && $fields['NAME'] !== '' ? $fields['NAME'] : 'file',
                \is_string($fields['MIME'] ?? null) ? $fields['MIME'] : 'application/octet-stream',
                $tmp,
            );
        } finally {
            @unlink($tmp);
        }
    }

    public function apply(?int $localId, array $fields): int
    {
        throw new \LogicException('файл применяется через applyNew/applyExisting (нужен GUID для скачивания)');
    }

    public function applyExisting(string $guid, int $localId, array $fields): int
    {
        $current = $this->files->get($localId);
        if ($current === null) {
            return $this->applyNew($guid, $fields + ['NAME' => 'file']);
        }
        if (\is_string($fields['NAME'] ?? null) && $fields['NAME'] !== '' && $fields['NAME'] !== $current['NAME']) {
            $this->files->rename($localId, $fields['NAME']);
        }
        if (\is_string($fields['SHA256'] ?? null) && $fields['SHA256'] !== $this->sha($current['PATH'])) {
            // новая версия содержимого (правка документа на Диске): тот же файл, качаем заново
            $tmp = $this->download($guid, $fields + ['SIZE' => $current['SIZE']]);
            try {
                $this->files->replaceContent($localId, $tmp);
            } finally {
                @unlink($tmp);
            }
        }

        return $localId;
    }

    public function setFields(): array
    {
        return [];
    }

    public function delete(int $localId): void
    {
        // открепление, а не удаление с Диска (ARCH 3.7)
    }

    public function restore(int $localId): bool
    {
        return $this->files->get($localId) !== null;
    }

    public function dependencies(array $fields): array
    {
        return [];
    }

    /** Путь к содержимому для подписанной ссылки эндпоинта */
    public function pathOf(int $localId): ?string
    {
        $f = $this->files->get($localId);

        return $f !== null && is_file($f['PATH']) ? $f['PATH'] : null;
    }

    public function maxBytes(): int
    {
        return $this->maxBytes;
    }

    /**
     * @param array<string, mixed> $fields
     *
     * @return string временный файл с проверенным содержимым
     */
    private function download(string $guid, array $fields): string
    {
        $size = \is_int($fields['SIZE'] ?? null) ? $fields['SIZE'] : 0;
        $name = \is_string($fields['NAME'] ?? null) ? $fields['NAME'] : $guid;
        if ($size > $this->maxBytes) {
            throw new PermanentApplyException(self::SIGNAL_TOO_LARGE, sprintf(
                'файл «%s» (%s): %d байт больше лимита %d — не перенесён, задача и сообщения синхронизируются без него',
                $name,
                $guid,
                $size,
                $this->maxBytes,
            ));
        }
        $tmp = (string) tempnam(sys_get_temp_dir(), 'tasksync-');
        try {
            $this->fetcher->fetch($guid, $tmp, $this->maxBytes);
            clearstatcache(true, $tmp);
            $sha = hash_file('sha256', $tmp);
            if (filesize($tmp) !== $size || $sha !== ($fields['SHA256'] ?? null)) {
                throw new \RuntimeException(sprintf('файл %s: размер или sha256 не совпали — повторим', $guid));
            }
        } catch (\Throwable $e) {
            @unlink($tmp);

            throw $e;
        }

        return $tmp;
    }

    private function sha(string $path): string
    {
        clearstatcache(true, $path);
        $key = $path . '|' . (int) filemtime($path) . '|' . (int) filesize($path);

        return $this->hashes[$key] ??= (string) hash_file('sha256', $path);
    }
}
