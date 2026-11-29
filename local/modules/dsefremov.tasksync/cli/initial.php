<?php

// Первичная выгрузка (#26, #27, ARCH 3.12.6, ADR-024). Порядок на паре — см. README «Первичная выгрузка»:
//   оба:     php -f cli/initial.php -- hold
//   стенд 1: php -f cli/initial.php -- stamp [--dry-run] [--type=task,user] [--limit=N] [--restart]; затем export
//   стенд 2: match --dry-run (план), match, stamp, export, ready
//   стенд 1: baseline; стенд 2: baseline (снимает паузу)
//   решения по неоднозначным парам (стенд 2): candidates; resolve --type=task --guid=<GUID стенда 1>
//     --decision=link|distinct|defer [--local=<ID кандидата>]
//   status — состояние; --json — полный отчёт; --out=<файл> — отчёт в файл (JSON)
// Каждая команда идемпотентна. Код возврата 0 — успех, 1 — ошибка.
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit(1);
}
$_SERVER['DOCUMENT_ROOT'] = $_SERVER['DOCUMENT_ROOT'] ?? '';
if ($_SERVER['DOCUMENT_ROOT'] === '') {
    $_SERVER['DOCUMENT_ROOT'] = dirname(__DIR__, 4);
}
define('NO_KEEP_STATISTIC', true);
define('NOT_CHECK_PERMISSIONS', true);
define('BX_NO_ACCELERATOR_RESET', true);
define('BX_CRONTAB', true);
require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/prolog_before.php';

use Bitrix\Main\Loader;
use Dsefremov\Tasksync\Bitrix\Initial\BitrixLocalInventory;
use Dsefremov\Tasksync\Bitrix\Initial\BitrixUfProbe;
use Dsefremov\Tasksync\Bitrix\Install\PortalMigration;
use Dsefremov\Tasksync\Bitrix\ServiceFactory;
use Dsefremov\Tasksync\Initial\InitialSync;
use Dsefremov\Tasksync\Initial\SqlInitialStore;

Loader::includeModule('dsefremov.tasksync') || exit(1);
// команда и ключи в любом порядке (getopt останавливается на первом позиционном аргументе)
$command = '';
$opts = [];
foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--') {
        continue;
    }
    if (preg_match('/^--([a-z-]+)(?:=(.*))?$/', $arg, $m) === 1) {
        $opts[$m[1]] = $m[2] ?? true;
    } elseif ($command === '') {
        $command = $arg;
    }
}
$opt = static fn(string $name): ?string => isset($opts[$name]) && is_string($opts[$name]) ? $opts[$name] : null;
$dryRun = isset($opts['dry-run']);
$types = $opt('type') === null ? null : array_values(array_filter(array_map('trim', explode(',', (string) $opt('type')))));

try {
    PortalMigration::runIfBehind();
    $services = ServiceFactory::get();
    $db = $services->db;
    $sync = new InitialSync($services->node, new BitrixLocalInventory($db), new BitrixUfProbe($db), $services->peerClient());
    $report = match ($command) {
        'hold' => (static function () use ($sync): array {
            $sync->hold(true);

            return ['hold' => true];
        })(),
        'release' => (static function () use ($sync): array {
            $sync->hold(false);

            return ['hold' => false];
        })(),
        'stamp' => $sync->stamp($dryRun, $types, $opt('limit') === null ? null : max(1, (int) $opt('limit')), isset($opts['restart'])),
        'export' => $sync->export($types),
        'match' => $sync->match($dryRun, $types),
        'ready' => ['ready' => $sync->notifyReady()],
        'candidates' => ['candidates' => $services->node->initial->candidates(SqlInitialStore::OPEN)],
        'resolve' => $sync->resolve((string) $opt('type'), (string) $opt('guid'), (string) $opt('decision'), $opt('local') === null ? null : (int) $opt('local')),
        'baseline' => $sync->baseline(isset($opts['force'])),
        'status' => $sync->status(),
        default => throw new InvalidArgumentException('команда: hold|release|stamp|export|match|ready|candidates|resolve|baseline|status'),
    };
} catch (Throwable $e) {
    echo 'initial: ошибка: ', $e->getMessage(), "\n";
    exit(1);
}

$json = (string) json_encode($report, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE);
if ($opt('out') !== null) {
    file_put_contents((string) $opt('out'), $json . "\n");
}
if (isset($opts['json'])) {
    echo $json, "\n";
    exit(0);
}
printf("initial %s%s (%s)\n", $command, $dryRun ? ' --dry-run' : '', $services->node->nodeId);
foreach (is_array($report['types'] ?? null) ? $report['types'] : [] as $type => $counts) {
    $line = [];
    foreach (is_array($counts) ? $counts : [] as $k => $v) {
        if (is_int($v) || is_bool($v)) {
            $line[] = $k . '=' . (is_bool($v) ? ($v ? 'да' : 'нет') : $v);
        } elseif (is_string($v)) {
            $line[] = $k . '=' . substr($v, 0, 16);
        }
    }
    printf("  %-15s %s\n", $type, implode(' ', $line));
    foreach (is_array($counts['ambiguous_list'] ?? null) ? $counts['ambiguous_list'] : [] as $a) {
        printf("    неоднозначно: %s «%s» кандидаты %s (%s)\n", $a['guid'], $a['title'], implode(',', $a['candidates']), $a['reason']);
    }
    foreach (array_slice(is_array($counts['divergences'] ?? null) ? $counts['divergences'] : [], 0, 10) as $d) {
        printf("    расхождение: %s %s: стенд 1 %s ≠ здесь %s\n", $d['guid'], $d['field'], substr((string) json_encode($d['primary'], JSON_UNESCAPED_UNICODE), 0, 60), substr((string) json_encode($d['local'], JSON_UNESCAPED_UNICODE), 0, 60));
    }
}
foreach (is_array($report['anomalies'] ?? null) ? $report['anomalies'] : [] as $a) {
    printf("  аномалия %s %s%s: %s\n", $a['type'], $a['code'], isset($a['local_id']) ? ' #' . $a['local_id'] : '', $a['message']);
}
foreach ($report as $k => $v) {
    if (!in_array($k, ['types', 'anomalies', 'dry_run'], true)) {
        printf("  %s: %s\n", $k, is_scalar($v) || $v === null ? var_export($v, true) : json_encode($v, JSON_UNESCAPED_UNICODE));
    }
}
