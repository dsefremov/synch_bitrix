<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Queue;

final readonly class OutboxEntry
{
    public function __construct(
        public int $id,
        public ?int $seq,
        public ?string $eventId,
        public string $entityType,
        public string $guid,
        public string $op,
        public ?string $payload,
        public string $status,
        public int $attempts,
        public ?int $actorId = null,
    ) {}

    public function isFrozen(): bool
    {
        return $this->payload !== null;
    }
}
