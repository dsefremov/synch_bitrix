<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Tests\Unit;

use Dsefremov\Tasksync\Clock\Hlc;
use Dsefremov\Tasksync\Conflict\FieldResolver;
use Dsefremov\Tasksync\Conflict\FieldVersion;
use Dsefremov\Tasksync\Conflict\Resolution;
use PHPUnit\Framework\TestCase;

final class FieldResolverTest extends TestCase
{
    private FieldResolver $resolver;

    protected function setUp(): void
    {
        $this->resolver = new FieldResolver('b24a');
    }

    public function testLatestHlcWins(): void
    {
        $local = FieldVersion::of('старое', Hlc::parse('100-0-b24a'));
        self::assertSame(Resolution::ApplyRemote, $this->resolver->resolveField($local, FieldVersion::of('новое', Hlc::parse('101-0-b24b'))));
        self::assertSame(Resolution::KeepLocal, $this->resolver->resolveField($local, FieldVersion::of('новое', Hlc::parse('99-9-b24b'))));
    }

    public function testCounterBreaksEqualWallTime(): void
    {
        $local = FieldVersion::of('x', Hlc::parse('100-2-b24a'));
        self::assertSame(Resolution::KeepLocal, $this->resolver->resolveField($local, FieldVersion::of('y', Hlc::parse('100-1-b24b'))));
    }

    public function testTieGoesToStandOne(): void
    {
        // на стенде 2: локальная правка b24b против правки стенда 1 с той же меткой — побеждает стенд 1
        $onB = FieldVersion::of('B', Hlc::parse('100-0-b24b'));
        self::assertSame(Resolution::ApplyRemote, $this->resolver->resolveField($onB, FieldVersion::of('A', Hlc::parse('100-0-b24a'))));
        // на стенде 1: входящая правка b24b с той же меткой проигрывает
        $onA = FieldVersion::of('A', Hlc::parse('100-0-b24a'));
        self::assertSame(Resolution::KeepLocal, $this->resolver->resolveField($onA, FieldVersion::of('B', Hlc::parse('100-0-b24b'))));
    }

    public function testSameValueNeedsNothing(): void
    {
        $local = FieldVersion::of(['b', 'a'], Hlc::parse('100-0-b24a'));
        self::assertSame(Resolution::Same, $this->resolver->resolveField($local, FieldVersion::of(['b', 'a'], Hlc::parse('200-0-b24b'))));
    }

    public function testNewFieldIsApplied(): void
    {
        self::assertSame(Resolution::ApplyRemote, $this->resolver->resolveField(null, FieldVersion::of(1, Hlc::parse('1-0-b24b'))));
    }

    public function testDeleteAlwaysWins(): void
    {
        self::assertTrue($this->resolver->deleteWins(true, false));
        self::assertTrue($this->resolver->deleteWins(false, true));
        self::assertFalse($this->resolver->deleteWins(false, false));
    }
}
