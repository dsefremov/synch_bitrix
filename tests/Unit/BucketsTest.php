<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Tests\Unit;

use Dsefremov\Tasksync\Sync\Buckets;
use PHPUnit\Framework\TestCase;

final class BucketsTest extends TestCase
{
    public function testAdd64WrapsModulo2Pow64AndIsOrderIndependent(): void
    {
        self::assertSame('0000000000000000', Buckets::add64('ffffffffffffffff', '0000000000000001'), 'перенос через 2^64');
        self::assertSame('0000000100000000', Buckets::add64('00000000ffffffff', '0000000000000001'), 'перенос из младшей половины');
        $a = Buckets::add64(Buckets::add64('0123456789abcdef', 'fedcba9876543210'), '8000000000000000');
        $b = Buckets::add64('8000000000000000', Buckets::add64('fedcba9876543210', '0123456789abcdef'));
        self::assertSame($a, $b, 'сумма не зависит от порядка — корзину можно считать в любом порядке строк');
    }
}
