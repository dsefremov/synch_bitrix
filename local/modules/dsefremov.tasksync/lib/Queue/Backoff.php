<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Queue;

/** Пауза перед повтором (ARCH.md 3.4): 30 с · 2^(n−1), ±20 %, не больше 1 ч; после maxAttempts — dead */
final class Backoff
{
    /** @var callable(): float случайное число [0, 1) */
    private $random;

    public function __construct(
        private readonly int $baseSeconds = 30,
        private readonly int $capSeconds = 3600,
        private readonly float $jitter = 0.2,
        private readonly int $maxAttempts = 15,
        ?callable $random = null,
    ) {
        $this->random = $random ?? static fn(): float => mt_rand() / (mt_getrandmax() + 1);
    }

    /** @param int $attempt номер неудачной попытки, с 1 */
    public function delaySeconds(int $attempt): int
    {
        $raw = min($this->capSeconds, $this->baseSeconds * (2 ** min(max($attempt - 1, 0), 20)));
        $factor = 1 + $this->jitter * (2 * ($this->random)() - 1);

        return max(1, min($this->capSeconds, (int) round($raw * $factor)));
    }

    public function exhausted(int $attempts): bool
    {
        return $attempts >= $this->maxAttempts;
    }
}
