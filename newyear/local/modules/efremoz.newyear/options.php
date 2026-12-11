<?php

declare(strict_types=1);

/**
 * Страница настроек модуля «Новогоднее настроение»:
 * Настройки → Настройки продукта → Настройки модулей → «Новогоднее настроение».
 */

use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Efremoz\Newyear\Assets;
use Efremoz\Newyear\Settings;

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true) {
    die();
}

$moduleId = 'efremoz.newyear';

global $APPLICATION, $USER;

Loc::loadMessages(__FILE__);

if (!is_object($USER) || !$USER->IsAdmin()) {
    CAdminMessage::ShowMessage(Loc::getMessage('EFREMOZ_NEWYEAR_OPT_ACCESS_DENIED'));

    return;
}

if (!Loader::includeModule($moduleId)) {
    return;
}

$request = \Bitrix\Main\Context::getCurrent()->getRequest();
$self = $APPLICATION->GetCurPage() . '?mid=' . urlencode($moduleId) . '&lang=' . urlencode((string) LANGUAGE_ID);

$tabs = [
    [
        'DIV' => 'edit1',
        'TAB' => Loc::getMessage('EFREMOZ_NEWYEAR_OPT_TAB'),
        'ICON' => '',
        'TITLE' => Loc::getMessage('EFREMOZ_NEWYEAR_OPT_TAB_TITLE'),
    ],
];
$tabControl = new CAdminTabControl('efremozNewyearTabControl', $tabs);

$errors = [];
$notice = '';
$values = Settings::get();

if ($request->isPost() && check_bitrix_sessid()) {
    if ($request->getPost('RestoreDefaults') !== null && $request->getPost('RestoreDefaults') !== '') {
        Settings::reset();
        LocalRedirect($self . '&reset=Y&' . $tabControl->ActiveTabParam());
    } elseif ($request->getPost('Update') !== null && $request->getPost('Update') !== '') {
        [$values, $errors] = Settings::validate([
            'active' => $request->getPost('active'),
            'from' => $request->getPost('period_from'),
            'to' => $request->getPost('period_to'),
            'style' => $request->getPost('default_style'),
            'snowDefault' => $request->getPost('default_enabled'),
            'garlandDefault' => $request->getPost('default_garland'),
            'showButton' => $request->getPost('show_button'),
        ]);
        if ($errors === []) {
            Settings::save($values);
            LocalRedirect($self . '&saved=Y&' . $tabControl->ActiveTabParam());
        }
    }
}

if ($request->get('saved') === 'Y') {
    $notice = (string) Loc::getMessage('EFREMOZ_NEWYEAR_OPT_SAVED');
} elseif ($request->get('reset') === 'Y') {
    $notice = (string) Loc::getMessage('EFREMOZ_NEWYEAR_OPT_RESET_DONE');
}

if ($errors !== []) {
    CAdminMessage::ShowMessage([
        'TYPE' => 'ERROR',
        'MESSAGE' => Loc::getMessage('EFREMOZ_NEWYEAR_OPT_ERRORS'),
        'DETAILS' => implode('<br>', array_map('htmlspecialcharsbx', $errors)),
        'HTML' => true,
    ]);
} elseif ($notice !== '') {
    CAdminMessage::ShowMessage(['TYPE' => 'OK', 'MESSAGE' => $notice]);
}

// Публичные копии JS и CSS (/local/js/efremoz.newyear) должны совпадать с файлами модуля: иначе файлы модуля заменили
// без переустановки или обновления (см. Assets). Только предупреждение, ничего не записываем.
if (!Assets::isPublicCopyActual((string) $_SERVER['DOCUMENT_ROOT'])) {
    CAdminMessage::ShowMessage(['TYPE' => 'ERROR', 'MESSAGE' => Loc::getMessage('EFREMOZ_NEWYEAR_OPT_ASSETS_STALE')]);
}

