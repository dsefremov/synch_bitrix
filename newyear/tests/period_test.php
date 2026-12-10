<?php

declare(strict_types=1);

/**
 * Юнит-проверки чистой логики периода показа (без ядра Битрикс и без phpunit):
 *   php newyear/tests/period_test.php
 */

require __DIR__ . '/../local/modules/efremoz.newyear/lib/Period.php';

use Efremoz\Newyear\Period;

$fail = 0;
$total = 0;
$check = static function (string $name, $actual, $expected) use (&$fail, &$total): void {
    $total++;
    if ($actual !== $expected) {
        $fail++;
        fwrite(STDERR, "FAIL {$name}: ожидалось " . var_export($expected, true) . ', получено ' . var_export($actual, true) . "\n");
    }
};
$at = static fn (string $s, string $tz = 'Europe/Moscow'): DateTimeImmutable => new DateTimeImmutable($s, new DateTimeZone($tz));

// разбор и нормализация
$check('parse ok', Period::parse('01.12 00:00'), [12, 1, 0, 0]);
$check('parse short', Period::normalize('1.2 3:04'), '01.02 03:04');
$check('parse spaces', Period::normalize('  15.01   23:59 '), '15.01 23:59');
foreach (['', '15.01', '15.01 24:00', '15.01 23:60', '32.01 10:00', '00.01 10:00', '15.13 10:00', '15.00 10:00', '31.04 10:00', '15.01.2027 10:00', 'abc', '15-01 10:00', "15.01 10:00\n;DROP"] as $bad) {
    $check('parse bad ' . $bad, Period::parse($bad), null);
}
$check('29.02 допустимо', Period::normalize('29.02 12:00'), '29.02 12:00');

// период через Новый год: 01.12 00:00 — 15.01 23:59
$f = '01.12 00:00';
$t = '15.01 23:59';
$cases = [
    ['2026-12-01 00:00:00', true],
    ['2026-11-30 23:59:59', false],
    ['2026-11-30 23:59:00', false],
    ['2026-12-10 11:00:00', true],
    ['2026-12-31 23:59:59', true],
    ['2027-01-01 00:00:00', true],
    ['2027-01-15 23:59:00', true],
    ['2027-01-15 23:59:59', true],
    ['2027-01-16 00:00:00', false],
    ['2027-07-01 12:00:00', false],
];
foreach ($cases as [$when, $exp]) {
    $check("через НГ {$when}", Period::contains($f, $t, $at($when)), $exp);
}

// период внутри одного года: 10.03 08:30 — 20.03 18:45
$cases = [
    ['2027-03-10 08:29:59', false],
    ['2027-03-10 08:30:00', true],
    ['2027-03-15 00:00:00', true],
    ['2027-03-20 18:45:59', true],
    ['2027-03-20 18:46:00', false],
    ['2027-12-31 23:59:00', false],
    ['2027-01-01 00:00:00', false],
];
foreach ($cases as [$when, $exp]) {
    $check("в году {$when}", Period::contains('10.03 08:30', '20.03 18:45', $at($when)), $exp);
}

// весь год и одна минута
$check('весь год: 01.01 00:00', Period::contains('01.01 00:00', '31.12 23:59', $at('2027-01-01 00:00:00')), true);
$check('весь год: 31.12 23:59', Period::contains('01.01 00:00', '31.12 23:59', $at('2027-12-31 23:59:59')), true);
$check('одна минута: внутри', Period::contains('05.05 05:05', '05.05 05:05', $at('2027-05-05 05:05:30')), true);
$check('одна минута: снаружи', Period::contains('05.05 05:05', '05.05 05:05', $at('2027-05-05 05:06:00')), false);

// високосный год не ломает сравнение
$check('29.02 високосный', Period::contains('28.02 00:00', '01.03 00:00', $at('2028-02-29 12:00:00')), true);

// некорректные границы: ничего не показываем
$check('bad from', Period::contains('xx', '15.01 23:59', $at('2026-12-10 12:00:00')), false);
$check('bad to', Period::contains('01.12 00:00', '', $at('2026-12-10 12:00:00')), false);

// часовой пояс: один и тот же момент, разные пояса. 15.01 20:30 UTC = 15.01 23:30 МСК = 16.01 02:30 Владивосток(+10 → 06:30)
$utc = new DateTimeImmutable('2027-01-15 20:30:00', new DateTimeZone('UTC'));
$check('tz Москва внутри', Period::contains($f, $t, $utc->setTimezone(new DateTimeZone('Europe/Moscow'))), true);
$check('tz Владивосток снаружи', Period::contains($f, $t, $utc->setTimezone(new DateTimeZone('Asia/Vladivostok'))), false);
$check('tz Нью-Йорк внутри', Period::contains($f, $t, $utc->setTimezone(new DateTimeZone('America/New_York'))), true);
$utc2 = new DateTimeImmutable('2026-11-30 21:00:00', new DateTimeZone('UTC')); // 00:00 1 декабря по Москве
$check('tz граница старта МСК', Period::contains($f, $t, $utc2->setTimezone(new DateTimeZone('Europe/Moscow'))), true);
$check('tz граница старта UTC', Period::contains($f, $t, $utc2), false);

// nextEnd: момент окончания (последняя секунда минуты «Скрыть после»), абсолютный timestamp
$e = Period::nextEnd($t, $at('2026-12-10 12:00:00'));
$check('nextEnd из декабря', $e?->format('Y-m-d H:i:s'), '2027-01-15 23:59:59');
$e = Period::nextEnd($t, $at('2027-01-10 12:00:00'));
$check('nextEnd в январе', $e?->format('Y-m-d H:i:s'), '2027-01-15 23:59:59');
$e = Period::nextEnd($t, $at('2027-01-15 23:59:30'));
$check('nextEnd внутри последней минуты', $e?->format('Y-m-d H:i:s'), '2027-01-15 23:59:59');
$e = Period::nextEnd($t, $at('2027-01-16 00:00:00'));
$check('nextEnd после конца', $e?->format('Y-m-d H:i:s'), '2028-01-15 23:59:59');
$e = Period::nextEnd('29.02 10:00', $at('2026-12-10 12:00:00'));
$check('nextEnd 29.02', $e?->format('Y-m-d H:i:s'), '2028-02-29 10:00:59');
$check('nextEnd bad', Period::nextEnd('xx', $at('2026-12-10 12:00:00')), null);
$check('nextEnd tz', Period::nextEnd($t, $at('2026-12-10 12:00:00', 'Asia/Vladivostok'))?->getTimestamp(), (new DateTimeImmutable('2027-01-15 23:59:59', new DateTimeZone('Asia/Vladivostok')))->getTimestamp());

echo $fail === 0 ? "OK: {$total} проверок\n" : "ПРОВАЛЕНО: {$fail} из {$total}\n";
exit($fail === 0 ? 0 : 1);
