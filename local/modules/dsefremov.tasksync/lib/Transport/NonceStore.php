<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Transport;

interface NonceStore
{
    /** Запомнить nonce; false — уже был (повтор запроса) */
    public function remember(string $keyId, string $nonce, int $now): bool;

    public function purge(int $olderThan): int;
}
