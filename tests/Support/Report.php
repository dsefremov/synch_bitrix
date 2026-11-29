<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Tests\Support;

use PHPUnit\Framework\Assert;

/** Доступ к вложенным значениям отчётов (array<string, mixed>) с проверкой типа */
final class Report
{
    /** @param array<mixed> $report */
    public static function get(array $report, string|int ...$path): mixed
    {
        $value = $report;
        foreach ($path as $key) {
            Assert::assertIsArray($value, 'путь ' . implode('.', $path));
            Assert::assertArrayHasKey($key, $value, 'путь ' . implode('.', $path));
            $value = $value[$key];
        }

        return $value;
    }

    /** @param array<mixed> $report */
    public static function int(array $report, string|int ...$path): int
    {
        $value = self::get($report, ...$path);
        Assert::assertIsInt($value);

        return $value;
    }

    /**
     * @param array<mixed> $report
     *
     * @return array<mixed>
     */
    public static function arr(array $report, string|int ...$path): array
    {
        $value = self::get($report, ...$path);
        Assert::assertIsArray($value);

        return $value;
    }

    /**
     * Сумма поля по всем типам отчёта
     *
     * @param array<mixed> $report
     */
    public static function sum(array $report, string $field): int
    {
        $total = 0;
        foreach (self::arr($report, 'types') as $counts) {
            Assert::assertIsArray($counts);
            $v = $counts[$field] ?? 0;
            Assert::assertIsInt($v);
            $total += $v;
        }

        return $total;
    }
}
