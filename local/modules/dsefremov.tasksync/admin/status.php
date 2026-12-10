<?php

// Состояние пары (#31) и запуск сверки/пересинхронизации (#30, #32): те же сервисы, что у CLI
// (ServiceFactory::pairStatus/alerts/reconcile, Resync). Пересинхронизация — только стенд 1, apply — не позже часа
// после dry-run; на стенде 2 — подсказка, кнопки недоступны (и сервер откажет сам).
declare(strict_types=1);

use Dsefremov\Tasksync\Bitrix\Admin\Page;
use Dsefremov\Tasksync\Bitrix\ServiceFactory;
use Dsefremov\Tasksync\Sync\Resync;
use Dsefremov\Tasksync\Sync\RunLog;

require_once $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/prolog_admin_before.php';
/** @var CMain $APPLICATION */
\Bitrix\Main\Loader::includeModule('dsefremov.tasksync');
Page::init();

$services = ServiceFactory::get();
$node = $services->node;
$self = Page::url('status', isset($_GET['tabControl_active_tab']) ? ['tabControl_active_tab' => (string) $_GET['tabControl_active_tab']] : []);
switch (Page::postAction()) {
    case 'reconcile_dry':
        Page::run(Page::msg('ACT_RECONCILE_DRY'), static fn(): array => $services->reconcile(true, 'admin'), $self);
    case 'reconcile':
        Page::run(Page::msg('ACT_RECONCILE'), static fn(): array => $services->reconcile(false, 'admin'), $self);
    case 'resync_plan':
        Page::run(Page::msg('ACT_RESYNC_PLAN'), static fn(): array => (new Resync($node, $services->peerClient()))->plan('admin'), $self);
    case 'resync_apply':
        Page::run(Page::msg('ACT_RESYNC_APPLY'), static fn(): array => (new Resync($node, $services->peerClient()))->apply(false, 'admin'), $self);
}

$st = $services->pairStatus();
$alerts = $services->alerts($st);
$runs = (new RunLog($services->db))->recent(15);
$APPLICATION->SetTitle(Page::msg('TITLE_STATUS'));
require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/prolog_admin_after.php';

Page::showFlash();
$stateMsg = Page::msg('STATE_' . strtoupper($st['state']));
CAdminMessage::ShowMessage([
    'TYPE' => in_array($st['state'], ['connected', 'catching_up'], true) ? 'OK' : 'ERROR',
    'MESSAGE' => Page::msg('STATE_LINE', ['STATE' => $st['state'], 'TEXT' => $stateMsg]),
    'DETAILS' => Page::h($st['caught_up'] ? Page::msg('CAUGHT_UP_YES') : Page::msg('CAUGHT_UP_NO')),
    'HTML' => true,
]);
foreach ($alerts as $a) {
    if ($a['level'] !== 'info') {
        CAdminMessage::ShowMessage(['TYPE' => 'ERROR', 'MESSAGE' => Page::msg('ALERT_' . strtoupper($a['level'])) . ': ' . $a['code'], 'DETAILS' => Page::h($a['text']), 'HTML' => true]);
    }
}

