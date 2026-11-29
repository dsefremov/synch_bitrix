<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Clock;

/** Метка события слишком далеко в будущем (ARCH.md 3.3, #18): событие отклоняется */
final class FutureEventException extends \RuntimeException {}
