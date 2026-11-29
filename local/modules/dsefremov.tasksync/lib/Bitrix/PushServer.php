<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Bitrix;

use Bitrix\Main\Loader;

/**
 * Push-сервер портала — обязательное требование модуля (README «Требования», ADR-021): без него im
 * отключает файлы в чатах (CIMDisk::Enabled проверяет CPullOptions::GetNginxStatus), и вложения
 * комментариев не синхронизируются. Проверка для страницы настроек и установщика.
 */
final class PushServer
{
    public const NOTIFY_TAG = 'dsefremov_tasksync_push_server';

    /** @return string|null причина, по которой push-сервер не годится; null — настроен */
    public static function problem(): ?string
    {
        if (!Loader::includeModule('pull')) {
            return 'модуль pull (Push and Pull) не установлен';
        }
        if (!\CPullOptions::GetNginxStatus()) {
            return 'push-сервер не включён (Настройки модуля Push and Pull / блок pull в /bitrix/.settings.php)';
        }
        if (Loader::includeModule('im') && class_exists(\CIMDisk::class) && !\CIMDisk::Enabled()) {
            return 'im не разрешает файлы в чатах (CIMDisk::Enabled = false)';
        }

        return null;
    }

    /** Уведомление в админке после установки, если push-сервера нет (установка не блокируется) */
    public static function notifyIfMissing(string $moduleId, string $message): void
    {
        \CAdminNotify::DeleteByTag(self::NOTIFY_TAG);
        $problem = self::problem();
        if ($problem !== null) {
            \CAdminNotify::Add([
                'MESSAGE' => $message . ' ' . $problem . '.',
                'TAG' => self::NOTIFY_TAG,
                'MODULE_ID' => $moduleId,
                'ENABLE_CLOSE' => 'Y',
                'NOTIFY_TYPE' => \CAdminNotify::TYPE_ERROR,
            ]);
        }
    }
}
