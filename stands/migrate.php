<?php
// Проверка миграций на стенде (ADR-023): stands/e2e-migrate.sh. Действие — env MIGRATE_ACTION:
//   export       — все строки таблиц модуля в JSON (бинарные значения — hex)
//   old_install  — штатный установщик версии 0.1.x из каталога OLD_DIR (git archive ec78fc1), без кода новой версии
//   import       — строки из JSON-файла IMPORT_FILE в существующие таблицы (только общие колонки)
//   fingerprint  — число строк и sha256 GUID/строк по таблицам, номер схемы, подписки, агент, форма схемы
declare(strict_types=1);
$_SERVER['DOCUMENT_ROOT'] = '/opt/www';
define('NO_KEEP_STATISTIC', true);
define('NOT_CHECK_PERMISSIONS', true);
require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/prolog_before.php';

use Bitrix\Main\Application;
use Bitrix\Main\ModuleManager;

$c = Application::getConnection();
$tables = static function () use ($c): array {
    $out = [];
    $r = $c->query("SELECT TABLE_NAME AS T FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE 'b\\_tasksync\\_%' AND TABLE_NAME <> 'b_tasksync_stub_note' ORDER BY TABLE_NAME");
    while ($row = $r->fetch()) {
        $out[] = (string) $row['T'];
    }

    return $out;
};
$rows = static function (string $t) use ($c): array {
    $out = [];
    $r = $c->query('SELECT * FROM ' . $t);
    while ($row = $r->fetch()) {
        foreach ($row as $k => $v) {
            if ($v instanceof \Bitrix\Main\Type\DateTime) {
                $v = $v->format('Y-m-d H:i:s');
            }
            $row[$k] = is_string($v) && !mb_check_encoding($v, 'UTF-8') ? ['hex' => bin2hex($v)] : $v;
        }
        $out[] = $row;
    }

    return $out;
};
switch (getenv('MIGRATE_ACTION') ?: '') {
    case 'export':
        $all = [];
        foreach ($tables() as $t) {
            $all[$t] = $rows($t);
        }
        echo json_encode($all, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        break;

    case 'old_install':
        $dir = (string) getenv('OLD_DIR');
        require $dir . '/install/index.php';
        $m = new dsefremov_tasksync();
        $ok = $m->DoInstall();
        echo 'old DoInstall (', $m->MODULE_VERSION, '): ', var_export($ok, true), ($ex = $APPLICATION->GetException()) ? ' ' . $ex->GetString() : '', "\n";
        break;

    case 'import':
        $data = json_decode((string) file_get_contents((string) getenv('IMPORT_FILE')), true, 512, JSON_THROW_ON_ERROR);
        $h = $c->getSqlHelper();
        $have = $tables();
        foreach ($data as $t => $list) {
            if (!in_array($t, $have, true) || $list === []) {
                echo "import $t: пропуск (", in_array($t, $have, true) ? 'нет строк' : 'таблицы нет в 0.1.x', ")\n";
                continue;
            }
            $cols = [];
            $r = $c->query("SELECT COLUMN_NAME AS N FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '" . $h->forSql($t) . "'");
            while ($row = $r->fetch()) {
                $cols[] = (string) $row['N'];
            }
            $n = 0;
            foreach ($list as $row) {
                if ($t === 'b_tasksync_cursor' && ($row['NAME'] ?? '') === 'schema_version') {
                    continue; // номера схемы в 0.1.x нет: его ставят миграции
                }
                $vals = [];
                $names = [];
                foreach ($row as $k => $v) {
                    if (!in_array($k, $cols, true)) {
                        continue;
                    }
                    $names[] = $k;
                    $vals[] = $v === null ? 'NULL' : (is_array($v) ? '0x' . $v['hex'] : "'" . $h->forSql((string) $v) . "'");
                }
                $c->queryExecute('INSERT INTO ' . $t . ' (' . implode(', ', $names) . ') VALUES (' . implode(', ', $vals) . ')');
                ++$n;
            }
            echo "import $t: $n\n";
        }
        break;

    case 'fingerprint':
        $out = ['data' => [], 'shape' => [], 'events' => [], 'schema_version' => null, 'agent' => false, 'version' => ModuleManager::getVersion('dsefremov.tasksync') ?: null];
        foreach ($tables() as $t) {
            $list = $rows($t);
            // ключ строки — GUID и/или ID (колонки, добавленные миграцией, в ключ не входят), иначе строка целиком
            $keys = array_map(static function (array $r): string {
                $k = (is_array($r['GUID'] ?? null) ? $r['GUID']['hex'] : '') . '|' . ($r['ID'] ?? '');

                return $k !== '|' ? $k : (string) json_encode($r, JSON_UNESCAPED_UNICODE);
            }, $list);
            sort($keys);
            $out['data'][$t] = ['rows' => count($list), 'sha256' => hash('sha256', implode("\n", $keys))];
            $cols = [];
            $r = $c->query("SELECT COLUMN_NAME AS N FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '$t' ORDER BY COLUMN_NAME");
            while ($row = $r->fetch()) {
                $cols[] = (string) $row['N'];
            }
            $idx = [];
            $r = $c->query("SELECT DISTINCT INDEX_NAME AS N FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '$t' ORDER BY INDEX_NAME");
            while ($row = $r->fetch()) {
                $idx[] = (string) $row['N'];
            }
            $out['shape'][$t] = [$cols, $idx];
        }
        $r = $c->query("SELECT FROM_MODULE_ID, MESSAGE_ID, TO_CLASS, TO_METHOD FROM b_module_to_module WHERE TO_MODULE_ID = 'dsefremov.tasksync' ORDER BY FROM_MODULE_ID, MESSAGE_ID");
        while ($row = $r->fetch()) {
            $out['events'][] = implode('|', $row);
        }
        if (in_array('b_tasksync_cursor', $tables(), true)) {
            $v = $c->query("SELECT VALUE FROM b_tasksync_cursor WHERE NAME = 'schema_version'")->fetch();
            $out['schema_version'] = $v ? (int) $v['VALUE'] : null;
        }
        $out['agent'] = (bool) CAgent::GetList([], ['MODULE_ID' => 'dsefremov.tasksync'])->Fetch();
        echo json_encode($out, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        break;

    default:
        fwrite(STDERR, "MIGRATE_ACTION: export|old_install|import|fingerprint\n");
        exit(1);
}
