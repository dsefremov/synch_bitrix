<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Tests\Unit;

use Dsefremov\Tasksync\Clock\Hlc;
use Dsefremov\Tasksync\Envelope\Envelope;
use Dsefremov\Tasksync\Envelope\EnvelopeException;
use Dsefremov\Tasksync\Guid\Uuid;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class EnvelopeTest extends TestCase
{
    /** @return array<string, mixed> */
    private static function valid(): array
    {
        $guid = '3f1c2a9e-8b7d-4c6e-9f00-112233445566';
        $fields = ['TITLE' => ['v' => 'Заметка', 'hlc' => Hlc::parse('1000-0-b24a')], 'TAGS' => ['v' => ['a'], 'hlc' => Hlc::parse('1000-1-b24a')]];
        $e = new Envelope(
            'a1b2c3d4-0000-4000-8000-000000000001',
            Envelope::opKey('stub_note', $guid, 'upsert', 0, $fields),
            'b24a',
            1,
            'stub_note',
            2,
            $guid,
            'upsert',
            0,
            1,
            Hlc::parse('1000-2-b24a'),
            $fields,
        );

        /** @var array<string, mixed> $data */
        $data = json_decode((string) json_encode($e->toArray()), true);

        return $data;
    }

    public function testSerializeAndParseRoundTrip(): void
    {
        $data = self::valid();
        self::assertSame('tasksync.envelope/1', $data['schema']);
        $parsed = Envelope::fromArray($data, $unknown);
        self::assertSame([], $unknown);
        self::assertSame('Заметка', $parsed->fields['TITLE']['v']);
        self::assertSame('1000-1-b24a', (string) $parsed->fields['TAGS']['hlc']);
        self::assertSame($data, json_decode((string) json_encode($parsed->toArray()), true));
    }

    public function testUnknownTopLevelFieldsAreIgnoredButReported(): void
    {
        $data = self::valid() + ['trace_id' => 'x', 'future_flag' => true];
        $parsed = Envelope::fromArray($data, $unknown);
        self::assertSame(['trace_id', 'future_flag'], $unknown);
        self::assertSame('b24a', $parsed->originNode);
    }

    public function testDeleteMayHaveNoFields(): void
    {
        $data = self::valid();
        $data['op'] = 'delete';
        $data['fields'] = [];
        $data['op_key'] = Envelope::opKey('stub_note', '3f1c2a9e-8b7d-4c6e-9f00-112233445566', 'delete', 0, []);
        self::assertSame('delete', Envelope::fromArray($data)->op);
    }

    /** @return iterable<string, array{callable(array<mixed>): array<mixed>, non-empty-string}> */
    public static function broken(): iterable
    {
        yield 'другая схема' => [static fn(array $d): array => ['schema' => 'tasksync.envelope/2'] + $d, 'schema'];
        yield 'нет guid' => [static function (array $d): array {
            unset($d['guid']);

            return $d;
        }, 'guid'];
        yield 'числовой ID вместо GUID' => [static fn(array $d): array => ['guid' => '42'] + $d, 'guid'];
        yield 'плохой op' => [static fn(array $d): array => ['op' => 'merge'] + $d, 'op'];
        yield 'seq 0' => [static fn(array $d): array => ['seq' => 0] + $d, 'seq'];
        yield 'поле без hlc' => [static fn(array $d): array => ['fields' => ['TITLE' => ['v' => 'x']]] + $d, 'fields.TITLE'];
        yield 'кривой hlc' => [static fn(array $d): array => ['hlc' => 'вчера'] + $d, 'hlc'];
        yield 'подмена содержимого' => [static function (array $d): array {
            /** @var array<string, array<string, mixed>> $f */
            $f = $d['fields'];
            $f['TITLE']['v'] = 'другое';
            $d['fields'] = $f;

            return $d;
        }, 'op_key'];
        yield 'зависимость не GUID' => [static fn(array $d): array => ['depends_on' => [15]] + $d, 'depends_on'];
        yield 'пустой upsert' => [static fn(array $d): array => ['fields' => []] + $d, 'fields'];
    }

    /**
     * @param callable(array<mixed>): array<mixed> $mutate
     * @param non-empty-string                    $expectedField
     */
    #[DataProvider('broken')]
    public function testInvalidEnvelopeIsRejectedWithClearError(callable $mutate, string $expectedField): void
    {
        try {
            Envelope::fromArray($mutate(self::valid()));
            self::fail('ожидался отказ');
        } catch (EnvelopeException $e) {
            self::assertStringStartsWith($expectedField, $e->getMessage());
        }
    }

    public function testOpKeyDependsOnContentAndBaseVersion(): void
    {
        $guid = Uuid::v4();
        $f = ['A' => ['v' => 1, 'hlc' => Hlc::parse('1-0-b24a')]];
        $k = Envelope::opKey('task', $guid, 'upsert', 3, $f);
        self::assertSame($k, Envelope::opKey('task', $guid, 'upsert', 3, $f));
        self::assertNotSame($k, Envelope::opKey('task', $guid, 'upsert', 4, $f));
        self::assertNotSame($k, Envelope::opKey('task', $guid, 'upsert', 3, ['A' => ['v' => 2, 'hlc' => Hlc::parse('1-0-b24a')]]));
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $k);
    }
}
