<?php

// Журнал синхронизации (#31): исходящие (outbox) и входящие (inbox) события с фильтрами по типу, GUID, статусу,
// направлению и периоду. Данные — Admin\Journal (то же для CLI), показ — штатный CAdminList/CAdminFilter.
declare(strict_types=1);

use Dsefremov\Tasksync\Admin\Journal;
use Dsefremov\Tasksync\Bitrix\Admin\Page;
use Dsefremov\Tasksync\Bitrix\ServiceFactory;

require_once $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/prolog_admin_before.php';
/** @var CMain $APPLICATION */
\Bitrix\Main\Loader::includeModule('dsefremov.tasksync');
Page::init();

$services = ServiceFactory::get();
$sTableID = 'tbl_dsefremov_tasksync_journal';
$oSort = new CAdminSorting($sTableID, 'AT', 'desc');
$lAdmin = new CAdminList($sTableID, $oSort);
$filterFields = ['find_type', 'find_guid', 'find_status', 'find_direction', 'find_from', 'find_to'];
$lAdmin->InitFilter($filterFields);
$filter = [
    'type' => (string) ($GLOBALS['find_type'] ?? ''),
    'guid' => (string) ($GLOBALS['find_guid'] ?? ''),
    'status' => (string) ($GLOBALS['find_status'] ?? ''),
    'direction' => (string) ($GLOBALS['find_direction'] ?? ''),
    'from' => Page::parseTime($GLOBALS['find_from'] ?? null),
    'to' => Page::parseTime($GLOBALS['find_to'] ?? null, true),
];
$limit = 1000;
try {
    $data = (new Journal($services->db))->events($filter, 0, $limit);
} catch (InvalidArgumentException $e) {
    $lAdmin->AddFilterError($e->getMessage());
    $data = ['total' => 0, 'rows' => []];
}
$lAdmin->AddHeaders([
    ['id' => 'AT', 'content' => Page::msg('C_TIME'), 'default' => true],
    ['id' => 'DIRECTION', 'content' => Page::msg('C_DIRECTION'), 'default' => true],
    ['id' => 'SEQ', 'content' => 'seq', 'default' => true],
    ['id' => 'ENTITY', 'content' => Page::msg('C_ENTITY'), 'default' => true],
    ['id' => 'GUID', 'content' => 'GUID', 'default' => true],
    ['id' => 'OP', 'content' => Page::msg('C_OP'), 'default' => true],
    ['id' => 'STATUS', 'content' => Page::msg('C_STATUS'), 'default' => true],
    ['id' => 'ATTEMPTS', 'content' => Page::msg('C_ATTEMPTS'), 'default' => false],
    ['id' => 'INFO', 'content' => Page::msg('C_INFO'), 'default' => true],
    ['id' => 'EVENT_ID', 'content' => 'event_id', 'default' => false],
]);
$rs = new CDBResult();
$rs->InitFromArray(array_map(static fn(array $r): array => ['ID' => $r['direction'] . $r['id']] + $r, $data['rows']));
$rs = new CAdminResult($rs, $sTableID);
$rs->NavStart();
$lAdmin->NavText($rs->GetNavPrint(Page::msg('NAV_EVENTS')));
while ($r = $rs->Fetch()) {
    $row = &$lAdmin->AddRow($r['ID'], $r);
    $row->AddViewField('AT', Page::h(Page::time($r['at'])));
    $row->AddViewField('DIRECTION', Page::h($r['direction'] === Journal::OUT ? Page::msg('DIR_OUT') : Page::msg('DIR_IN')));
    $row->AddViewField('SEQ', Page::h($r['seq'] ?? '—'));
    $row->AddViewField('ENTITY', Page::entity($r['entity_type'], $r['local_id']));
    $row->AddViewField('GUID', '<a href="' . Page::h(Page::url('journal', ['set_filter' => 'Y', 'find_guid' => $r['guid']])) . '">' . Page::h($r['guid']) . '</a>');
    $row->AddViewField('OP', Page::h($r['op'] === '' ? '—' : $r['op']));
    $row->AddViewField('STATUS', Page::h($r['status']));
    $row->AddViewField('ATTEMPTS', Page::h($r['attempts'] ?? '—'));
    $row->AddViewField('INFO', Page::h($r['info'] ?? ''));
    $row->AddViewField('EVENT_ID', Page::h($r['event_id'] ?? ''));
}
$lAdmin->AddFooter([['title' => Page::msg('TOTAL'), 'value' => $data['total']]]);
$lAdmin->CheckListMode();

$APPLICATION->SetTitle(Page::msg('TITLE_JOURNAL'));
require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/prolog_admin_after.php';

$oFilter = new CAdminFilter($sTableID . '_filter', [Page::msg('C_ENTITY'), 'GUID', Page::msg('C_STATUS'), Page::msg('C_DIRECTION'), Page::msg('F_PERIOD')]);
$types = array_keys($services->node->handlers->schemaVersions());
$statuses = ['pending', 'sending', 'sent', 'failed', 'parked', 'dead', 'waiting_dep', 'trimmed', 'closed', 'applied', 'skipped', 'conflict'];
$select = static function (string $name, array $values, string $current): string {
    $html = '<select name="' . $name . '"><option value="">' . Page::h(Page::msg('ANY')) . '</option>';
    foreach ($values as $v => $label) {
        $v = is_int($v) ? $label : $v;
        $html .= '<option value="' . Page::h($v) . '"' . ($current === $v ? ' selected' : '') . '>' . Page::h($label) . '</option>';
    }

    return $html . '</select>';
};
?>
<form name="find_form" method="get" action="<?= $APPLICATION->GetCurPage() ?>">
<?php $oFilter->Begin(); ?>
<tr><td><?= Page::h(Page::msg('C_ENTITY')) ?>:</td><td><?= $select('find_type', $types, $filter['type']) ?></td></tr>
<tr><td>GUID:</td><td><input type="text" name="find_guid" size="40" value="<?= Page::h($filter['guid']) ?>"></td></tr>
<tr><td><?= Page::h(Page::msg('C_STATUS')) ?>:</td><td><?= $select('find_status', $statuses, $filter['status']) ?></td></tr>
<tr><td><?= Page::h(Page::msg('C_DIRECTION')) ?>:</td><td><?= $select('find_direction', [Journal::OUT => Page::msg('DIR_OUT'), Journal::IN => Page::msg('DIR_IN')], $filter['direction']) ?></td></tr>
<tr><td><?= Page::h(Page::msg('F_PERIOD')) ?>:</td><td><?= CalendarPeriod('find_from', (string) ($GLOBALS['find_from'] ?? ''), 'find_to', (string) ($GLOBALS['find_to'] ?? ''), 'find_form', 'Y') ?></td></tr>
<?php
$oFilter->Buttons(['table_id' => $sTableID, 'url' => $APPLICATION->GetCurPage(), 'form' => 'find_form']);
$oFilter->End();
?>
</form>
<?php
if ($data['total'] > $limit) {
    CAdminMessage::ShowNote(Page::msg('SHOWN_LAST', ['N' => $limit, 'TOTAL' => $data['total']]));
}
$lAdmin->DisplayList();
require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/epilog_admin.php';
