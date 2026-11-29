<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Conflict;

use Dsefremov\Tasksync\Clock\Hlc;

/** Значение поля с меткой последней правки (FIELD_STATE) */
final readonly class FieldVersion
{
    public function __construct(
        public string $valueHash,
        public Hlc $hlc,
        /** метка версии, которую заменила эта (локальная) правка */
        public ?Hlc $base = null,
    ) {}

    public static function of(mixed $value, Hlc $hlc): self
    {
        return new self(self::hash($value), $hlc);
    }

    /** Входящая версия правилась после нашей базы — значит, правки действительно параллельные */
    public function concurrentWith(self $remote): bool
    {
        return $this->base === null || $remote->hlc->compare($this->base) > 0;
    }

    public static function hash(mixed $value): string
    {
        return hash('sha256', json_encode($value, JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR));
    }
}
