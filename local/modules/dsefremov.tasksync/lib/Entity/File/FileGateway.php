<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Entity\File;

/** Файлы Диска (#25, ARCH 3.7): чтение для отправки, поиск дубля по размеру, запись полученного */
interface FileGateway
{
    /** @return array{NAME: string, SIZE: int, MIME: string, PATH: string}|null PATH — локальный путь к содержимому */
    public function get(int $fileId): ?array;

    /**
     * Файлы этого размера — кандидаты в дубли (хэш сверяет обработчик). attachableOnly — только те, что любой
     * сотрудник может прикрепить (папка модуля), для сопоставления входящего файла.
     *
     * @return list<int>
     */
    public function findBySize(int $size, bool $attachableOnly = false): array;

    /** Положить полученный файл в папку модуля на Диске */
    public function store(string $name, string $mime, string $tmpPath): int;

    public function rename(int $fileId, string $name): void;

    /** Новая версия содержимого */
    public function replaceContent(int $fileId, string $tmpPath): void;

    /**
     * Ключи линии файла (ADR-032): корневые b_file всех его версий — b_file_duplicate.ORIGINAL_ID, иначе сам
     * FILE_ID. Копия Диска (File::copyTo → CFile::CloneFile → CFile::AddDuplicate) делит их с исходником.
     *
     * @return list<int>
     */
    public function lineage(int $fileId): array;

    /**
     * Живые файлы Диска, текущее содержимое которых — из этих линий
     *
     * @param list<int> $keys
     *
     * @return list<int>
     */
    public function byLineage(array $keys): array;
}
