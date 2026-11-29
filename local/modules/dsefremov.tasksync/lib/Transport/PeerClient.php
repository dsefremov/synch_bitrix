<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Transport;

interface PeerClient
{
    /** @param 'receive'|'hello'|'capabilities' $action */
    public function call(string $action, ?string $body): PeerResponse;
}
