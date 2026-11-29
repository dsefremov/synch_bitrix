<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Tests\Unit;

use Dsefremov\Tasksync\Clock\Hlc;
use Dsefremov\Tasksync\Guid\Uuid;
use Dsefremov\Tasksync\Registry\GuidRecord;
use Dsefremov\Tasksync\Registry\RegistryConflictException;
use Dsefremov\Tasksync\Registry\SqlGuidRegistry;
use Dsefremov\Tasksync\Tests\Support\SqliteSchema;
use PHPUnit\Framework\TestCase;

final class SqlGuidRegistryTest extends TestCase
{
    private SqlGuidRegistry $registry;
    private \PDO $pdo;

    protected function setUp(): void
    {
        $db = SqliteSchema::create();
        $this->pdo = $db->pdo();
        $this->registry = new SqlGuidRegistry($db);
    }

    public function testRegisterLocalIsIdempotentAndFindsBothWays(): void
    {
        $first = $this->registry->registerLocal('task', 42, 'b24a');
        $again = $this->registry->registerLocal('task', 42, 'b24a');
        self::assertTrue(Uuid::isValid($first->guid));
        self::assertSame($first->guid, $again->guid);
        self::assertSame(42, $this->registry->findByGuid($first->guid)?->localId);
        self::assertSame($first->guid, $this->registry->findByLocal('task', 42)?->guid);
        self::assertNull($this->registry->findByLocal('chat_message', 42), 'уникальность — по паре (тип, ID)');
        self::assertSame(1, $this->rows('b_tasksync_guid'));
    }

    public function testCopyOfTaskGetsItsOwnGuid(): void
    {
        // ADR-005: копия — другой LOCAL_ID, значит другой GUID; ничего не копируется через UF
        $original = $this->registry->registerLocal('task', 1, 'b24a');
        $copy = $this->registry->registerLocal('task', 2, 'b24a');
        self::assertNotSame($original->guid, $copy->guid);
    }

    public function testGuidIsStoredAsBinary16(): void
    {
        $record = $this->registry->registerLocal('task', 7, 'b24a');
        $st = $this->pdo->query('SELECT GUID FROM b_tasksync_guid');
        self::assertInstanceOf(\PDOStatement::class, $st);
        $raw = $st->fetchColumn();
        self::assertIsString($raw);
        self::assertSame(16, \strlen($raw));
        self::assertSame(Uuid::toBinary($record->guid), $raw);
    }

    public function testBindIsIdempotentAndRejectsReuse(): void
    {
        $guid = Uuid::v4();
        $this->registry->bind($guid, 'task', 10, 'b24b');
        self::assertSame(10, $this->registry->bind($guid, 'task', 10, 'b24b')->localId);
        self::assertSame('b24b', $this->registry->findByGuid($guid)?->originNode);

        try {
            $this->registry->bind($guid, 'task', 11, 'b24b');
            self::fail('занятый GUID не должен переиспользоваться');
        } catch (RegistryConflictException) {
        }
        $this->expectException(RegistryConflictException::class);
        $this->registry->bind(Uuid::v4(), 'task', 10, 'b24b');
    }

    public function testDeleteLeavesTombstone(): void
    {
        $record = $this->registry->registerLocal('task', 5, 'b24a');
        $deleted = $this->registry->markDeleted($record->guid, Hlc::parse('1000-0-b24a'));
        self::assertSame(GuidRecord::STATE_DELETED, $deleted->state);
        self::assertSame('1000-0-b24a', (string) $deleted->hlcDeleted);
        self::assertSame(5, $deleted->localId, 'строка реестра не стирается');
        self::assertSame(1, $this->rows('b_tasksync_guid'));

        // повторное (более раннее) удаление метку не откатывает
        $this->registry->markDeleted($record->guid, Hlc::parse('900-0-b24b'));
        self::assertSame('1000-0-b24a', (string) $this->registry->findByGuid($record->guid)?->hlcDeleted);

        // restore старше удаления не снимает надгробие (ADR-011)
        self::assertFalse($this->registry->restore($record->guid, Hlc::parse('999-0-b24b')));
        self::assertTrue($this->registry->findByGuid($record->guid)?->isDeleted());

        self::assertTrue($this->registry->restore($record->guid, Hlc::parse('1100-0-b24b')));
        $restored = $this->registry->findByGuid($record->guid);
        self::assertNotNull($restored);
        self::assertFalse($restored->isDeleted());
        self::assertSame('1100-0-b24b', (string) $restored->hlcRestored);
        self::assertSame('1000-0-b24a', (string) $restored->hlcDeleted, 'метка удаления остаётся для истории');

        // опоздавшее удаление, которое restore уже перекрыл, ничего не меняет
        self::assertFalse($this->registry->markDeleted($record->guid, Hlc::parse('1050-0-b24a'))->isDeleted());
        // новое удаление после restore — снова надгробие
        self::assertTrue($this->registry->markDeleted($record->guid, Hlc::parse('1200-0-b24a'))->isDeleted());
    }

    public function testRelinkMovesGuidToNewLocalEntity(): void
    {
        $record = $this->registry->registerLocal('task', 7, 'b24a');
        self::assertSame(9, $this->registry->relink($record->guid, 9)->localId);
        $this->registry->registerLocal('task', 10, 'b24a');
        $this->expectException(RegistryConflictException::class);
        $this->registry->relink($record->guid, 10);
    }

    public function testTombstoneForUnknownGuid(): void
    {
        $guid = Uuid::v4();
        $record = $this->registry->markDeleted($guid, Hlc::parse('5-0-b24b'), 'task', 'b24b');
        self::assertTrue($record->isDeleted());
        self::assertNull($record->localId);
    }

    public function testAliasResolvesToMainGuid(): void
    {
        $main = $this->registry->registerLocal('user', 3, 'b24a');
        $alias = Uuid::v4();
        $this->registry->addAlias($alias, $main->guid);
        self::assertSame($main->guid, $this->registry->findByGuid($alias)?->guid);
    }

    private function rows(string $table): int
    {
        $st = $this->pdo->query('SELECT COUNT(*) FROM ' . $table);
        self::assertInstanceOf(\PDOStatement::class, $st);

        return (int) $st->fetchColumn();
    }
}
