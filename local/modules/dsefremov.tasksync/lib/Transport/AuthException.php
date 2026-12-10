<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Transport;

/**
 * Отказ в доступе. Наружу уходит только статус и общий текст; причина (reason) — для журнала
 * получателя, без деталей подписи в ответе (#16).
 */
final class AuthException extends \RuntimeException
{
    public function __construct(public readonly int $status, public readonly string $reason)
    {
        parent::__construct($status === 403 ? 'Forbidden' : 'Unauthorized');
    }
}
