<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Entity;

/**
 * Применение невозможно без вмешательства человека (лимит автосоздания, найденная сущность уже связана
 * с другим GUID). Конверт — failed, повтор не поможет; сигнал с кодом — в журнал.
 */
class PermanentApplyException extends \RuntimeException
{
    public function __construct(public readonly string $signalCode, string $message)
    {
        parent::__construct($message);
    }
}
