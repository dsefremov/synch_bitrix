<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Initial;

/** Откат транзакции пробного прогона: отчёт выносится наружу, записи в БД — нет */
final class DryRunRollback extends \RuntimeException
{
    /** @param array<string, mixed> $report */
    public function __construct(public readonly array $report)
    {
        parent::__construct('dry-run');
    }
}