$yes = static fn(bool $v): string => $v ? Page::msg('YES') : Page::msg('NO');
$tabControl = new CAdminTabControl('tabControl', [
    ['DIV' => 'pair', 'TAB' => Page::msg('TAB_PAIR'), 'TITLE' => Page::msg('TAB_PAIR_TITLE', ['NODE' => $st['node'], 'PEER' => $st['peer']])],
    ['DIV' => 'runs', 'TAB' => Page::msg('TAB_RUNS'), 'TITLE' => Page::msg('TAB_RUNS_TITLE')],
]);
$tabControl->Begin();
$tabControl->BeginNextTab();
$l = $st['limits'];
echo '<tr class="heading"><td colspan="2">' . Page::h(Page::msg('H_PAIR')) . '</td></tr>';
echo Page::row(Page::msg('F_STATE'), '<b>' . Page::h($st['state']) . '</b> — ' . Page::h($stateMsg));
echo Page::row(Page::msg('F_NODES'), Page::h(Page::msg('NODES_LINE', ['NODE' => $st['node'], 'PEER' => $st['peer'], 'PRIMARY' => $st['primary_node']])) . ($st['is_primary'] ? ' — <b>' . Page::h(Page::msg('IS_PRIMARY')) . '</b>' : ' — ' . Page::h(Page::msg('IS_SECONDARY'))));
echo Page::row(Page::msg('F_HELLO_FROM'), Page::h(Page::ago($st['last_hello_from_peer'], $st['now'])));
echo Page::row(Page::msg('F_HELLO_SENT'), Page::h(Page::ago($st['last_hello_sent'], $st['now'])));
echo Page::row(Page::msg('F_HEARTBEAT'), Page::h(Page::ago($st['heartbeat'], $st['now'])) . ' — ' . ($st['heartbeat_ok'] ? Page::h(Page::msg('OK')) : '<span style="color:red">' . Page::h(Page::msg('HEARTBEAT_STALE')) . '</span>'));
echo Page::row(Page::msg('F_CAUGHT_UP'), Page::h($yes($st['caught_up'])) . ' (' . Page::h(Page::msg('CAUGHT_UP_RULE')) . ')');
echo '<tr class="heading"><td colspan="2">' . Page::h(Page::msg('H_EPOCH')) . '</td></tr>';
echo Page::row(Page::msg('F_EPOCH'), Page::h($st['restore_epoch']));
echo Page::row(Page::msg('F_PEER_EPOCH'), Page::h($st['peer_restore_epoch'] < 0 ? '—' : $st['peer_restore_epoch']));
echo Page::row(Page::msg('F_RESYNC_REQUIRED'), $st['resync_required'] ? '<b style="color:red">' . Page::h(Page::msg('YES')) . '</b> ' . Page::h(Page::msg('SINCE', ['T' => Page::time($st['resync_required_since'])])) : Page::h(Page::msg('NO')));
echo Page::row(Page::msg('F_PRIMARY_MISMATCH'), Page::h($yes($st['primary_mismatch'])));
echo Page::row(Page::msg('F_EPOCH_MARKER'), Page::h(ServiceFactory::epochMarkerPath()) . ($st['warnings'] === [] ? '' : '<br><span style="color:red">' . Page::h(implode(' ', $st['warnings'])) . '</span>'));
echo '<tr class="heading"><td colspan="2">' . Page::h(Page::msg('H_LAG')) . '</td></tr>';
echo Page::row(Page::msg('F_LAG_OUT'), Page::h(Page::msg('LAG_OUT_LINE', ['LAG' => $st['lag_seq_out'], 'SEQ' => $st['out_seq'], 'ACK' => $st['peer_acked_seq']])));
echo Page::row(Page::msg('F_LAG_IN'), Page::h(Page::msg('LAG_IN_LINE', ['LAG' => $st['lag_seq_in'], 'MAX' => $st['peer_max_seq'], 'APPLIED' => $st['applied_seq_from_peer']])));
echo Page::row(Page::msg('F_LAG_SECONDS'), Page::h($st['lag_seconds']));
echo '<tr class="heading"><td colspan="2">' . Page::h(Page::msg('H_QUEUES')) . '</td></tr>';
$outbox = [];
foreach ($st['outbox'] as $k => $v) {
    $outbox[] = $k . ': ' . $v;
}
echo Page::row(Page::msg('F_OUTBOX'), Page::h($outbox === [] ? Page::msg('EMPTY') : implode(', ', $outbox)));
echo Page::row(Page::msg('F_OUTBOX_FILL'), Page::h(Page::msg('FILL_LINE', [
    'ROWS' => $l['rows'], 'MAX_ROWS' => $l['max_rows'], 'ROWS_PCT' => $l['rows_pct'],
    'MB' => round($l['bytes'] / 1048576, 2), 'MAX_MB' => round($l['max_bytes'] / 1048576), 'BYTES_PCT' => $l['bytes_pct'],
    'AGE_PCT' => $l['age_pct'], 'WARN' => $l['warn_pct'],
])));
echo Page::row(Page::msg('F_DEAD'), $st['dead_letter'] > 0 ? '<a href="' . Page::h(Page::url('deadletter')) . '"><b style="color:red">' . $st['dead_letter'] . '</b></a>' : '0');
echo Page::row(Page::msg('F_PARKED'), Page::h($st['inbox_parked']) . ($st['inbox_parked_oldest'] === null ? '' : ' ' . Page::h(Page::msg('SINCE', ['T' => Page::time($st['inbox_parked_oldest'])]))));
$dirty = [];
foreach ($st['dirty'] as $k => $v) {
    $dirty[] = $k . ': ' . $v;
}
echo Page::row(Page::msg('F_DIRTY'), Page::h($dirty === [] ? Page::msg('EMPTY') : implode(', ', $dirty)));
echo Page::row(Page::msg('F_CANDIDATES'), $st['candidates_open'] > 0 ? '<a href="' . Page::h(Page::url('candidates')) . '"><b>' . $st['candidates_open'] . '</b></a>' : '0');
echo Page::row(Page::msg('F_DEP_TIMEOUT'), Page::h(Page::msg('MINUTES', ['N' => $st['dependency_request_minutes']])));

