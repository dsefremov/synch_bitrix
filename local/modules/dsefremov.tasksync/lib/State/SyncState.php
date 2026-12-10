<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\State;

final readonly class SyncState
{
    public function __construct(
        public int $localVersion,
        public int $peerVersionSeen,
        public ?string $lastSyncedHash,
    ) {}
}
