<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Sync;

/** Ссылка на кандидата нерешённой пары первичной выгрузки (ARCH 3.12.6, ADR-024): изменение ждёт решения */
final class PendingMatchException extends \RuntimeException {}
