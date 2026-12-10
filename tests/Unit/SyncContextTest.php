<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Tests\Unit;

use Dsefremov\Tasksync\Sync\SyncContext;
use PHPUnit\Framework\TestCase;

final class SyncContextTest extends TestCase
{
    public function testFlagIsRaisedOnlyInsideApplying(): void
    {
        self::assertFalse(SyncContext::isApplying());
        $inside = SyncContext::applying(static fn(): bool => SyncContext::isApplying());
        self::assertTrue($inside);
        self::assertFalse(SyncContext::isApplying());
    }

    public function testFlagIsDroppedWhenApplyThrows(): void
    {
        try {
            SyncContext::applying(static function (): never {
                throw new \RuntimeException('apply failed');
            });
        } catch (\RuntimeException) {
        }
        self::assertFalse(SyncContext::isApplying());
    }

    public function testNestedApplyingKeepsFlagUntilOuterEnds(): void
    {
        SyncContext::applying(static function (): void {
            SyncContext::applying(static fn(): null => null);
            self::assertTrue(SyncContext::isApplying());
        });
        self::assertFalse(SyncContext::isApplying());
    }
}
