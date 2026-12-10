<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Sync;

/** Стенды считают главными разные узлы: ничья по HLC разрешилась бы по-разному (ADR-013) */
final class PrimaryNodeMismatchException extends \RuntimeException
{
    public function __construct(public readonly string $ours, public readonly string $theirs)
    {
        parent::__construct('primary_node mismatch');
    }
}
