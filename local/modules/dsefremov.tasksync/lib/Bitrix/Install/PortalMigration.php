<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Bitrix\Install;

use Bitrix\Main\Application;
use Dsefremov\Tasksync\Bitrix\BitrixDb;
use Dsefremov\Tasksync\Install\Migrator;
use Dsefremov\Tasksync\Install\SchemaDefinition;
use Dsefremov\Tasksync\Install\SchemaInspector;
use Dsefremov\Tasksync\Module;

/**
 * Миграции на портале (ADR-023): установщик, cli/migrate.php и воркер (cron и агент) перед синхронизацией.
 * Один прогон за раз — именованная блокировка БД; агент модуля — тоже часть схемы.
 */
final class PortalMigration
{
    public const AGENT = '\\Dsefremov\\Tasksync\\Bitrix\\Agent::run();';

    public static function migrator(): Migrator
    {
        $db = BitrixDb::portal();

        return new Migrator($db, new SchemaInspector($db, 'mysql'), SchemaDefinition::fromFile(\dirname(__DIR__, 3) . '/install/db/mysql/install.sql'), new BitrixEventBinder());
    }

    /** @return list<string> выполненные действия */
    public static function run(): array
    {
        $connection = Application::getConnection();
        if (!$connection->lock('tasksync_migrate', 60)) {
            throw new \RuntimeException('миграция уже выполняется другим процессом');
        }
        try {
            $log = self::migrator()->migrate();
            if (!\is_array(\CAgent::GetList([], ['MODULE_ID' => Module::ID, 'NAME' => self::AGENT])->Fetch())) {
                \CAgent::AddAgent(self::AGENT, Module::ID, 'N', 60);
                $log[] = 'агент воркера добавлен';
            }
            // страницы админки (#31, #32) — и при обновлении без переустановки
            $root = (string) ($_SERVER['DOCUMENT_ROOT'] ?? '');
            if ($root !== '' && \function_exists('getLocalPath')) {
                $log = array_merge($log, \Dsefremov\Tasksync\Bitrix\Admin\AdminFiles::install($root, (string) getLocalPath('modules/' . Module::ID)));
            }

            return $log;
        } finally {
            $connection->unlock('tasksync_migrate');
        }
    }

    /** Воркер: схема отстала от кода (обновили файлы модуля) — догнать до синхронизации */
    public static function runIfBehind(): array
    {
        return self::migrator()->isBehind() ? self::run() : [];
    }
}
