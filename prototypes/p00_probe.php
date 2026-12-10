<?php

declare(strict_types=1);

// Постоянный регистратор событий для действий через веб-интерфейс (Playwright):
//   php p00_probe.php register|unregister|show|clear
// Обработчики пишутся в b_module_to_module (TO_MODULE_ID=main, класс ProbeWeb); класс подключает
// /opt/www/local/php_interface/init.php портала (строка require /opt/prototypes/probe.php, только на стенде). Лог: /opt/www/upload/tasksync-probe.jsonl
require __DIR__ . '/bootstrap.php';

use Bitrix\Main\EventManager;

$action = $argv[1] ?? 'show';
$init = $_SERVER['DOCUMENT_ROOT'] . '/local/php_interface/init.php';
$line = "require_once '/opt/prototypes/probe.php'; // tasksync probe\n";
$em = EventManager::getInstance();
$encode = static fn (string $e) => str_replace(['::', '\\'], ['_CC_', '_BS_'], $e);

if ($action === 'register' || $action === 'unregister') {
    foreach (probe_events() as $module => $names) {
        foreach ($names as $name) {
            $method = $module . '__' . $encode($name);
            if ($action === 'register') {
                $em->unRegisterEventHandler($module, $name, 'main', 'ProbeWeb', $method, 'php_interface/tasksync_probe.php');
                $em->registerEventHandler($module, $name, 'main', 'ProbeWeb', $method, 1);
            } else {
                $em->unRegisterEventHandler($module, $name, 'main', 'ProbeWeb', $method);
            }
        }
    }
    if ($action === 'register') {
        @mkdir(dirname($init), 0775, true);
        $src = is_file($init) ? file_get_contents($init) : "<?php\n";
        if (!str_contains($src, 'tasksync probe')) {
            file_put_contents($init, rtrim($src) . "\n" . $line);
        }
    } elseif (is_file($init)) {
        file_put_contents($init, str_replace($line, '', file_get_contents($init)));
    }
    echo "$action: ", db_row("SELECT COUNT(*) C FROM b_module_to_module WHERE TO_CLASS = 'ProbeWeb'")['C'], " handlers\n";
} elseif ($action === 'clear') {
    @unlink(PROBE_LOG);
    echo "cleared\n";
} else {
    foreach (is_file(PROBE_LOG) ? file(PROBE_LOG) : [] as $line) {
        $r = json_decode($line, true);
        echo $r['t'], ' ', $r['module'], ':', $r['event'], ' ', $r['uri'], "\n";
    }
}
