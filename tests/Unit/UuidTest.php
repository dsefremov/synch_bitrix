<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Tests\Unit;

use Dsefremov\Tasksync\Guid\Uuid;
use PHPUnit\Framework\TestCase;

final class UuidTest extends TestCase
{
    public function testV4HasVersionAndVariantBits(): void
    {
        for ($i = 0; $i < 200; ++$i) {
            self::assertTrue(Uuid::isValid(Uuid::v4()));
        }
    }

    public function testV4IsUnique(): void
    {
        $seen = [];
        for ($i = 0; $i < 1000; ++$i) {
            $seen[Uuid::v4()] = true;
        }
        self::assertCount(1000, $seen);
    }

    public function testBinaryRoundTrip(): void
    {
        $uuid = '3f2504e0-4f89-41d3-9a0c-0305e82c3301';
        $binary = Uuid::toBinary($uuid);
        self::assertSame(16, \strlen($binary));
        self::assertSame($uuid, Uuid::fromBinary($binary));
    }

    public function testRejectsNonV4AndUppercase(): void
    {
        self::assertFalse(Uuid::isValid('3F2504E0-4F89-41D3-9A0C-0305E82C3301'));
        self::assertFalse(Uuid::isValid('3f2504e0-4f89-11d3-9a0c-0305e82c3301'));
        $this->expectException(\InvalidArgumentException::class);
        Uuid::toBinary('not-a-uuid');
    }
}
