<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Tests\Unit;

use Dsefremov\Tasksync\Db\PdoDb;
use Dsefremov\Tasksync\Install\Events;
use Dsefremov\Tasksync\Install\Migrator;
use Dsefremov\Tasksync\Install\SchemaDefinition;
use Dsefremov\Tasksync\Install\SchemaInspector;
use Dsefremov\Tasksync\Tests\Support\FakeEventBinder;
use Dsefremov\Tasksync\Tests\Support\SqliteSchema;
use PHPUnit\Framework\TestCase;

/** Миграции по версии модуля (ADR-023): обновление без переустановки, реестр сохраняется, повтор идемпотентен */
final class MigrationTest extends TestCase
{
    private const V010 = __DIR__ . '/../Fixtures/install-0.1.0.sql';

    public function testUpgradeFrom010KeepsRegistryReachesCurrentSchemaAndIsIdempotent(): void
    {
        $db = SqliteSchema::create(self::V010);
        $guids = [];
        for ($i = 1; $i <= 5; ++$i) {
            $guid = random_bytes(16);
            $guids[] = bin2hex($guid);
            $db->execute('INSERT INTO b_tasksync_guid (GUID, ENTITY_TYPE, LOCAL_ID, ORIGIN_NODE, STATE, CREATED_AT, UPDATED_AT) VALUES (?, ?, ?, ?, ?, ?, ?)', [$guid, 'task', $i, 'b24a', 'active', '2026-11-29 00:00:00', '2026-11-29 00:00:00']);
        }
        $db->execute("INSERT INTO b_tasksync_signal (CODE, MESSAGE, CREATED_AT) VALUES ('guid_alias', 'x', 1), ('outbox_dead', 'y', 2)");
        $events = new FakeEventBinder();
        $events->handlers[] = ['tasks', 'OnTaskOld', 'Dsefremov\\Tasksync\\Old', 'gone']; // подписка, которой больше нет
        $migrator = self::migrator($db, $events);
        self::assertSame(1, $migrator->currentSchema(), '0.1.x: номера схемы ещё нет');

        $log = $migrator->migrate();

        self::assertContains('колонка b_tasksync_outbox.ACTOR_ID добавлена', $log);
        self::assertContains('колонка b_tasksync_signal.LEVEL добавлена', $log);
        self::assertContains('таблица b_tasksync_file_job создана', $log);
        self::assertContains('подписка disk:\\Bitrix\\Disk\\Internals\\File::OnAfterUpdate → onFileUpdate зарегистрирована', $log);
        self::assertContains('лишняя подписка tasks:OnTaskOld → gone снята', $log);
        self::assertSame('схема 0.1.0 → ' . Migrator::VERSIONS[Migrator::SCHEMA], end($log));
        self::assertSame(Migrator::SCHEMA, $migrator->currentSchema());
        self::assertSame(self::shape(SqliteSchema::create()), self::shape($db), 'схема после миграции = схема свежей установки');
        self::assertSame($guids, self::registry($db), 'реестр GUID сохранён');
        self::assertSame([['guid_alias', 'info'], ['outbox_dead', 'warn']], array_map(static fn(array $r): array => [$r['CODE'], $r['LEVEL']], $db->fetchAll('SELECT CODE, LEVEL FROM b_tasksync_signal ORDER BY ID')));
        self::assertEqualsCanonicalizing(Events::LIST, $events->handlers);
        $epoch = (int) ($db->fetchOne("SELECT VALUE FROM b_tasksync_cursor WHERE NAME = 'restore_epoch'")['VALUE'] ?? 0);
        self::assertGreaterThan(0, $epoch, 'restore_epoch задан при обновлении (#29)');
        self::assertContains('restore_epoch задан', $log);

        $writes = $events->writes;
        $before = self::dump($db);
        self::assertSame([], $migrator->migrate(), 'повторный прогон ничего не делает');
        self::assertSame($before, self::dump($db));
        self::assertSame($writes, $events->writes);
    }

    public function testFreshInstallAndNewerSchemaIsRejected(): void
    {
        $db = PdoDb::sqliteMemory();
        $migrator = self::migrator($db, new FakeEventBinder());
        self::assertSame(0, $migrator->currentSchema());
        $migrator->migrate();
        self::assertSame(self::shape(SqliteSchema::create()), self::shape($db));
        self::assertFalse($migrator->isBehind());
        self::assertGreaterThan(0, (int) ($db->fetchOne("SELECT VALUE FROM b_tasksync_cursor WHERE NAME = 'restore_epoch'")['VALUE'] ?? 0), 'restore_epoch задан при установке (#29)');

        $db->execute('UPDATE b_tasksync_cursor SET VALUE = ? WHERE NAME = ?', [Migrator::SCHEMA + 1, Migrator::CURSOR]);
        $this->expectExceptionMessage('новее кода модуля');
        $migrator->migrate();
    }

    public function testModuleVersionMatchesSchemaVersion(): void
    {
        preg_match("/'VERSION' => '([^']+)'/", (string) file_get_contents(__DIR__ . '/../../local/modules/dsefremov.tasksync/install/version.php'), $m);
        self::assertSame(Migrator::VERSIONS[Migrator::SCHEMA], $m[1] ?? null, 'version.php = версия последней схемы');
        self::assertSame(array_keys(Migrator::VERSIONS), range(1, Migrator::SCHEMA));
    }

    private static function migrator(PdoDb $db, FakeEventBinder $events): Migrator
    {
        return new Migrator($db, new SchemaInspector($db, 'sqlite'), SchemaDefinition::fromFile(SqliteSchema::INSTALL_SQL), $events);
    }

    /** @return array<string, array{0: list<string>, 1: list<string>}> таблица → (колонки по алфавиту, индексы) */
    private static function shape(PdoDb $db): array
    {
        $inspector = new SchemaInspector($db, 'sqlite');
        $out = [];
        foreach ($db->fetchAll("SELECT name FROM sqlite_master WHERE type = 'table' AND name LIKE 'b_tasksync_%' ORDER BY name") as $r) {
            $t = (string) $r['name'];
            $cols = $inspector->columns($t);
            $idx = $inspector->indexes($t);
            sort($cols);
            sort($idx);
            $out[$t] = [$cols, $idx];
        }

        return $out;
    }

    /** @return list<string> */
    private static function registry(PdoDb $db): array
    {
        return array_map(static fn(array $r): string => bin2hex((string) $r['GUID']), $db->fetchAll('SELECT GUID FROM b_tasksync_guid ORDER BY LOCAL_ID'));
    }

    /** @return array<string, list<array<string, scalar|null>>> */
    private static function dump(PdoDb $db): array
    {
        $out = [];
        foreach ($db->fetchAll("SELECT name FROM sqlite_master WHERE type = 'table' AND name LIKE 'b_tasksync_%' ORDER BY name") as $r) {
            $out[(string) $r['name']] = $db->fetchAll('SELECT * FROM ' . $r['name']);
        }

        return $out;
    }
}
