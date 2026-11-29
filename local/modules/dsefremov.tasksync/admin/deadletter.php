<?php

// Dead letter (#32, ARCH 3.13.8): записи outbox, исчерпавшие повторы (dead) или отклонённые получателем (failed).
// Действия: повторить (строка, отмеченные), повторить всё по фильтру, закрыть с комментарием. Сервис — DeadLetter
// (тот же, что у cli/deadletter.php); каждое действие — с check_bitrix_sessid и правом W.
declare(strict_types=1);

use Dsefremov\Tasksync\Bitrix\Admin\Page;
use Dsefremov\Tasksync\Bitrix\ServiceFactory;
use Dsefremov\Tasksync\Queue\DeadLetter;

require_once $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/prolog_admin_before.php';
/** @var CMain $APPLICATION */
\Bitrix\Main\Loader::includeModule('dsefremov.tasksync');
Page::init();

$services = ServiceFactory::get();
$dl = new DeadLetter($services->node);
$sTableID = 'tbl_dsefremov_tasksync_dead';
$oSort = new CAdminSorting($sTableID, 'ID', 'asc');
$lAdmin = new CAdminList($sTableID, $oSort);
$lAdmin->InitFilter(['find_type', 'find_status']);
$type = (string) ($GLOBALS['find_type'] ?? '');
$status = (string) ($GLOBALS['find_status'] ?? '');
$type = $type === '' ? null : $type;
$status = in_array($status, ['dead', 'failed', 'closed'], true) ? $status : null;
$action = (string) ($_REQUEST['action_button'] ?? $_REQUEST['action'] ?? '');

if ($action === 'retry_all' && check_bitrix_sessid() && Page::canWrite()) {
    try {
        $n = $dl->retryAll($type, $status === 'closed' ? null : $status);
        $lAdmin->AddActionSuccessMessage(Page::msg('RETRIED_ALL', ['N' => $n]));
    } catch (Throwable $e) {
        $lAdmin->AddGroupError($e->getMessage());
    }
} elseif (($ids = $lAdmin->GroupAction()) && Page::canWrite()) {
    if ($lAdmin->IsGroupActionToAll()) {
        $ids = array_column($dl->list($type, $status), 'id');
    }
    $comment = trim((string) ($_REQUEST['close_comment'] ?? ''));
    foreach ($ids as $id) {
        $id = (int) $id;
        if ($id <= 0) {
            continue;
        }
        try {
            match ($action) {
                'retry' => $dl->retry($id),
                'close' => $comment === '' ? throw new InvalidArgumentException(Page::msg('ERR_COMMENT')) : $dl->close($id, $comment),
                default => null,
            };
        } catch (Throwable $e) {
            $lAdmin->AddGroupError('#' . $id . ': ' . $e->getMessage(), (string) $id);
        }
    }
}

