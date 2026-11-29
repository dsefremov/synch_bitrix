<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Entity;

/**
 * Ссылки между сущностями — только GUID (#13, ARCH 3.12). Обработчик задачи переводит локальные ID
 * пользователей, групп и родительской задачи в GUID и обратно.
 */
interface RefResolver
{
    /**
     * GUID локальной сущности. Сущность, ещё не известная модулю, получает GUID и ставится в outbox
     * раньше ссылающейся на неё (зависимости уходят первыми). null — сущность не синхронизируется
     * (системный пользователь, нет обработчика, ID ≤ 0).
     */
    public function guidOf(string $entityType, int $localId): ?string;

    /** Локальный ID по GUID; null — сущности здесь нет (или она удалена) */
    public function localIdOf(string $guid): ?int;

    /**
     * Обработчик сам изменил другую синхронизируемую сущность при применении (автор сообщения стал
     * наблюдателем задачи, ADR-007): изменение уходит пиру обычной записью outbox.
     */
    public function changed(string $entityType, int $localId): void;
}
