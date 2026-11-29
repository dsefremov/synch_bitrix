<?php

// Неоднозначные пары первичной выгрузки (#32, ARCH 3.12.6): у элемента стенда 1 несколько кандидатов на стенде 2.
// Решения: связать с кандидатом (link), разные (distinct), отложить (defer); «все разными» — с подтверждением.
// Сервис — InitialSync::resolve/resolveAllDistinct (тот же, что у cli/initial.php resolve).
declare(strict_types=1);

use Dsefremov\Tasksync\Bitrix\Admin\Page;
use Dsefremov\Tasksync\Bitrix\ServiceFactory;
use Dsefremov\Tasksync\Initial\SqlInitialStore;

require_once $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/prolog_admin_before.php';
/** @var CMain $APPLICATION */
\Bitrix\Main\Loader::includeModule('dsefremov.tasksync');
Page::init();

$services = ServiceFactory::get();
$sTableID = 'tbl_dsefremov_tasksync_candidates';
$oSort = new CAdminSorting($sTableID, 'ID', 'asc');
$lAdmin = new CAdminList($sTableID, $oSort);
$lAdmin->InitFilter(['find_status']);
$status = (string) ($GLOBALS['find_status'] ?? '');
$status = in_array($status, [SqlInitialStore::OPEN, SqlInitialStore::DEFER, SqlInitialStore::LINK, SqlInitialStore::DISTINCT, SqlInitialStore::RESOLVED, 'all'], true) ? $status : '';
$action = (string) ($_REQUEST['action_button'] ?? $_REQUEST['action'] ?? '');

if ($action === 'distinct_all' && check_bitrix_sessid() && Page::canWrite()) {
    try {
        $r = $services->initialSync()->resolveAllDistinct();
        $lAdmin->AddActionSuccessMessage(Page::msg('DISTINCT_ALL_DONE', ['N' => $r['decided']]));
    } catch (Throwable $e) {
        $lAdmin->AddGroupError($e->getMessage());
    }
} elseif (($ids = $lAdmin->GroupAction()) && Page::canWrite()) {
    $sync = $services->initialSync();
    foreach ($ids as $id) {
        [$type, $guid] = array_pad(explode('|', (string) $id, 2), 2, '');
        if ($guid === '') {
            continue;
        }
        try {
            match ($action) {
                'link' => $sync->resolve($type, $guid, SqlInitialStore::LINK, (int) ($_REQUEST['local'] ?? 0)),
                'distinct' => $sync->resolve($type, $guid, SqlInitialStore::DISTINCT),
                'defer' => $sync->resolve($type, $guid, SqlInitialStore::DEFER),
                default => null,
            };
        } catch (Throwable $e) {
            $lAdmin->AddGroupError($guid . ': ' . $e->getMessage(), (string) $id);
        }
    }
}

