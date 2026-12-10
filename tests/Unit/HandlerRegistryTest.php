<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Tests\Unit;

use Dsefremov\Tasksync\Entity\EntityHandler;
use Dsefremov\Tasksync\Entity\HandlerRegistry;
use Dsefremov\Tasksync\Entity\Stub\NoteHandler;
use Dsefremov\Tasksync\Entity\Stub\NoteStore;
use Dsefremov\Tasksync\Entity\UnknownEntityTypeException;
use Dsefremov\Tasksync\Envelope\Capabilities;
use Dsefremov\Tasksync\Tests\Support\SqliteSchema;
use PHPUnit\Framework\TestCase;

final class HandlerRegistryTest extends TestCase
{
    /** @param list<int> $supported */
    private static function handler(string $type, int $current = 1, array $supported = [1]): EntityHandler
    {
        return new class ($type, $current, $supported) implements EntityHandler {
            /** @param list<int> $supported */
            public function __construct(private string $t, private int $c, private array $supported) {}

            public function type(): string
            {
                return $this->t;
            }

            public function schemaVersion(): int
            {
                return $this->c;
            }

            public function supportedSchemaVersions(): array
            {
                return $this->supported;
            }

            public function snapshot(int $localId): ?array
            {
                return null;
            }

            public function upgrade(int $fromVersion, array $fields): array
            {
                return $fields;
            }

            public function apply(?int $localId, array $fields): int
            {
                return 1;
            }

            public function delete(int $localId): void {}

            public function restore(int $localId): bool
            {
                return false;
            }

            public function setFields(): array
            {
                return [];
            }

            public function dependencies(array $fields): array
            {
                return [];
            }
        };
    }

    public function testNewTypeAppearsInCapabilities(): void
    {
        $registry = new HandlerRegistry();
        $registry->register(new NoteHandler(new NoteStore(SqliteSchema::create())));
        $registry->register(self::handler('crm_deal', 1, [1]));
        $caps = Capabilities::describe('b24a', $registry, 'b24a');
        self::assertSame('tasksync.envelope/1', $caps['envelope']);
        self::assertSame(['current' => 1, 'supported' => [1]], $caps['entities']['crm_deal']);
        self::assertSame(['current' => 2, 'supported' => [1, 2]], $caps['entities']['stub_note']);
    }

    public function testRejectsDuplicateAndInvalidTypes(): void
    {
        $registry = new HandlerRegistry();
        $registry->register(self::handler('task'));
        try {
            $registry->register(self::handler('task'));
            self::fail('дубль типа');
        } catch (\LogicException) {
        }
        try {
            $registry->register(self::handler('Task-Bad'));
            self::fail('недопустимое имя');
        } catch (\InvalidArgumentException) {
        }
        $this->expectException(\LogicException::class);
        $registry->register(self::handler('chat_message', 3, [1, 2]));
    }

    public function testUnknownTypeLookup(): void
    {
        $this->expectException(UnknownEntityTypeException::class);
        (new HandlerRegistry())->get('task');
    }

    public function testCapabilitiesCompatibilityCheck(): void
    {
        $local = new HandlerRegistry();
        $local->register(self::handler('task', 3, [2, 3]));
        $local->register(self::handler('chat_message', 1, [1]));
        $peer = ['envelope' => 'tasksync.envelope/1', 'entities' => ['task' => ['current' => 2, 'supported' => [1, 2]]]];
        self::assertSame(
            ['chat_message' => 'тип не поддерживается пиром', 'task' => 'пир не принимает схему v3'],
            Capabilities::incompatibilities($local, $peer),
        );
        $peer['entities']['task']['supported'] = [2, 3];
        $peer['entities']['chat_message'] = ['current' => 1, 'supported' => [1]];
        self::assertSame([], Capabilities::incompatibilities($local, $peer));
        self::assertSame(['*' => 'другая версия конверта'], Capabilities::incompatibilities($local, ['envelope' => 'x']));
    }
}
