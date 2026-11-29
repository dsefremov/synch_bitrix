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
