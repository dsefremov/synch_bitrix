<?php

declare(strict_types=1);

namespace Efremoz\Newyear;

/**
 * Период показа эффектов: «ДД.ММ ЧЧ:ММ» — «ДД.ММ ЧЧ:ММ» без года, повторяется каждый год.
 * Чистая логика без зависимостей от ядра Битрикс (проверяется юнит-тестами вне портала).
 *
 * Период может переходить через Новый год (начало «позже» конца, например 01.12 — 15.01).
 * Конец включается целиком: «Скрыть после 15.01 23:59» значит до 15.01 23:59:59 включительно.
 */
final class Period
{
    /** Формат хранимого и вводимого значения. */
    public const PATTERN = '/^\s*(\d{1,2})\.(\d{1,2})\s+(\d{1,2}):(\d{2})\s*$/';

    /**
     * Разбор «ДД.ММ ЧЧ:ММ». Допускает «1.12 0:00». Возвращает [месяц, день, час, минута] или null.
     * 29.02 допустимо (год високосный не обязателен: в невисокосный год такой день просто не наступит).
     *
     * @return array{0:int,1:int,2:int,3:int}|null
     */
    public static function parse(string $value): ?array
    {
        if (preg_match(self::PATTERN, $value, $m) !== 1) {
            return null;
        }
        $day = (int) $m[1];
        $month = (int) $m[2];
        $hour = (int) $m[3];
        $minute = (int) $m[4];
        if ($month < 1 || $month > 12 || $hour > 23 || $minute > 59) {
            return null;
        }
        if (!checkdate($month, $day, 2000)) { // 2000 — високосный
            return null;
        }

        return [$month, $day, $hour, $minute];
    }

    /** Каноническая запись «ДД.ММ ЧЧ:ММ» или null, если значение некорректно. */
    public static function normalize(string $value): ?string
    {
        $p = self::parse($value);
        if ($p === null) {
            return null;
        }

        return sprintf('%02d.%02d %02d:%02d', $p[1], $p[0], $p[2], $p[3]);
    }

    /** Ключ момента внутри года (с точностью до минуты): ММДДЧЧММ как число, порядок совпадает с хронологией. */
    private static function key(int $month, int $day, int $hour, int $minute): int
    {
        return (($month * 100 + $day) * 100 + $hour) * 100 + $minute;
    }

    /**
     * Попадает ли момент $now (в часовом поясе, который у него задан) в период.
     * Некорректные границы → false (эффекты не показываются).
     */
    public static function contains(string $from, string $to, \DateTimeInterface $now): bool
    {
        $f = self::parse($from);
        $t = self::parse($to);
        if ($f === null || $t === null) {
            return false;
        }
        $start = self::key($f[0], $f[1], $f[2], $f[3]);
        $end = self::key($t[0], $t[1], $t[2], $t[3]);
        $cur = self::key((int) $now->format('n'), (int) $now->format('j'), (int) $now->format('G'), (int) $now->format('i'));

        if ($start <= $end) {
            return $cur >= $start && $cur <= $end;
        }

        return $cur >= $start || $cur <= $end; // период через Новый год
    }

    /**
     * Ближайший момент конца периода (включая последнюю секунду минуты «Скрыть после») не раньше $now.
     * Нужен браузеру, чтобы открытая вкладка убрала эффекты в момент окончания периода.
     */
    public static function nextEnd(string $to, \DateTimeImmutable $now): ?\DateTimeImmutable
    {
        $t = self::parse($to);
        if ($t === null) {
            return null;
        }
        $year = (int) $now->format('Y');
        for ($y = $year; $y <= $year + 8; $y++) { // 8 лет — запас на 29.02
            if (!checkdate($t[0], $t[1], $y)) {
                continue;
            }
            $end = $now->setDate($y, $t[0], $t[1])->setTime($t[2], $t[3], 59);
            if ($end >= $now) {
                return $end;
            }
        }

        return null;
    }
}
