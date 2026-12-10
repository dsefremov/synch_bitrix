<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Entity\File;

/** Пир недоступен (сеть, 5xx, 429): скачивание подождёт без расхода попыток (ADR-019), как waiting_dep */
final class FetchUnavailableException extends \RuntimeException {}
