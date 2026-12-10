<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Envelope;

/** Невалидный пакет: получатель отвечает failed без повторов (ARCH.md 3.4, 4xx) */
final class EnvelopeException extends \InvalidArgumentException {}
