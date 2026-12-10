<?php

declare(strict_types=1);

use Bitrix\Main\Config\Option;
use Bitrix\Main\Localization\Loc;

/** @var CMain $APPLICATION */
/** @var string $mid */

$moduleId = 'dsefremov.tasksync';
if ($APPLICATION->GetGroupRight($moduleId) < 'W') {
    $APPLICATION->AuthForm(Loc::getMessage('ACCESS_DENIED'));
}
Loc::loadMessages(__FILE__);

$options = [
    ['tech_user_id', Loc::getMessage('DSEFREMOV_TASKSYNC_OPT_TECH_USER'), ['text', 6]],
    ['max_file_size_mb', Loc::getMessage('DSEFREMOV_TASKSYNC_OPT_MAX_FILE_SIZE'), ['text', 6]],
    ['outbox_batch_size', Loc::getMessage('DSEFREMOV_TASKSYNC_OPT_BATCH'), ['text', 6]],
    ['retry_max_attempts', Loc::getMessage('DSEFREMOV_TASKSYNC_OPT_RETRY'), ['text', 6]],
    ['enable_stub_handler', Loc::getMessage('DSEFREMOV_TASKSYNC_OPT_STUB'), ['text', 2]],
    ['epoch_marker_path', Loc::getMessage('DSEFREMOV_TASKSYNC_OPT_EPOCH_MARKER'), ['text', 60]],
    // #30: ночная сверка по хэшам «ЧЧ:ММ» (пусто — выключена); #28: запрос зависимости у пира через N минут ожидания
    ['reconcile_at', Loc::getMessage('DSEFREMOV_TASKSYNC_OPT_RECONCILE_AT'), ['text', 6]],
    ['dependency_request_minutes', Loc::getMessage('DSEFREMOV_TASKSYNC_OPT_DEP_MINUTES'), ['text', 6]],
    // #32: кому слать алерты уровня error в мессенджер (ID пользователей через запятую; пусто — только уведомления админки)
    ['alert_user_ids', Loc::getMessage('DSEFREMOV_TASKSYNC_OPT_ALERT_USERS'), ['text', 30]],
];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && check_bitrix_sessid() && isset($_POST['save'])) {
    foreach ($options as [$name]) {
        Option::set($moduleId, $name, trim((string) ($_POST[$name] ?? '')));
    }
    // права модуля (вкладка «Доступ»): R — просмотр страниц синхронизации, W — действия (#32)
    $module_id = $moduleId;
    $Update = 'Y';
    $REQUEST_METHOD = 'POST';
    ob_start();
    require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/admin/group_rights.php';
    ob_end_clean();
    LocalRedirect($APPLICATION->GetCurPage() . '?mid=' . urlencode($moduleId) . '&lang=' . LANGUAGE_ID);
}

// push-сервер обязателен (README «Требования»): без него не синхронизируются файлы в чатах задач
\Bitrix\Main\Loader::includeModule($moduleId);
$pushProblem = \Dsefremov\Tasksync\Bitrix\PushServer::problem();
if ($pushProblem !== null) {
    CAdminMessage::ShowMessage([
        'TYPE' => 'ERROR',
        'MESSAGE' => Loc::getMessage('DSEFREMOV_TASKSYNC_PUSH_MISSING'),
        'DETAILS' => htmlspecialcharsbx((string) Loc::getMessage('DSEFREMOV_TASKSYNC_PUSH_MISSING_DETAILS', ['#REASON#' => $pushProblem])),
        'HTML' => true,
    ]);
} else {
    CAdminMessage::ShowMessage(['TYPE' => 'OK', 'MESSAGE' => Loc::getMessage('DSEFREMOV_TASKSYNC_PUSH_OK')]);
}

// метка эпохи (#29, ADR-028) под DOCUMENT_ROOT попадает в бэкап файлов сайта — восстановление стенд сам не увидит
$epochWarning = \Dsefremov\Tasksync\Bitrix\ServiceFactory::epochMarkerWarning();
if ($epochWarning !== null) {
    CAdminMessage::ShowMessage([
        'TYPE' => 'ERROR',
        'MESSAGE' => Loc::getMessage('DSEFREMOV_TASKSYNC_EPOCH_MARKER_WARN'),
        'DETAILS' => htmlspecialcharsbx($epochWarning),
        'HTML' => true,
    ]);
}

$tabControl = new CAdminTabControl('tabControl', [
    ['DIV' => 'main', 'TAB' => Loc::getMessage('DSEFREMOV_TASKSYNC_TAB_MAIN'), 'TITLE' => Loc::getMessage('DSEFREMOV_TASKSYNC_TAB_MAIN')],
    ['DIV' => 'rights', 'TAB' => Loc::getMessage('MAIN_TAB_RIGHTS'), 'TITLE' => Loc::getMessage('MAIN_TAB_TITLE_RIGHTS')],
]);
?>
<form method="post" action="<?= $APPLICATION->GetCurPage() ?>?mid=<?= urlencode($moduleId) ?>&amp;lang=<?= LANGUAGE_ID ?>">
<?= bitrix_sessid_post() ?>
<?php $tabControl->Begin(); $tabControl->BeginNextTab(); ?>
<?php foreach ($options as [$name, $label, $type]): ?>
    <tr>
        <td width="40%"><label for="<?= $name ?>"><?= htmlspecialcharsbx((string) $label) ?></label></td>
        <td width="60%"><input type="text" size="<?= (int) $type[1] ?>" id="<?= $name ?>" name="<?= $name ?>"
            value="<?= htmlspecialcharsbx(Option::get($moduleId, $name)) ?>"></td>
    </tr>
<?php endforeach; ?>
    <tr><td colspan="2"><?= htmlspecialcharsbx((string) Loc::getMessage('DSEFREMOV_TASKSYNC_SECRETS_NOTE')) ?></td></tr>
<?php $tabControl->BeginNextTab(); ?>
<?php $module_id = $moduleId; require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/admin/group_rights.php'; ?>
<?php $tabControl->Buttons(); ?>
    <input type="submit" name="save" value="<?= htmlspecialcharsbx((string) Loc::getMessage('MAIN_SAVE')) ?>" class="adm-btn-save">
<?php $tabControl->End(); ?>
</form>
