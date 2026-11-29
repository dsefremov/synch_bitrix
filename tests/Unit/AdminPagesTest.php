<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Tests\Unit;

use Dsefremov\Tasksync\Bitrix\Admin\AdminFiles;
use PHPUnit\Framework\TestCase;

/**
 * Страницы админки (#31, #32): у каждой — файл модуля, пункт меню, подключение в /bitrix/admin; действия только с
 * check_bitrix_sessid и правом W; строки — в языковых файлах ru и en. Отрисовка проверяется на стендах (скриншоты).
 */
final class AdminPagesTest extends TestCase
{
    private const DIR = __DIR__ . '/../../local/modules/dsefremov.tasksync';

    public function testEveryPageHasFileMenuItemAndInstallsAsOneLineInclude(): void
    {
        $menu = (string) file_get_contents(self::DIR . '/admin/menu.php');
        $root = sys_get_temp_dir() . '/tasksync-admin-' . getmypid();
        @mkdir($root . '/bitrix/admin', 0o777, true);
        $log = AdminFiles::install($root, '/local/modules/dsefremov.tasksync');
        self::assertCount(\count(AdminFiles::PAGES), $log);
        self::assertSame([], AdminFiles::install($root, '/local/modules/dsefremov.tasksync'), 'повторный прогон ничего не меняет');
        foreach (AdminFiles::PAGES as $page) {
            $source = (string) file_get_contents(self::DIR . '/admin/' . $page . '.php');
            self::assertStringContainsString("'" . $page . "'", $menu, $page . ': пункт меню');
            self::assertStringContainsString('Page::init()', $source, $page . ': права модуля (R) и миграция');
            self::assertStringContainsString('prolog_admin_after.php', $source, $page . ': штатный интерфейс админки');
            self::assertStringNotContainsString('<style', $source, $page . ': без своего дизайна');
            $stub = (string) file_get_contents($root . '/bitrix/admin/dsefremov_tasksync_' . $page . '.php');
            self::assertStringContainsString("'/local/modules/dsefremov.tasksync/admin/" . $page . ".php'", $stub);
        }
        AdminFiles::uninstall($root);
        self::assertSame([], glob($root . '/bitrix/admin/*') ?: []);
    }

    public function testInstallerLoadsAdminFilesWithoutModuleAutoload(): void
    {
        // удаление из CLI (e2e-migrate) идёт без includeModule: класс должен подключаться самим установщиком
        $src = (string) file_get_contents(self::DIR . '/install/index.php');
        foreach (['InstallFiles', 'UnInstallFiles'] as $method) {
            self::assertMatchesRegularExpression('/function ' . $method . '\(\): bool\s*\{[^}]*require_once dirname\(__DIR__\) \. \'\/lib\/Bitrix\/Admin\/AdminFiles\.php\';[^}]*AdminFiles::/s', $src, $method);
        }
        self::assertFileExists(self::DIR . '/lib/Bitrix/Admin/AdminFiles.php');
    }

    public function testActionsRequireSessidAndWriteRight(): void
    {
        foreach (AdminFiles::PAGES as $page) {
            $source = (string) file_get_contents(self::DIR . '/admin/' . $page . '.php');
            // действие — через Page::postAction (sessid + W) или GroupAction (sessid внутри) / явный check_bitrix_sessid() && canWrite
            preg_match_all('/action_button=([a-z_]+)/', $source, $m);
            foreach (array_unique($m[1]) as $action) {
                if (\in_array($action, ['close', 'retry_all', 'distinct_all'], true)) {
                    self::assertMatchesRegularExpression('/(check_bitrix_sessid\(\) && Page::canWrite\(\)|GroupAction\(\)\) && Page::canWrite\(\))/', $source, $page . ': ' . $action);
                }
            }
            if (str_contains($source, 'Page::postAction()')) {
                self::assertStringContainsString('Page::button(', $source);
            }
        }
        $page = (string) file_get_contents(self::DIR . '/lib/Bitrix/Admin/Page.php');
        self::assertStringContainsString('check_bitrix_sessid()', $page);
        self::assertStringContainsString('self::canWrite()', $page);
        self::assertStringContainsString('bitrix_sessid_post()', $page);
    }

    public function testEveryMessageKeyIsTranslated(): void
    {
        $used = [];
        foreach (array_merge(glob(self::DIR . '/admin/*.php') ?: [], glob(self::DIR . '/lib/Bitrix/Admin/*.php') ?: []) as $file) {
            preg_match_all("/Page::msg\\('([A-Z_]+)'/", (string) file_get_contents($file), $m);
            $used = array_merge($used, $m[1]);
        }
        $used = array_merge($used, array_map(static fn(string $p): string => 'MENU_' . strtoupper($p), AdminFiles::PAGES), ['MENU']);
        foreach (['CONNECTED', 'CATCHING_UP', 'DEGRADED', 'RESYNC_REQUIRED', 'OFFLINE'] as $s) {
            $used[] = 'STATE_' . $s;
        }
        foreach (['ERROR', 'WARNING', 'INFO'] as $l) {
            $used[] = 'ALERT_' . $l;
        }
        foreach (['ru', 'en'] as $lang) {
            $MESS = [];
            include self::DIR . '/lang/' . $lang . '/admin/messages.php';
            foreach (array_unique($used) as $key) {
                if (str_ends_with($key, '_')) {
                    continue;
                }
                self::assertArrayHasKey('DSEFREMOV_TASKSYNC_ADM_' . $key, $MESS, $lang . ': ' . $key);
            }
        }
    }
}