$all = match ($status) {
    '' => array_merge($services->node->initial->candidates(SqlInitialStore::OPEN), $services->node->initial->candidates(SqlInitialStore::DEFER)),
    'all' => $services->node->initial->candidates(),
    default => $services->node->initial->candidates($status),
};
$lAdmin->AddHeaders([
    ['id' => 'TYPE', 'content' => Page::msg('C_ENTITY'), 'default' => true],
    ['id' => 'PEER_GUID', 'content' => Page::msg('C_PEER_GUID'), 'default' => true],
    ['id' => 'CANDIDATES', 'content' => Page::msg('C_CANDIDATES'), 'default' => true],
    ['id' => 'REASON', 'content' => Page::msg('C_REASON'), 'default' => true],
    ['id' => 'STATUS', 'content' => Page::msg('C_STATUS'), 'default' => true],
    ['id' => 'DECISION', 'content' => Page::msg('C_DECISION'), 'default' => true],
]);
$rs = new CDBResult();
$rs->InitFromArray(array_map(static fn(array $c): array => ['ID' => $c['type'] . '|' . $c['peer_guid']] + $c, $all));
$rs = new CAdminResult($rs, $sTableID);
$rs->NavStart();
$lAdmin->NavText($rs->GetNavPrint(Page::msg('NAV_CANDIDATES')));
$canWrite = Page::canWrite();
while ($c = $rs->Fetch()) {
    $row = &$lAdmin->AddRow($c['ID'], $c);
    $row->AddViewField('TYPE', Page::h($c['type']));
    $row->AddViewField('PEER_GUID', Page::h($c['peer_guid']));
    $row->AddViewField('CANDIDATES', implode(', ', array_map(static fn(int $id): string => Page::entity($c['type'], $id), $c['candidates'])));
    $row->AddViewField('REASON', Page::h($c['reason']));
    $row->AddViewField('STATUS', Page::h($c['status']));
    $row->AddViewField('DECISION', $c['decision_local_id'] === null ? '—' : Page::entity($c['type'], $c['decision_local_id']));
    if ($canWrite && in_array($c['status'], [SqlInitialStore::OPEN, SqlInitialStore::DEFER], true)) {
        $actions = [];
        foreach ($c['candidates'] as $local) {
            $actions[] = ['TEXT' => Page::msg('ACT_LINK', ['ID' => $local]), 'ACTION' => "if(confirm('" . CUtil::JSEscape(Page::msg('CONFIRM_LINK', ['ID' => $local])) . "'))" . $lAdmin->ActionDoGroup($c['ID'], 'link', 'local=' . $local)];
        }
        $actions[] = ['SEPARATOR' => true];
        $actions[] = ['TEXT' => Page::msg('ACT_DISTINCT'), 'ACTION' => $lAdmin->ActionDoGroup($c['ID'], 'distinct')];
        if ($c['status'] === SqlInitialStore::OPEN) {
            $actions[] = ['TEXT' => Page::msg('ACT_DEFER'), 'ACTION' => $lAdmin->ActionDoGroup($c['ID'], 'defer')];
        }
        $row->AddActions($actions);
    }
}
$lAdmin->AddFooter([['title' => Page::msg('TOTAL'), 'value' => count($all)], ['counter' => true, 'title' => Page::msg('SELECTED'), 'value' => '0']]);
if ($canWrite) {
    $lAdmin->AddGroupActionTable(['distinct' => Page::msg('ACT_DISTINCT'), 'defer' => Page::msg('ACT_DEFER')]);
    $js = "if(confirm('" . CUtil::JSEscape(Page::msg('CONFIRM_DISTINCT_ALL')) . "')){" . $sTableID . ".GetAdminList('"
        . CUtil::AddSlashes($APPLICATION->GetCurPage()) . '?action_button=distinct_all&lang=' . LANGUAGE_ID . '&' . bitrix_sessid_get() . "');}";
    $lAdmin->AddAdminContextMenu([['TEXT' => Page::msg('ACT_DISTINCT_ALL'), 'TITLE' => Page::msg('ACT_DISTINCT_ALL'), 'ONCLICK' => $js]], false);
}
$lAdmin->CheckListMode();

$APPLICATION->SetTitle(Page::msg('TITLE_CANDIDATES'));
require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/prolog_admin_after.php';

$oFilter = new CAdminFilter($sTableID . '_filter', []);
?>
<form name="find_form" method="get" action="<?= $APPLICATION->GetCurPage() ?>">
<?php $oFilter->Begin(); ?>
<tr><td><?= Page::h(Page::msg('C_STATUS')) ?>:</td><td><select name="find_status">
<option value=""><?= Page::h(Page::msg('OPEN_AND_DEFER')) ?></option>
<?php foreach ([SqlInitialStore::OPEN, SqlInitialStore::DEFER, SqlInitialStore::LINK, SqlInitialStore::DISTINCT, SqlInitialStore::RESOLVED, 'all'] as $s): ?>
<option value="<?= $s ?>"<?= $status === $s ? ' selected' : '' ?>><?= Page::h($s === 'all' ? Page::msg('ALL') : $s) ?></option>
<?php endforeach; ?>
</select></td></tr>
<?php
$oFilter->Buttons(['table_id' => $sTableID, 'url' => $APPLICATION->GetCurPage(), 'form' => 'find_form']);
$oFilter->End();
?>
</form>
<?php
echo BeginNote() . Page::h(Page::msg('CANDIDATES_NOTE')) . EndNote();
$lAdmin->DisplayList();
require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/epilog_admin.php';
