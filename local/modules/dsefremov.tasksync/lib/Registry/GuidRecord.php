<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Registry;

use Dsefremov\Tasksync\Clock\Hlc;

final readonly class GuidRecord
{
    public const STATE_ACTIVE = 'active';
    public const STATE_DELETED = 'deleted';

    public function __construct(
        public string $guid,
        public string $entityType,
        public ?int $localId,
        public string $originNode,
        public string $state,
        public ?Hlc $hlcDeleted,
        public ?Hlc $hlcRestored = null,
    ) {}

    public function isDeleted(): bool
    {
        return $this->state === self::STATE_DELETED;
    }
}
