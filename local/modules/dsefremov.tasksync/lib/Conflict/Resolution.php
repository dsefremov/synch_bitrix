<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Conflict;

enum Resolution: string
{
    /** входящее значение применяется */
    case ApplyRemote = 'apply_remote';
    /** остаётся локальное значение */
    case KeepLocal = 'keep_local';
    /** значения совпадают — делать нечего */
    case Same = 'same';
}