$lAdmin->AddHeaders([
    ['id' => 'ID', 'content' => 'ID', 'default' => true],
    ['id' => 'SEQ', 'content' => 'seq', 'default' => true],
    ['id' => 'STATUS', 'content' => Page::msg('C_STATUS'), 'default' => true],
    ['id' => 'ENTITY', 'content' => Page::msg('C_ENTITY'), 'default' => true],
    ['id' => 'OP', 'content' => Page::msg('C_OP'), 'default' => true],
    ['id' => 'GUID', 'content' => 'GUID', 'default' => true],
    ['id' => 'ATTEMPTS', 'content' => Page::msg('C_ATTEMPTS'), 'default' => true],
    ['id' => 'UPDATED', 'content' => Page::msg('C_TIME'), 'default' => true],
    ['id' => 'ERROR', 'content' => Page::msg('C_REASON'), 'default' => true],
]);
$rows = $dl->list($type, $status);
$rs = new CDBResult();
$rs->InitFromArray(array_map(static fn(array $r): array => ['ID' => $r['id']] + $r, $rows));
$rs = new CAdminResult($rs, $sTableID);
$rs->NavStart();
$lAdmin->NavText($rs->GetNavPrint(Page::msg('NAV_DEAD')));
$canWrite = Page::canWrite();
while ($r = $rs->Fetch()) {
    $id = (int) $r['ID'];
    $row = &$lAdmin->AddRow((string) $id, $r);
    $local = $services->node->registry->findByGuid($r['guid'])?->localId;
    $row->AddViewField('SEQ', Page::h($r['seq'] ?? '—'));
    $row->AddViewField('STATUS', $r['status'] === 'closed' ? Page::h($r['status']) : '<b style="color:red">' . Page::h($r['status']) . '</b>');
    $row->AddViewField('ENTITY', Page::entity($r['entity_type'], $local));
    $row->AddViewField('OP', Page::h($r['op']));
    $row->AddViewField('GUID', '<a href="' . Page::h(Page::url('journal', ['set_filter' => 'Y', 'find_guid' => $r['guid']])) . '">' . Page::h($r['guid']) . '</a>');
    $row->AddViewField('ATTEMPTS', Page::h($r['attempts']));
    $row->AddViewField('UPDATED', Page::h(Page::time($r['updated_at'])));
    $row->AddViewField('ERROR', Page::h($r['error'] ?? ''));
    if ($canWrite && $r['status'] !== 'closed') {
        $closeJs = "var c=prompt('" . CUtil::JSEscape(Page::msg('PROMPT_COMMENT')) . "');if(c){" . $sTableID . ".GetAdminList('"
            . CUtil::AddSlashes($APPLICATION->GetCurPage()) . '?ID=' . $id . '&action_button=close&lang=' . LANGUAGE_ID . '&' . bitrix_sessid_get() . "&close_comment='+encodeURIComponent(c));}";
        $row->AddActions([
            ['ICON' => '', 'TEXT' => Page::msg('ACT_RETRY'), 'ACTION' => $lAdmin->ActionDoGroup((string) $id, 'retry'), 'DEFAULT' => true],
            ['ICON' => 'delete', 'TEXT' => Page::msg('ACT_CLOSE'), 'ACTION' => $closeJs],
        ]);
    }
}
$lAdmin->AddFooter([['title' => Page::msg('TOTAL'), 'value' => count($rows)], ['counter' => true, 'title' => Page::msg('SELECTED'), 'value' => '0']]);
if ($canWrite) {
    $lAdmin->AddGroupActionTable([
        'retry' => Page::msg('ACT_RETRY'),
        'close' => Page::msg('ACT_CLOSE'),
        'close_comment' => ['type' => 'html', 'value' => '<input type="text" name="close_comment" size="30" placeholder="' . Page::h(Page::msg('PROMPT_COMMENT')) . '">'],
    ]);
    $retryAllJs = "if(confirm('" . CUtil::JSEscape(Page::msg('CONFIRM_RETRY_ALL')) . "')){" . $sTableID . ".GetAdminList('"
        . CUtil::AddSlashes($APPLICATION->GetCurPage()) . '?action_button=retry_all&lang=' . LANGUAGE_ID . '&' . bitrix_sessid_get() . "');}";
    $lAdmin->AddAdminContextMenu([['TEXT' => Page::msg('ACT_RETRY_ALL'), 'TITLE' => Page::msg('ACT_RETRY_ALL_TITLE'), 'ONCLICK' => $retryAllJs, 'ICON' => 'btn_new']], false);
}
$lAdmin->CheckListMode();

$APPLICATION->SetTitle(Page::msg('TITLE_DEAD'));
require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/prolog_admin_after.php';

$oFilter = new CAdminFilter($sTableID . '_filter', [Page::msg('C_STATUS')]);
?>
<form name="find_form" method="get" action="<?= $APPLICATION->GetCurPage() ?>">
<?php $oFilter->Begin(); ?>
<tr><td><?= Page::h(Page::msg('C_ENTITY')) ?>:</td><td><select name="find_type"><option value=""><?= Page::h(Page::msg('ANY')) ?></option>
<?php foreach (array_keys($services->node->handlers->schemaVersions()) as $t): ?>
<option value="<?= Page::h($t) ?>"<?= $type === $t ? ' selected' : '' ?>><?= Page::h($t) ?></option>
<?php endforeach; ?>
</select></td></tr>
<tr><td><?= Page::h(Page::msg('C_STATUS')) ?>:</td><td><select name="find_status">
<option value=""><?= Page::h(Page::msg('DEAD_AND_FAILED')) ?></option>
<?php foreach (['dead', 'failed', 'closed'] as $s): ?>
<option value="<?= $s ?>"<?= $status === $s ? ' selected' : '' ?>><?= $s ?></option>
<?php endforeach; ?>
</select></td></tr>
<?php
$oFilter->Buttons(['table_id' => $sTableID, 'url' => $APPLICATION->GetCurPage(), 'form' => 'find_form']);
$oFilter->End();
?>
</form>
<?php
echo BeginNote() . Page::h(Page::msg('DEAD_NOTE')) . EndNote();
$lAdmin->DisplayList();
require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/epilog_admin.php';
