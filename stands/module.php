<?php
// Штатная установка/удаление модуля dsefremov.tasksync на стенде (CLI): stands/module.sh <stand> install|uninstall|status
declare(strict_types=1);
$_SERVER['DOCUMENT_ROOT'] = '/opt/www';
define('NO_KEEP_STATISTIC', true);
define('NOT_CHECK_PERMISSIONS', true);
require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/prolog_before.php';

use Bitrix\Main\Application;
use Bitrix\Main\ModuleManager;

$id = 'dsefremov.tasksync';
$action = getenv('MODULE_ACTION') ?: 'status';
$module = CModule::CreateModuleObject($id);
if (!$module) {
    fwrite(STDERR, "module $id not found in /local/modules\n");
    exit(1);
}
if ($action === 'install' && !ModuleManager::isModuleInstalled($id)) {
    $ok = $module->DoInstall();
    echo "DoInstall: ", var_export($ok, true), ($ex = $APPLICATION->GetException()) ? ' ' . $ex->GetString() : '', "\n";
} elseif ($action === 'uninstall' && ModuleManager::isModuleInstalled($id)) {
    $ok = $module->DoUninstall();
    echo "DoUninstall: ", var_export($ok, true), "\n";
}
$table = Application::getConnection()->isTableExists('b_tasksync_guid') ? 'yes' : 'no';
echo "$id installed=", ModuleManager::isModuleInstalled($id) ? 'yes' : 'no',
    " version=", ModuleManager::getVersion($id) ?: '-', " table b_tasksync_guid=", $table, "\n";
