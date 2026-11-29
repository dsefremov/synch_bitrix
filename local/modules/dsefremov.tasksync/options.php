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
    ['max_file_size_mb', Loc::getMessage('DSEFREMOV_TASKSYNC_OPT_MAX_FILE_SIZE'), ['text', 6]],
    ['outbox_batch_size', Loc::getMessage('DSEFREMOV_TASKSYNC_OPT_BATCH'), ['text', 6]],
    ['retry_max_attempts', Loc::getMessage('DSEFREMOV_TASKSYNC_OPT_RETRY'), ['text', 6]],
    ['enable_stub_handler', Loc::getMessage('DSEFREMOV_TASKSYNC_OPT_STUB'), ['text', 2]],
];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && check_bitrix_sessid() && isset($_POST['save'])) {
    foreach ($options as [$name]) {
        Option::set($moduleId, $name, trim((string) ($_POST[$name] ?? '')));
    }
    LocalRedirect($APPLICATION->GetCurPage() . '?mid=' . urlencode($moduleId) . '&lang=' . LANGUAGE_ID);
}

$tabControl = new CAdminTabControl('tabControl', [
    ['DIV' => 'main', 'TAB' => Loc::getMessage('DSEFREMOV_TASKSYNC_TAB_MAIN'), 'TITLE' => Loc::getMessage('DSEFREMOV_TASKSYNC_TAB_MAIN')],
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
<?php $tabControl->Buttons(); ?>
    <input type="submit" name="save" value="<?= htmlspecialcharsbx((string) Loc::getMessage('MAIN_SAVE')) ?>" class="adm-btn-save">
<?php $tabControl->End(); ?>
</form>
