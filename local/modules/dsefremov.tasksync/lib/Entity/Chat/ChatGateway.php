<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Entity\Chat;

/** Сообщения чата задачи (#24, ADR-006/007): только чат задачи, системные не синхронизируются */
interface ChatGateway
{
    /**
     * @return array{TASK_ID: int, AUTHOR_ID: int, MESSAGE: string, DATE: string, SYSTEM: bool, DELETED: bool, FILE_IDS: list<int>}|null
     *         DATE — ISO 8601 UTC; FILE_IDS — файлы Диска во вложении; null — сообщения нет или оно не из чата задачи
     */
    public function get(int $messageId): ?array;

    /** Сообщение с меткой PARAMS[TASKSYNC_GUID] в чате задачи */
    public function findByMarker(int $taskId, string $guid): ?int;

    /**
     * От имени автора, дата — исходная (MESSAGE_DATE в формате сайта), метка — GUID. Автор уже участник задачи.
     * Файлы — локальные файлы Диска: в чат уходят их копии (как «прикрепить с Диска»).
     *
     * @param list<int> $fileIds
     */
    public function add(int $taskId, int $authorId, string $message, string $dateIso, string $guid, array $fileIds = []): int;

    public function update(int $messageId, string $message): void;

    public function delete(int $messageId): void;
}
