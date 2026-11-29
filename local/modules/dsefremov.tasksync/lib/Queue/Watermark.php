<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Queue;

/** Водяной знак по сплошному префиксу (ARCH.md 3.13.2): дыра в seq останавливает сдвиг */
final class Watermark
{
    /** @param iterable<int> $seqs обработанные seq (любой порядок, дубли допустимы) */
    public static function advance(int $current, iterable $seqs): int
    {
        $set = [];
        foreach ($seqs as $seq) {
            if ($seq > $current) {
                $set[$seq] = true;
            }
        }
        while (isset($set[$current + 1])) {
            ++$current;
        }

        return $current;
    }
}