$now = Settings::now();
$showing = Settings::isShowing($now);
$tzInfo = str_replace(
    ['#TZ#', '#NOW#', '#STATE#'],
    [
        htmlspecialcharsbx(Settings::portalTimeZone()->getName()),
        htmlspecialcharsbx($now->format('d.m H:i')),
        Loc::getMessage($showing ? 'EFREMOZ_NEWYEAR_OPT_STATE_ON' : 'EFREMOZ_NEWYEAR_OPT_STATE_OFF'),
    ],
    (string) Loc::getMessage('EFREMOZ_NEWYEAR_OPT_TZ')
);

$labels = Settings::styleLabels();
$noteStyle = 'color:#7d8c96;font-size:12px;line-height:1.4;margin-top:4px;';
$formatPattern = '\s*\d{1,2}\.\d{1,2}\s+\d{1,2}:\d{2}\s*';

$tabControl->Begin();
?>
<form method="post" action="<?= htmlspecialcharsbx($self) ?>" name="efremoz_newyear_form">
    <?= bitrix_sessid_post() ?>
    <?php $tabControl->BeginNextTab(); ?>
    <tr>
        <td width="40%"><label for="efremoz_active"><?= Loc::getMessage('EFREMOZ_NEWYEAR_OPT_ACTIVE') ?></label></td>
        <td width="60%">
            <input type="checkbox" id="efremoz_active" name="active" value="Y"<?= $values['active'] === 'Y' ? ' checked' : '' ?>>
        </td>
    </tr>
    <tr>
        <td><label for="efremoz_from"><?= Loc::getMessage('EFREMOZ_NEWYEAR_OPT_FROM') ?></label></td>
        <td>
            <input type="text" id="efremoz_from" name="period_from" size="14" maxlength="11" required
                   pattern="<?= htmlspecialcharsbx($formatPattern) ?>"
                   placeholder="<?= htmlspecialcharsbx((string) Loc::getMessage('EFREMOZ_NEWYEAR_OPT_FORMAT')) ?>"
                   value="<?= htmlspecialcharsbx($values['from']) ?>">
        </td>
    </tr>
    <tr>
        <td><label for="efremoz_to"><?= Loc::getMessage('EFREMOZ_NEWYEAR_OPT_TO') ?></label></td>
        <td>
            <input type="text" id="efremoz_to" name="period_to" size="14" maxlength="11" required
                   pattern="<?= htmlspecialcharsbx($formatPattern) ?>"
                   placeholder="<?= htmlspecialcharsbx((string) Loc::getMessage('EFREMOZ_NEWYEAR_OPT_FORMAT')) ?>"
                   value="<?= htmlspecialcharsbx($values['to']) ?>">
        </td>
    </tr>
    <tr>
        <td></td>
        <td>
            <div style="<?= $noteStyle ?>"><?= Loc::getMessage('EFREMOZ_NEWYEAR_OPT_PERIOD_NOTE') ?></div>
            <div style="<?= $noteStyle ?>"><?= Loc::getMessage('EFREMOZ_NEWYEAR_OPT_PERIOD_NOTE2') ?></div>
            <div style="<?= $noteStyle ?>"><?= $tzInfo ?></div>
        </td>
    </tr>
    <tr>
        <td><label for="efremoz_style"><?= Loc::getMessage('EFREMOZ_NEWYEAR_OPT_STYLE') ?></label></td>
        <td>
            <select id="efremoz_style" name="default_style">
                <?php foreach ($labels as $id => $label) : ?>
                    <option value="<?= htmlspecialcharsbx($id) ?>"<?= $values['style'] === $id ? ' selected' : '' ?>>
                        <?= htmlspecialcharsbx($label) ?><?= $id === Settings::DEFAULT_STYLE ? htmlspecialcharsbx((string) Loc::getMessage('EFREMOZ_NEWYEAR_OPT_STYLE_DEFAULT_MARK')) : '' ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </td>
    </tr>
    <tr>
        <td></td>
        <td>
            <div style="<?= $noteStyle ?>"><?= Loc::getMessage('EFREMOZ_NEWYEAR_OPT_STYLE_NOTE') ?></div>
        </td>
    </tr>
    <tr>
        <td><label for="efremoz_snow_default"><?= Loc::getMessage('EFREMOZ_NEWYEAR_OPT_SNOW_DEFAULT') ?></label></td>
        <td>
            <select id="efremoz_snow_default" name="default_enabled">
                <option value="Y"<?= $values['snowDefault'] === 'Y' ? ' selected' : '' ?>><?= Loc::getMessage('EFREMOZ_NEWYEAR_OPT_SNOW_DEFAULT_ON') ?></option>
                <option value="N"<?= $values['snowDefault'] === 'N' ? ' selected' : '' ?>><?= Loc::getMessage('EFREMOZ_NEWYEAR_OPT_SNOW_DEFAULT_OFF') ?></option>
            </select>
        </td>
    </tr>
    <tr>
        <td></td>
        <td>
            <div style="<?= $noteStyle ?>"><?= Loc::getMessage('EFREMOZ_NEWYEAR_OPT_SNOW_DEFAULT_NOTE') ?></div>
        </td>
    </tr>
    <tr>
        <td><label for="efremoz_garland_default"><?= Loc::getMessage('EFREMOZ_NEWYEAR_OPT_GARLAND_DEFAULT') ?></label></td>
        <td>
            <select id="efremoz_garland_default" name="default_garland">
                <option value="Y"<?= $values['garlandDefault'] === 'Y' ? ' selected' : '' ?>><?= Loc::getMessage('EFREMOZ_NEWYEAR_OPT_GARLAND_DEFAULT_ON') ?></option>
                <option value="N"<?= $values['garlandDefault'] === 'N' ? ' selected' : '' ?>><?= Loc::getMessage('EFREMOZ_NEWYEAR_OPT_GARLAND_DEFAULT_OFF') ?></option>
            </select>
        </td>
    </tr>
    <tr>
        <td></td>
        <td>
            <div style="<?= $noteStyle ?>"><?= Loc::getMessage('EFREMOZ_NEWYEAR_OPT_GARLAND_DEFAULT_NOTE') ?></div>
        </td>
    </tr>
    <tr>
        <td><label for="efremoz_show_button"><?= Loc::getMessage('EFREMOZ_NEWYEAR_OPT_SHOW_BUTTON') ?></label></td>
        <td>
            <select id="efremoz_show_button" name="show_button">
                <option value="Y"<?= $values['showButton'] === 'Y' ? ' selected' : '' ?>><?= Loc::getMessage('EFREMOZ_NEWYEAR_OPT_SHOW_BUTTON_YES') ?></option>
                <option value="N"<?= $values['showButton'] === 'N' ? ' selected' : '' ?>><?= Loc::getMessage('EFREMOZ_NEWYEAR_OPT_SHOW_BUTTON_NO') ?></option>
            </select>
        </td>
    </tr>
    <tr>
        <td></td>
        <td>
            <div style="<?= $noteStyle ?>"><?= Loc::getMessage('EFREMOZ_NEWYEAR_OPT_SHOW_BUTTON_NOTE') ?></div>
        </td>
    </tr>
    <?php $tabControl->Buttons(); ?>
    <input type="submit" name="Update" value="<?= htmlspecialcharsbx((string) Loc::getMessage('EFREMOZ_NEWYEAR_OPT_SAVE')) ?>" class="adm-btn-save">
    <input type="submit" name="RestoreDefaults" value="<?= htmlspecialcharsbx((string) Loc::getMessage('EFREMOZ_NEWYEAR_OPT_RESET')) ?>"
           onclick="return confirm('<?= CUtil::JSEscape((string) Loc::getMessage('EFREMOZ_NEWYEAR_OPT_RESET_CONFIRM')) ?>');">
    <?php $tabControl->End(); ?>
</form>
