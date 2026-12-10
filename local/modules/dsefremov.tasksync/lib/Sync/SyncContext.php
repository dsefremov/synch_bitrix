<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Sync;

/**
 * Флаг подавления событий (ARCH.md 3.2, уровень 1): пока Applier применяет изменение со второго
 * стенда, обработчики событий tasks/im/disk модуля ничего не пишут в outbox.
 * Флаг живёт в процессе PHP: события tasks/im вызываются синхронно в том же запросе.
 */
final class SyncContext
{
    private static int $depth = 0;

    public static function isApplying(): bool
    {
        return self::$depth > 0;
    }

    /**
     * @template T
     *
     * @param callable(): T $apply
     *
     * @return T
     */
    public static function applying(callable $apply): mixed
    {
        ++self::$depth;
        try {
            return $apply();
        } finally {
            --self::$depth;
        }
    }

    private static int $readOnlyRefs = 0;

    /** Ссылки только читаются (сопоставление первичной выгрузки, ADR-024): без новых GUID и записей outbox */
    public static function refsReadOnly(): bool
    {
        return self::$readOnlyRefs > 0;
    }

    /**
     * @template T
     *
     * @param callable(): T $fn
     *
     * @return T
     */
    public static function readOnlyRefs(callable $fn): mixed
    {
        ++self::$readOnlyRefs;
        try {
            return $fn();
        } finally {
            --self::$readOnlyRefs;
        }
    }
}
