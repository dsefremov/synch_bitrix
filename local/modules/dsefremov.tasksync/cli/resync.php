<?php

// Полная пересинхронизация пары — уровень 2 восстановления (#29, ARCH 3.13.2, 3.13.6).
//   php -f cli/resync.php -- status            — эпоха, resync_required, водяные знаки, время dry-run
//   php -f cli/resync.php -- epoch [--reset]   — restore_epoch; --reset — ручной сброс (стенд восстановлен из снимка)
//   php -f cli/resync.php -- plan              — dry-run на стенде 1: что разошлось, по типам; ничего не меняет
//   php -f cli/resync.php -- apply [--force]   — применить на стенде 1, не позже часа после plan (иначе --force)
// Код возврата 0 — успех, 1 — ошибка. Вывод — JSON.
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
use Dsefremov\Tasksync\Bitrix\Install\PortalMigration;
use Dsefremov\Tasksync\Bitrix\ServiceFactory;
use Dsefremov\Tasksync\Sync\Node;
use Dsefremov\Tasksync\Sync\RestoreEpoch;
use Dsefremov\Tasksync\Sync\Resync;

Loader::includeModule('dsefremov.tasksync') || exit(1);
$command = '';
$opts = [];
foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--') {
        continue;
    }
    if (preg_match('/^--([a-z-]+)$/', $arg, $m) === 1) {
        $opts[$m[1]] = true;
    } elseif ($command === '') {
        $command = $arg;
    }
}
try {
    PortalMigration::runIfBehind();
    $services = ServiceFactory::get();
    $node = $services->node;
    $c = $node->cursors;
    $out = match ($command) {
        'status' => [
            'node' => $node->nodeId,
            'primary_node' => $node->primaryNode,
            'restore_epoch' => RestoreEpoch::ensure($node),
            'resync_required' => RestoreEpoch::required($node),
            'resync_required_since' => $c->get(RestoreEpoch::REQUIRED) ?: null,
            'dry_run_at' => $c->get(Resync::DRY_RUN_CURSOR) ?: null,
            'out_seq' => $c->get('out_seq'),
            'applied_seq_from_peer' => $c->get(Node::cursor('applied_seq', $node->peerNodeId)),
            'peer_acked_seq' => $c->get(Node::cursor('peer_acked_seq', $node->peerNodeId)),
            'peer_restore_epoch' => $c->get(Node::cursor('peer_restore_epoch', $node->peerNodeId), -1),
            'epoch_marker_path' => ServiceFactory::epochMarkerPath(),
            'warnings' => array_values(array_filter([ServiceFactory::epochMarkerWarning()])),
        ],
        'epoch' => isset($opts['reset'])
            ? ['restore_epoch' => RestoreEpoch::reset($node, 'ручной сброс: cli/resync.php epoch --reset'), 'resync_required' => true]
            : ['restore_epoch' => RestoreEpoch::ensure($node)],
        'plan' => (new Resync($node, $services->peerClient()))->plan(),
        'apply' => (new Resync($node, $services->peerClient()))->apply(isset($opts['force'])),
        default => throw new InvalidArgumentException('команда: status | epoch [--reset] | plan | apply [--force]'),
    };
    echo json_encode($out, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), "\n";
    if ($command === 'status') {
        foreach ($out['warnings'] as $w) {
            fwrite(STDERR, 'ВНИМАНИЕ: ' . $w . "\n");
        }
    }
} catch (Throwable $e) {
    fwrite(STDERR, 'resync: ' . $e->getMessage() . "\n");
    exit(1);
}
