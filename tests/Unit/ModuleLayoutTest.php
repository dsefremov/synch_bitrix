<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Tests\Unit;

use Dsefremov\Tasksync\Module;
use PHPUnit\Framework\TestCase;

/** Смоук: каркас модуля на месте и в формате, который ждёт установщик Битрикс. */
final class ModuleLayoutTest extends TestCase
{
    private const DIR = __DIR__ . '/../../local/modules/dsefremov.tasksync';

    public function testStandardFilesExist(): void
    {
        foreach (['include.php', 'install/index.php', 'install/version.php', 'options.php', 'default_option.php',
            'install/db/mysql/install.sql', 'install/db/mysql/uninstall.sql', 'lang/ru/install/index.php'] as $file) {
            self::assertFileExists(self::DIR . '/' . $file);
        }
    }

    /** #13 в редакции Alfred: установщик создаёт таблицы реестра без UF, GUID только в реестре (ADR-004) */
    public function testInstallerCreatesRegistryTablesWithoutUserFields(): void
    {
        $installer = (string) file_get_contents(self::DIR . '/install/index.php');
        $sql = (string) file_get_contents(self::DIR . '/install/db/mysql/install.sql');
        foreach (['CUserTypeEntity', 'UserTypeEntity', 'UF_SYNC_UID'] as $needle) {
            self::assertStringNotContainsString($needle, $installer);
            self::assertStringNotContainsString($needle, $sql);
        }
        preg_match_all('/CREATE TABLE IF NOT EXISTS (\w+)/', $sql, $m);
        $tables = $m[1];
        sort($tables);
        self::assertSame([
            'b_tasksync_conflict_log', 'b_tasksync_cursor', 'b_tasksync_dirty', 'b_tasksync_field_state', 'b_tasksync_file_job', 'b_tasksync_file_lineage', 'b_tasksync_guid',
            'b_tasksync_guid_alias', 'b_tasksync_inbox', 'b_tasksync_initial_run', 'b_tasksync_match_candidate', 'b_tasksync_nonce', 'b_tasksync_outbox', 'b_tasksync_owner', 'b_tasksync_reminder_set', 'b_tasksync_run', 'b_tasksync_set_state', 'b_tasksync_signal', 'b_tasksync_stamp_progress', 'b_tasksync_state',
        ], $tables);
        $uninstall = (string) file_get_contents(self::DIR . '/install/db/mysql/uninstall.sql');
        foreach ($tables as $table) {
            self::assertStringContainsString('DROP TABLE IF EXISTS ' . $table . ';', $uninstall);
        }
    }

    /** Ревью этапа 3, п. 3: прототипы этапа 1 — не часть пакета установки (bin/package.sh упаковывает только DIR) */
    public function testPrototypesAreNotPartOfInstallPackage(): void
    {
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::DIR, \FilesystemIterator::SKIP_DOTS));
        $count = 0;
        foreach ($files as $file) {
            \assert($file instanceof \SplFileInfo);
            ++$count;
            $rel = substr($file->getPathname(), \strlen(self::DIR) + 1);
            self::assertDoesNotMatchRegularExpression('~(^|/)(prototypes|stands|tests)(/|$)|(^|/)p\d{2}[a-z]?_[^/]*\.php$~', $rel);
            if ($file->getExtension() === 'php') {
                $code = (string) file_get_contents($file->getPathname());
                self::assertDoesNotMatchRegularExpression('~(require|include)(_once)?[^;]*prototypes~', $code, $rel . ' подключает прототип');
                self::assertStringNotContainsString('/opt/prototypes', $code, $rel);
            }
        }
        self::assertGreaterThan(50, $count);
        $attributes = (string) file_get_contents(self::DIR . '/../../../.gitattributes');
        self::assertStringContainsString('/prototypes export-ignore', $attributes);
    }

    public function testVersionFileIsValid(): void
    {
        $version = self::readVersion();
        self::assertMatchesRegularExpression('/^\d+\.\d+\.\d+$/', $version['VERSION'] ?? '');
        self::assertNotFalse(\DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $version['VERSION_DATE'] ?? ''));
    }

    /** @return array<string, string> */
    private static function readVersion(): array
    {
        /** @var array<string, string> $arModuleVersion */
        $arModuleVersion = [];
        include self::DIR . '/install/version.php';

        return $arModuleVersion;
    }

    public function testInstallerClassMatchesModuleId(): void
    {
        $source = (string) file_get_contents(self::DIR . '/install/index.php');
        self::assertStringContainsString('class ' . str_replace('.', '_', Module::ID) . ' extends CModule', $source);
        self::assertStringContainsString("public \$MODULE_ID = '" . Module::ID . "'", $source);
    }

    public function testNoBitrixCoreInRepository(): void
    {
        self::assertDirectoryDoesNotExist(__DIR__ . '/../../bitrix');
    }

    public function testModuleSettingsDeclareOnlyControllers(): void
    {
        $settings = require \dirname(__DIR__, 2) . '/local/modules/dsefremov.tasksync/.settings.php';
        self::assertIsArray($settings);
        self::assertSame(['controllers'], array_keys($settings), 'секреты — только в /bitrix/.settings_extra.php портала');
        self::assertSame(['value' => ['defaultNamespace' => '\\Dsefremov\\Tasksync\\Bitrix\\Controller'], 'readonly' => true], $settings['controllers']);
    }
}
