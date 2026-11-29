<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Clock;

/**
 * Гибридные логические часы (ARCH.md 3.3): время в мс, счётчик, узел. Строка `1764369000123-0-b24a`.
 * Порядок: время, затем счётчик, затем узел (узел различает только ничью; правило ничьей — в FieldResolver).
 */
final readonly class Hlc
{
    public function __construct(
        public int $wallMs,
        public int $counter,
        public string $node,
    ) {
        if ($wallMs < 0 || $counter < 0) {
            throw new \InvalidArgumentException('HLC: отрицательные компоненты');
        }
        if (preg_match('/^[a-z0-9_]{1,32}$/', $node) !== 1) {
            throw new \InvalidArgumentException('HLC: недопустимый узел');
        }
    }

    public static function parse(string $value): self
    {
        if (preg_match('/^(\d{1,15})-(\d{1,9})-([a-z0-9_]{1,32})$/', $value, $m) !== 1) {
            throw new \InvalidArgumentException('HLC: неверный формат');
        }

        return new self((int) $m[1], (int) $m[2], $m[3]);
    }

    public function __toString(): string
    {
        return $this->wallMs . '-' . $this->counter . '-' . $this->node;
    }

    /** <0, 0, >0 по времени и счётчику (без узла) */
    public function compareTime(self $other): int
    {
        return [$this->wallMs, $this->counter] <=> [$other->wallMs, $other->counter];
    }

    /** Полный порядок: время, счётчик, узел */
    public function compare(self $other): int
    {
        return $this->compareTime($other) ?: strcmp($this->node, $other->node) <=> 0;
    }
}
