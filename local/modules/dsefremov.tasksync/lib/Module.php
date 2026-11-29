<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync;

final class Module
{
    public const ID = 'dsefremov.tasksync';

    /** Версия конверта сообщений между стендами (ARCH.md 3.10). */
    public const ENVELOPE_SCHEMA = 'tasksync.envelope/1';
}
