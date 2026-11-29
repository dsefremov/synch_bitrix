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
}