$tabControl->BeginNextTab();
echo '<tr class="heading"><td colspan="2">' . Page::h(Page::msg('H_RECONCILE')) . '</td></tr>';
echo Page::row(Page::msg('F_SCHEDULE'), Page::h($st['reconcile_at'] === '' ? Page::msg('SCHEDULE_OFF') : Page::msg('SCHEDULE_AT', ['T' => $st['reconcile_at']])));
$lr = $st['last_reconcile'];
echo Page::row(Page::msg('F_LAST_RECONCILE'), $lr === null ? Page::h(Page::msg('NEVER')) : Page::h(Page::msg('RUN_LINE', ['T' => Page::time($lr['started_at']), 'BY' => $lr['triggered_by'], 'STATUS' => $lr['status'], 'DIFFER' => $lr['differ']])) . ($lr['dry_run'] ? ' (dry-run)' : ''));
echo '<tr><td colspan="2" style="padding:8px 0 4px 0">'
    . Page::button('reconcile_dry', Page::msg('ACT_RECONCILE_DRY'), !$st['resync_required'])
    . Page::button('reconcile', Page::msg('ACT_RECONCILE'), !$st['resync_required'], Page::msg('CONFIRM_RECONCILE'), [], true)
    . '<br><span style="color:#777">' . Page::h(Page::msg('RECONCILE_HINT')) . '</span></td></tr>';
echo '<tr class="heading"><td colspan="2">' . Page::h(Page::msg('H_RESYNC')) . '</td></tr>';
$dryAt = $st['resync_dry_run_at'];
$applyAllowed = $dryAt !== null && $st['now'] - $dryAt <= Resync::DRY_RUN_TTL;
echo Page::row(Page::msg('F_RESYNC_DRY_AT'), Page::h($dryAt === null ? Page::msg('NEVER') : Page::time($dryAt) . ' — ' . ($applyAllowed ? Page::msg('APPLY_WINDOW_OPEN', ['T' => Page::time($dryAt + Resync::DRY_RUN_TTL)]) : Page::msg('APPLY_WINDOW_CLOSED'))));
echo '<tr><td colspan="2" style="padding:8px 0 4px 0">';
if (!$st['is_primary']) {
    CAdminMessage::ShowMessage(['TYPE' => 'ERROR', 'MESSAGE' => Page::msg('RESYNC_SECONDARY_TITLE'), 'DETAILS' => Page::h(Page::msg('RESYNC_SECONDARY_HINT', ['NODE' => $st['node'], 'PRIMARY' => $st['primary_node']])), 'HTML' => true]);
}
echo Page::button('resync_plan', Page::msg('ACT_RESYNC_PLAN'), $st['is_primary'])
    . Page::button('resync_apply', Page::msg('ACT_RESYNC_APPLY'), $st['is_primary'] && $applyAllowed, Page::msg('CONFIRM_RESYNC'), [], true)
    . '<br><span style="color:#777">' . Page::h(Page::msg('RESYNC_HINT')) . '</span></td></tr>';
echo '<tr class="heading"><td colspan="2">' . Page::h(Page::msg('H_RUNS')) . '</td></tr><tr><td colspan="2">';
echo '<table class="internal" width="100%"><tr class="heading"><td>ID</td><td>' . Page::h(Page::msg('C_KIND')) . '</td><td>' . Page::h(Page::msg('C_BY')) . '</td><td>dry-run</td><td>' . Page::h(Page::msg('C_STATUS')) . '</td><td>' . Page::h(Page::msg('C_DIFFER')) . '</td><td>' . Page::h(Page::msg('C_STARTED')) . '</td><td>' . Page::h(Page::msg('C_DURATION')) . '</td><td>' . Page::h(Page::msg('C_DETAILS')) . '</td></tr>';
foreach ($runs as $r) {
    $types = [];
    foreach (($r['report']['types'] ?? []) as $type => $row) {
        $nonZero = array_filter(is_array($row) ? $row : [], static fn($v): bool => is_int($v) && $v > 0);
        if ($nonZero !== []) {
            $types[] = $type . ': ' . http_build_query($nonZero, '', ', ');
        }
    }
    echo '<tr><td>' . $r['id'] . '</td><td>' . Page::h($r['kind']) . '</td><td>' . Page::h($r['triggered_by']) . '</td><td>' . Page::h($yes($r['dry_run'])) . '</td><td>' . Page::h($r['status']) . '</td><td>' . $r['differ'] . '</td><td>' . Page::h(Page::time($r['started_at'])) . '</td><td>'
        . ($r['finished_at'] === null ? '—' : ($r['finished_at'] - $r['started_at']) . ' ' . Page::h(Page::msg('SEC'))) . '</td><td>' . Page::h($r['error'] ?? implode('; ', $types)) . '</td></tr>';
}
if ($runs === []) {
    echo '<tr><td colspan="9">' . Page::h(Page::msg('EMPTY')) . '</td></tr>';
}
echo '</table></td></tr>';
$tabControl->End();

require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/epilog_admin.php';
