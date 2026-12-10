<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Entity\Reminder;

/**
 * Нормальная форма набора напоминаний (ADR-034): ключи remindBy, remindVia, recipient, nextRemindTs, rrule, before.
 * Время «за N до крайнего срока» и повторяющегося напоминания ядро вычисляет само (от срока и правила) — в форме
 * его нет, иначе смена срока или срабатывание давали бы правку набора на каждом стенде.
 */
final class ReminderItems
{
    public const KEYS = ['remindBy', 'remindVia', 'recipient', 'nextRemindTs', 'rrule', 'before'];

    /**
     * @param list<array<string, mixed>>|array<mixed> $items
     *
     * @return list<array<string, mixed>>
     */
    public static function normalize(array $items): array
    {
        $out = [];
        foreach ($items as $item) {
            if (!\is_array($item)) {
                continue;
            }
            $by = \is_string($item['remindBy'] ?? null) ? $item['remindBy'] : null;
            $before = \is_int($item['before'] ?? null) && $item['before'] > 0 ? $item['before'] : null;
            $rrule = \is_array($item['rrule'] ?? null) && $item['rrule'] !== [] ? self::sortDeep($item['rrule']) : null;
            $ts = \is_int($item['nextRemindTs'] ?? null) ? $item['nextRemindTs'] : null;
            if (($by === 'deadline' && $before !== null) || ($by === 'recurring' && $rrule !== null)) {
                $ts = null; // вычисляет ядро получателя
            }
            $out[] = [
                'remindBy' => $by,
                'remindVia' => \is_string($item['remindVia'] ?? null) ? $item['remindVia'] : null,
                'recipient' => \is_string($item['recipient'] ?? null) ? $item['recipient'] : null,
                'nextRemindTs' => $ts,
                'rrule' => $rrule,
                'before' => $before,
            ];
        }
        usort($out, static fn(array $a, array $b): int => strcmp((string) json_encode($a), (string) json_encode($b)));

        return $out;
    }

    /** @param list<array<string, mixed>> $items нормализованный набор */
    public static function hash(array $items): string
    {
        return sha1((string) json_encode($items));
    }

    /**
     * @param array<mixed> $a
     *
     * @return array<mixed>
     */
    private static function sortDeep(array $a): array
    {
        if (!array_is_list($a)) {
            ksort($a);
        }
        foreach ($a as $k => $v) {
            if (\is_array($v)) {
                $a[$k] = self::sortDeep($v);
            }
        }

        return $a;
    }
}
