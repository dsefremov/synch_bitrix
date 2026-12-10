<?php

// Алерты и сигналы (#32, ARCH 3.13.8): текущие алерты по правилам Admin\Alerts (те же — в уведомлениях админки и
// cli/status.php) и журнал сигналов с фильтрами по коду, уровню и периоду.
declare(strict_types=1);

use Dsefremov\Tasksync\Admin\Journal;
use Dsefremov\Tasksync\Bitrix\Admin\Page;
use Dsefremov\Tasksync\Bitrix\ServiceFactory;

require_once $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/prolog_admin_before.php';
/** @var CMain $APPLICATION */
\Bitrix\Main\Loader::includeModule('dsefremov.tasksync');
Page::init();

$services = ServiceFactory::get();
$journal = new Journal($services->db);
$sTableID = 'tbl_dsefremov_tasksync_signals';
$oSort = new CAdminSorting($sTableID, 'ID', 'desc');
$lAdmin = new CAdminList($sTableID, $oSort);
$lAdmin->InitFilter(['find_code', 'find_level', 'find_from', 'find_to']);
$filter = [
    'code' => (string) ($GLOBALS['find_code'] ?? ''),
    'level' => (string) ($GLOBALS['find_level'] ?? ''),
    'from' => Page::parseTime($GLOBALS['find_from'] ?? null),
    'to' => Page::parseTime($GLOBALS['find_to'] ?? null, true),
];
$limit = 1000;
$data = $journal->signals($filter, 0, $limit);
$lAdmin->AddHeaders([
    ['id' => 'ID', 'content' => 'ID', 'default' => true],
    ['id' => 'AT', 'content' => Page::msg('C_TIME'), 'default' => true],
    ['id' => 'LEVEL', 'content' => Page::msg('C_LEVEL'), 'default' => true],
    ['id' => 'CODE', 'content' => Page::msg('C_CODE'), 'default' => true],
    ['id' => 'MESSAGE', 'content' => Page::msg('C_MESSAGE'), 'default' => true],
]);
$rs = new CDBResult();
$rs->InitFromArray(array_map(static fn(array $r): array => ['ID' => $r['id']] + $r, $data['rows']));
$rs = new CAdminResult($rs, $sTableID);
$rs->NavStart();
$lAdmin->NavText($rs->GetNavPrint(Page::msg('NAV_SIGNALS')));
while ($r = $rs->Fetch()) {
    $row = &$lAdmin->AddRow((string) $r['ID'], $r);
    $row->AddViewField('AT', Page::h(Page::time($r['at'])));
    $row->AddViewField('LEVEL', $r['level'] === 'warn' ? '<b style="color:#c60">' . Page::h($r['level']) . '</b>' : Page::h($r['level']));
    $row->AddViewField('CODE', Page::h($r['code']));
    $row->AddViewField('MESSAGE', Page::h($r['message']));
}
$lAdmin->AddFooter([['title' => Page::msg('TOTAL'), 'value' => $data['total']]]);
$lAdmin->CheckListMode();

$st = $services->pairStatus();
$alerts = $services->alerts($st);
$APPLICATION->SetTitle(Page::msg('TITLE_SIGNALS'));
require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/prolog_admin_after.php';

echo '<h2>' . Page::h(Page::msg('H_ALERTS')) . '</h2>';
echo '<table class="internal" width="100%"><tr class="heading"><td>' . Page::h(Page::msg('C_LEVEL')) . '</td><td>' . Page::h(Page::msg('C_CODE')) . '</td><td>' . Page::h(Page::msg('C_MESSAGE')) . '</td></tr>';
foreach ($alerts as $a) {
    $color = ['error' => 'red', 'warning' => '#c60', 'info' => '#777'][$a['level']] ?? '#000';
    echo '<tr><td><b style="color:' . $color . '">' . Page::h(Page::msg('ALERT_' . strtoupper($a['level']))) . '</b></td><td>' . Page::h($a['code']) . '</td><td>' . Page::h($a['text']) . '</td></tr>';
}
if ($alerts === []) {
    echo '<tr><td colspan="3">' . Page::h(Page::msg('NO_ALERTS')) . '</td></tr>';
}
echo '</table>';
echo BeginNote() . Page::h(Page::msg('ALERTS_NOTE')) . EndNote();
echo '<h2>' . Page::h(Page::msg('H_SIGNALS')) . '</h2>';

$oFilter = new CAdminFilter($sTableID . '_filter', [Page::msg('C_LEVEL'), Page::msg('F_PERIOD')]);
?>
<form name="find_form" method="get" action="<?= $APPLICATION->GetCurPage() ?>">
<?php $oFilter->Begin(); ?>
<tr><td><?= Page::h(Page::msg('C_CODE')) ?>:</td><td><select name="find_code"><option value=""><?= Page::h(Page::msg('ANY')) ?></option>
<?php foreach ($journal->signalCodes() as $code): ?>
<option value="<?= Page::h($code) ?>"<?= $filter['code'] === $code ? ' selected' : '' ?>><?= Page::h($code) ?></option>
<?php endforeach; ?>
</select></td></tr>
<tr><td><?= Page::h(Page::msg('C_LEVEL')) ?>:</td><td><select name="find_level"><option value=""><?= Page::h(Page::msg('ANY')) ?></option>
<?php foreach (['warn', 'info'] as $lv): ?>
<option value="<?= $lv ?>"<?= $filter['level'] === $lv ? ' selected' : '' ?>><?= $lv ?></option>
<?php endforeach; ?>
</select></td></tr>
<tr><td><?= Page::h(Page::msg('F_PERIOD')) ?>:</td><td><?= CalendarPeriod('find_from', (string) ($GLOBALS['find_from'] ?? ''), 'find_to', (string) ($GLOBALS['find_to'] ?? ''), 'find_form', 'Y') ?></td></tr>
<?php
$oFilter->Buttons(['table_id' => $sTableID, 'url' => $APPLICATION->GetCurPage(), 'form' => 'find_form']);
$oFilter->End();
?>
</form>
<?php
$lAdmin->DisplayList();
require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/epilog_admin.php';
