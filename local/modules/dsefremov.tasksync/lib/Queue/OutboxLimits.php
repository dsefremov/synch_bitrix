<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Queue;

/**
 * Срок хранения и лимит outbox (ARCH.md 3.13.3, оценки Архитектора, настраиваются опциями модуля):
 * необработанные записи — 14 суток, 100 000 строк или 500 МБ payload, что наступит раньше; предупреждение
 * при 80 %. Сверх лимита записи переходят на уровень 1 (список «грязных» GUID), а не теряются.
 */
final class OutboxLimits
{
    public const SENT_KEEP_SECONDS = 3 * 86400;
    public const CLOSED_KEEP_SECONDS = 30 * 86400;

    public function __construct(
        public readonly int $maxAgeSeconds = 14 * 86400,
        public readonly int $maxRows = 100_000,
        public readonly int $maxBytes = 500 * 1024 * 1024,
        public readonly float $warnRatio = 0.8,
    ) {}
}
