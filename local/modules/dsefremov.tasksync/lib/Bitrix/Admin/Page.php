<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Bitrix\Admin;

use Bitrix\Main\Localization\Loc;
use Dsefremov\Tasksync\Module;

/**
 * Общее для страниц админки (#31, #32): права модуля (R — просмотр, W — действия), CSRF (check_bitrix_sessid на
 * каждом POST и групповом действии), сообщения после действия (PRG через сессию), ссылки и форматирование.
 * Оформление — только штатные классы ядра (adm-*); логика — в сервисах модуля (те же, что у CLI).
 */
final class Page
{
    public const RIGHT_READ = 'R';
    public const RIGHT_WRITE = 'W';
    private const FLASH = 'DSEFREMOV_TASKSYNC_ADMIN_FLASH';

    public static function init(): void
    {
        \Bitrix\Main\Loader::includeModule(Module::ID);
        Loc::loadMessages(\dirname(__DIR__, 3) . '/admin/messages.php');
        self::requireRead();
        \Dsefremov\Tasksync\Bitrix\Install\PortalMigration::runIfBehind();
    }

    public static function right(): string
    {
        global $APPLICATION;

        return (string) $APPLICATION->GetGroupRight(Module::ID);
    }

    public static function requireRead(): void
    {
        global $APPLICATION;
        if (self::right() < self::RIGHT_READ) {
            $APPLICATION->AuthForm(Loc::getMessage('ACCESS_DENIED'));
        }
    }

    public static function canWrite(): bool
    {
        return self::right() >= self::RIGHT_WRITE;
    }

    /** @param array<string, string|int> $replace */
    public static function msg(string $key, array $replace = []): string
    {
        $r = [];
        foreach ($replace as $k => $v) {
            $r['#' . $k . '#'] = (string) $v;
        }

        return (string) (Loc::getMessage('DSEFREMOV_TASKSYNC_ADM_' . $key, $r) ?? $key);
    }

    public static function h(mixed $value): string
    {
        return htmlspecialcharsbx(\is_scalar($value) || $value === null ? (string) $value : (string) json_encode($value, JSON_UNESCAPED_UNICODE));
    }

    /** @param array<string, scalar> $params */
    public static function url(string $page, array $params = []): string
    {
        return '/bitrix/admin/' . AdminFiles::PREFIX . $page . '.php?' . http_build_query(['lang' => LANGUAGE_ID] + $params);
    }

    public static function time(?int $ts): string
    {
        return $ts === null || $ts <= 0 ? '—' : date('d.m.Y H:i:s', $ts);
    }

    public static function ago(?int $ts, int $now): string
    {
        if ($ts === null || $ts <= 0) {
            return self::msg('NEVER');
        }
        $d = max(0, $now - $ts);

        return self::time($ts) . ' (' . ($d < 120 ? self::msg('AGO_SEC', ['N' => $d]) : self::msg('AGO_MIN', ['N' => intdiv($d, 60)])) . ')';
    }

    /** Ссылка на сущность портала по локальному ID (задача, пользователь, группа), иначе — тип и ID */
    public static function entity(string $type, ?int $localId): string
    {
        if ($localId === null) {
            return self::h($type);
        }
        $url = match ($type) {
            'task' => '/company/personal/user/0/tasks/task/view/' . $localId . '/',
            'user' => '/company/personal/user/' . $localId . '/',
            'group' => '/workgroups/group/' . $localId . '/',
            default => null,
        };

        return self::h($type) . ' ' . ($url === null ? '#' . $localId : '<a href="' . self::h($url) . '" target="_blank">#' . $localId . '</a>');
    }

    /** Действие формы: только POST, только с правом W и верным sessid; иначе null (и сообщение об ошибке) */
    public static function postAction(): ?string
    {
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !isset($_POST['tasksync_action'])) {
            return null;
        }
        if (!check_bitrix_sessid()) {
            self::flash('ERROR', self::msg('ERR_SESSID'));

            return null;
        }
        if (!self::canWrite()) {
            self::flash('ERROR', self::msg('ERR_RIGHTS'));

            return null;
        }

        return (string) $_POST['tasksync_action'];
    }

    public static function flash(string $type, string $message, string $details = ''): void
    {
        $_SESSION[self::FLASH][] = ['TYPE' => $type, 'MESSAGE' => $message, 'DETAILS' => $details];
    }

    public static function showFlash(): void
    {
        foreach ($_SESSION[self::FLASH] ?? [] as $m) {
            \CAdminMessage::ShowMessage(['TYPE' => $m['TYPE'], 'MESSAGE' => $m['MESSAGE'], 'DETAILS' => nl2br(self::h($m['DETAILS'])), 'HTML' => true]);
        }
        unset($_SESSION[self::FLASH]);
    }

    /** Выполнить действие страницы: итог — сообщение, исключение — ошибка; затем редирект (PRG) */
    public static function run(string $title, callable $fn, string $redirect): never
    {
        try {
            $result = $fn();
            self::flash('OK', $title, \is_string($result) ? $result : (string) json_encode($result, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        } catch (\Throwable $e) {
            self::flash('ERROR', $title . ': ' . self::msg('ERR_FAILED'), $e->getMessage());
        }
        LocalRedirect($redirect);
        exit;
    }

    /**
     * Кнопка действия — отдельная POST-форма с sessid.
     *
     * @param array<string, scalar> $hidden
     */
    public static function button(string $action, string $label, bool $enabled = true, string $confirm = '', array $hidden = [], bool $primary = false): string
    {
        $html = '<form method="post" style="display:inline-block;margin:0 6px 6px 0">' . bitrix_sessid_post()
            . '<input type="hidden" name="tasksync_action" value="' . self::h($action) . '">';
        foreach ($hidden as $k => $v) {
            $html .= '<input type="hidden" name="' . self::h($k) . '" value="' . self::h($v) . '">';
        }
        $onclick = $confirm === '' ? '' : ' onclick="return confirm(\'' . \CUtil::JSEscape($confirm) . '\')"';

        return $html . '<input type="submit" value="' . self::h($label) . '"' . ($primary ? ' class="adm-btn-save"' : '')
            . ($enabled && self::canWrite() ? '' : ' disabled') . $onclick . '></form>';
    }

    /** Строка «ключ — значение» в таблице вкладки (adm-detail-content-table) */
    public static function row(string $label, string $valueHtml): string
    {
        return '<tr><td width="40%" class="adm-detail-content-cell-l">' . self::h($label) . ':</td><td width="60%" class="adm-detail-content-cell-r">' . $valueHtml . '</td></tr>';
    }

    /** Фильтр периода: строка даты из формы → unix-время */
    public static function parseTime(mixed $value, bool $endOfDay = false): ?int
    {
        if (!\is_string($value) || trim($value) === '') {
            return null;
        }
        $ts = strtotime(trim($value) . (preg_match('/^\d{1,2}\.\d{1,2}\.\d{4}$/', trim($value)) === 1 && $endOfDay ? ' 23:59:59' : ''));

        return $ts === false ? null : $ts;
    }
}
