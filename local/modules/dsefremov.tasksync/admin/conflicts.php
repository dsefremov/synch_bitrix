<?php

// Журнал конфликтов (#31): поле, правило, победитель и проигравший (HLC и стенд), проигравшее значение; фильтры по
// типу, GUID, полю и периоду. Победившее значение — текущее значение сущности (ссылка на неё).
declare(strict_types=1);

use Dsefremov\Tasksync\Admin\Journal;
use Dsefremov\Tasksync\Bitrix\Admin\Page;
use Dsefremov\Tasksync\Bitrix\ServiceFactory;

require_once $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/prolog_admin_before.php';
/** @var CMain $APPLICATION */
\Bitrix\Main\Loader::includeModule('dsefremov.tasksync');
Page::init();

$services = ServiceFactory::get();
$sTableID = 'tbl_dsefremov_tasksync_conflicts';
$oSort = new CAdminSorting($sTableID, 'ID', 'desc');
$lAdmin = new CAdminList($sTableID, $oSort);
$lAdmin->InitFilter(['find_type', 'find_guid', 'find_field', 'find_from', 'find_to']);
$filter = [
    'type' => (string) ($GLOBALS['find_type'] ?? ''),
    'guid' => (string) ($GLOBALS['find_guid'] ?? ''),
    'field' => (string) ($GLOBALS['find_field'] ?? ''),
    'from' => Page::parseTime($GLOBALS['find_from'] ?? null),
    'to' => Page::parseTime($GLOBALS['find_to'] ?? null, true),
];
$limit = 1000;
try {
    $data = (new Journal($services->db))->conflicts($filter, 0, $limit);
} catch (InvalidArgumentException $e) {
    $lAdmin->AddFilterError($e->getMessage());
    $data = ['total' => 0, 'rows' => []];
}
$lAdmin->AddHeaders([
    ['id' => 'ID', 'content' => 'ID', 'default' => true],
    ['id' => 'AT', 'content' => Page::msg('C_TIME'), 'default' => true],
    ['id' => 'ENTITY', 'content' => Page::msg('C_ENTITY'), 'default' => true],
    ['id' => 'GUID', 'content' => 'GUID', 'default' => false],
    ['id' => 'FIELD', 'content' => Page::msg('C_FIELD'), 'default' => true],
    ['id' => 'RULE', 'content' => Page::msg('C_RULE'), 'default' => true],
    ['id' => 'WINNER', 'content' => Page::msg('C_WINNER'), 'default' => true],
    ['id' => 'LOSER', 'content' => Page::msg('C_LOSER'), 'default' => true],
    ['id' => 'LOSER_VALUE', 'content' => Page::msg('C_LOSER_VALUE'), 'default' => true],
]);
$rs = new CDBResult();
$rs->InitFromArray(array_map(static fn(array $r): array => ['ID' => $r['id']] + $r, $data['rows']));
$rs = new CAdminResult($rs, $sTableID);
$rs->NavStart();
$lAdmin->NavText($rs->GetNavPrint(Page::msg('NAV_CONFLICTS')));
while ($r = $rs->Fetch()) {
    $row = &$lAdmin->AddRow($r['ID'], $r);
    $row->AddViewField('AT', Page::h(Page::time($r['at'])));
    $row->AddViewField('ENTITY', Page::entity($r['entity_type'], $r['local_id']));
    $row->AddViewField('GUID', '<a href="' . Page::h(Page::url('journal', ['set_filter' => 'Y', 'find_guid' => $r['guid']])) . '">' . Page::h($r['guid']) . '</a>');
    $row->AddViewField('FIELD', Page::h($r['field']));
    $row->AddViewField('RULE', Page::h($r['rule']));
    $row->AddViewField('WINNER', '<b>' . Page::h($r['winner_node']) . '</b><br><span style="color:#777">' . Page::h($r['winner_hlc']) . '</span>');
    $row->AddViewField('LOSER', '<b>' . Page::h($r['loser_node']) . '</b><br><span style="color:#777">' . Page::h($r['loser_hlc']) . '</span>');
    $row->AddViewField('LOSER_VALUE', Page::h(mb_substr(is_string($r['loser_value']) ? $r['loser_value'] : (string) json_encode($r['loser_value'], JSON_UNESCAPED_UNICODE), 0, 300)));
}
$lAdmin->AddFooter([['title' => Page::msg('TOTAL'), 'value' => $data['total']]]);
$lAdmin->CheckListMode();

$APPLICATION->SetTitle(Page::msg('TITLE_CONFLICTS'));
require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/prolog_admin_after.php';

$oFilter = new CAdminFilter($sTableID . '_filter', [Page::msg('C_ENTITY'), 'GUID', Page::msg('C_FIELD'), Page::msg('F_PERIOD')]);
?>
<form name="find_form" method="get" action="<?= $APPLICATION->GetCurPage() ?>">
<?php $oFilter->Begin(); ?>
<tr><td><?= Page::h(Page::msg('C_ENTITY')) ?>:</td><td><select name="find_type"><option value=""><?= Page::h(Page::msg('ANY')) ?></option>
<?php foreach (array_keys($services->node->handlers->schemaVersions()) as $t): ?>
<option value="<?= Page::h($t) ?>"<?= $filter['type'] === $t ? ' selected' : '' ?>><?= Page::h($t) ?></option>
<?php endforeach; ?>
</select></td></tr>
<tr><td>GUID:</td><td><input type="text" name="find_guid" size="40" value="<?= Page::h($filter['guid']) ?>"></td></tr>
<tr><td><?= Page::h(Page::msg('C_FIELD')) ?>:</td><td><input type="text" name="find_field" size="20" value="<?= Page::h($filter['field']) ?>"></td></tr>
<tr><td><?= Page::h(Page::msg('F_PERIOD')) ?>:</td><td><?= CalendarPeriod('find_from', (string) ($GLOBALS['find_from'] ?? ''), 'find_to', (string) ($GLOBALS['find_to'] ?? ''), 'find_form', 'Y') ?></td></tr>
<?php
$oFilter->Buttons(['table_id' => $sTableID, 'url' => $APPLICATION->GetCurPage(), 'form' => 'find_form']);
$oFilter->End();
?>
</form>
<?php
$lAdmin->DisplayList();
require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/epilog_admin.php';
