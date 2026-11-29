<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Bitrix\Disk;

use Bitrix\Disk\Driver;
use Bitrix\Disk\File;
use Bitrix\Disk\Folder;
use Bitrix\Disk\Internals\ObjectTable;
use Bitrix\Disk\SystemUser;
use Bitrix\Main\Application;
use Dsefremov\Tasksync\Bitrix\ActingUser;
use Dsefremov\Tasksync\Entity\File\FileGateway;

/**
 * Файлы Диска (#25, ARCH 3.7). Полученные файлы — в папке модуля на «Общем диске» (сотрудники её читают:
 * прикрепить к задаче и скопировать в чат может любой участник). Дубли по sha256 ищем среди файлов этой
 * папки (attachableOnly) или, для копий в чатах и вложений задач, — среди всех файлов с тем же размером.
 */
final class FileGatewayBitrix implements FileGateway
{
    public const COMMON_STORAGE = 'shared_files_s1';
    public const FOLDER = 'Синхронизация задач';

    public function get(int $fileId): ?array
    {
        $f = $fileId > 0 ? File::loadById($fileId) : null;
        if (!$f instanceof File || $f->isDeleted()) {
            return null;
        }
        $b = \CFile::GetFileArray($f->getFileId());
        if (!\is_array($b)) {
            return null;
        }
        $path = (string) \CFile::GetPath($f->getFileId());

        return [
            'NAME' => (string) $f->getName(),
            'SIZE' => (int) $f->getSize(),
            'MIME' => (string) ($b['CONTENT_TYPE'] ?? 'application/octet-stream'),
            'PATH' => str_starts_with($path, '/') ? $_SERVER['DOCUMENT_ROOT'] . $path : $path,
        ];
    }

    public function findBySize(int $size, bool $attachableOnly = false): array
    {
        if ($size < 0) {
            return [];
        }
        $where = 'TYPE = ' . ObjectTable::TYPE_FILE . ' AND SIZE = ' . $size . ' AND DELETED_TYPE = 0';
        if ($attachableOnly) {
            $folder = $this->folder(false);
            if ($folder === null) {
                return [];
            }
            $where .= ' AND PARENT_ID = ' . (int) $folder->getId();
        }
        $ids = [];
        foreach (Application::getConnection()->query('SELECT ID FROM b_disk_object WHERE ' . $where . ' ORDER BY ID LIMIT 50')->fetchAll() as $row) {
            $ids[] = (int) $row['ID'];
        }

        return $ids;
    }

    public function store(string $name, string $mime, string $tmpPath): int
    {
        $folder = $this->folder(true) ?? throw new \RuntimeException('нет папки модуля на Диске');
        $arr = \CFile::MakeFileArray($tmpPath, $mime);
        if (!\is_array($arr)) {
            throw new \RuntimeException('не прочитать полученный файл');
        }
        $arr['name'] = $name;
        $file = $folder->uploadFile($arr, ['NAME' => $name, 'CREATED_BY' => ActingUser::techUserId()], [], true);
        if (!$file instanceof File) {
            throw new \RuntimeException('Диск: ' . implode('; ', array_map(static fn($e): string => (string) $e->getMessage(), $folder->getErrors())));
        }

        return (int) $file->getId();
    }

    public function rename(int $fileId, string $name): void
    {
        $f = File::loadById($fileId);
        if ($f instanceof File && !$f->rename($name, true)) {
            throw new \RuntimeException('Диск: не переименовать файл #' . $fileId);
        }
    }

    public function replaceContent(int $fileId, string $tmpPath): void
    {
        $f = File::loadById($fileId);
        $arr = \CFile::MakeFileArray($tmpPath);
        if (!$f instanceof File || !\is_array($arr)) {
            throw new \RuntimeException('Диск: нет файла #' . $fileId);
        }
        $arr['name'] = $f->getName();
        if ($f->uploadVersion($arr, ActingUser::techUserId()) === null) {
            throw new \RuntimeException('Диск: новая версия файла #' . $fileId . ' не сохранена');
        }
    }

    private function folder(bool $create): ?Folder
    {
        $storage = Driver::getInstance()->getStorageByCommonId(self::COMMON_STORAGE);
        $root = $storage?->getRootObject();
        if (!$root instanceof Folder) {
            return null;
        }
        $folder = $root->getChild(['=NAME' => self::FOLDER, 'TYPE' => ObjectTable::TYPE_FOLDER]);
        if ($folder instanceof Folder || !$create) {
            return $folder instanceof Folder ? $folder : null;
        }
        $folder = $root->addSubFolder(['NAME' => self::FOLDER, 'CREATED_BY' => SystemUser::SYSTEM_USER_ID]);

        return $folder instanceof Folder ? $folder : null;
    }
}
