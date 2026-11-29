<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Entity;

/**
 * Обработчик, которому при создании нужен GUID сущности: метка на стороне портала (PARAMS[TASKSYNC_GUID]
 * сообщения, ADR-007) — повторная доставка после сбоя находит уже созданное, а не плодит дубль.
 */
interface GuidAwareHandler extends EntityHandler
{
    /** @param array<string, mixed> $fields */
    public function applyNew(string $guid, array $fields): int;

    /**
     * Обновление существующей; GUID нужен, например, файлу — скачать новую версию содержимого.
     *
     * @param array<string, mixed> $fields только поля, которые нужно записать
     */
    public function applyExisting(string $guid, int $localId, array $fields): int;
}
