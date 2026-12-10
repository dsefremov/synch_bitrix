<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Bitrix\Install;

use Bitrix\Main\Application;
use Bitrix\Main\EventManager;
use Dsefremov\Tasksync\Install\EventBinder;
use Dsefremov\Tasksync\Module;

/** Подписки модуля в b_module_to_module портала */
final class BitrixEventBinder implements EventBinder
{
    public function registered(): array
    {
        $out = [];
        $connection = Application::getConnection();
        $result = $connection->query(
            'SELECT FROM_MODULE_ID, MESSAGE_ID, TO_CLASS, TO_METHOD FROM b_module_to_module WHERE TO_MODULE_ID = \'' . $connection->getSqlHelper()->forSql(Module::ID) . '\' ORDER BY ID'
        );
        while ($row = $result->fetch()) {
            $out[] = [(string) $row['FROM_MODULE_ID'], (string) $row['MESSAGE_ID'], ltrim((string) $row['TO_CLASS'], '\\'), (string) $row['TO_METHOD']];
        }

        return $out;
    }

    public function register(string $module, string $event, string $class, string $method): void
    {
        EventManager::getInstance()->registerEventHandler($module, $event, Module::ID, $class, $method);
    }

    public function unregister(string $module, string $event, string $class, string $method): void
    {
        EventManager::getInstance()->unRegisterEventHandler($module, $event, Module::ID, $class, $method);
    }
}
