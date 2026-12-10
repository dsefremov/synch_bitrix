<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Bitrix\Admin;

use Bitrix\Main\Config\Option;
use Dsefremov\Tasksync\Module;
use Dsefremov\Tasksync\Sync\Node;

/**
 * Доставка алертов (#32, ADR-030): уведомления админки (CAdminNotify, тег на код алерта) и, если задана опция
 * alert_user_ids, — уведомление мессенджера этим пользователям (только уровень error). Алерт появился — одно
 * уведомление; пропал — уведомление админки снимается. Вызывается воркером раз за прогон (cli/worker.php).
 */
final class AlertNotifier
{
    private const TAG = 'dsefremov_tasksync_alert_';
    private const SEEN = 'alert_seen:';

    /**
     * @param list<array{code: string, level: string, text: string}> $alerts
     *
     * @return list<string> что сделано
     */
    public static function sync(Node $node, array $alerts): array
    {
        $log = [];
        $active = [];
        $existing = [];
        $list = \CAdminNotify::GetList([], ['MODULE_ID' => Module::ID, 'LID' => 'ru']);
        while (\is_object($list) && \is_array($row = $list->Fetch())) {
            $existing[(string) ($row['TAG'] ?? '')] = (string) ($row['MESSAGE'] ?? '');
        }
        foreach ($alerts as $a) {
            if ($a['level'] === 'info') {
                continue;
            }
            $active[$a['code']] = true;
            $tag = self::TAG . $a['code'];
            $message = sprintf('Синхронизация задач (%s): %s — <a href="/bitrix/admin/dsefremov_tasksync_status.php?lang=ru">%s</a>', $node->nodeId, htmlspecialcharsbx($a['text']), 'состояние пары');
            if ($node->cursors->get(self::SEEN . $a['code']) !== 0) {
                // уже уведомляли: текст изменился (например, число записей) — обновить уведомление, если его не закрыли
                if (isset($existing[$tag]) && $existing[$tag] !== $message) {
                    \CAdminNotify::Add(['MESSAGE' => $message, 'TAG' => $tag, 'MODULE_ID' => Module::ID, 'ENABLE_CLOSE' => 'Y',
                        'NOTIFY_TYPE' => $a['level'] === 'error' ? \CAdminNotify::TYPE_ERROR : \CAdminNotify::TYPE_NORMAL]);
                }
                continue;
            }
            $node->cursors->set(self::SEEN . $a['code'], $node->now());
            \CAdminNotify::Add([
                'MESSAGE' => $message,
                'TAG' => $tag,
                'MODULE_ID' => Module::ID,
                'ENABLE_CLOSE' => 'Y',
                'NOTIFY_TYPE' => $a['level'] === 'error' ? \CAdminNotify::TYPE_ERROR : \CAdminNotify::TYPE_NORMAL,
            ]);
            $log[] = 'алерт ' . $a['code'] . ': уведомление админки';
            if ($a['level'] === 'error' && \Bitrix\Main\Loader::includeModule('im')) {
                foreach (array_filter(array_map('intval', explode(',', (string) Option::get(Module::ID, 'alert_user_ids', '')))) as $userId) {
                    \CIMNotify::Add([
                        'TO_USER_ID' => $userId,
                        'NOTIFY_TYPE' => IM_NOTIFY_SYSTEM,
                        'NOTIFY_MODULE' => Module::ID,
                        'NOTIFY_EVENT' => 'alert',
                        'NOTIFY_TAG' => self::TAG . $a['code'],
                        'NOTIFY_MESSAGE' => sprintf('Синхронизация задач (%s): %s', $node->nodeId, $a['text']),
                    ]);
                    $log[] = 'алерт ' . $a['code'] . ': мессенджер пользователю ' . $userId;
                }
            }
        }
        foreach ($node->db->fetchAll("SELECT NAME FROM b_tasksync_cursor WHERE NAME LIKE 'alert_seen:%'") as $row) {
            $code = substr((string) $row['NAME'], \strlen(self::SEEN));
            if (!isset($active[$code])) {
                $node->db->execute('DELETE FROM b_tasksync_cursor WHERE NAME = ?', [(string) $row['NAME']]);
                \CAdminNotify::DeleteByTag(self::TAG . $code);
                unset($existing[self::TAG . $code]);
                $log[] = 'алерт ' . $code . ' снят';
            }
        }
        // уведомления, оставшиеся без отметки (сброс курсоров, переустановка модуля): прошедшие алерты тоже снять
        foreach (array_keys($existing) as $tag) {
            if (str_starts_with($tag, self::TAG) && !isset($active[substr($tag, \strlen(self::TAG))])) {
                \CAdminNotify::DeleteByTag($tag);
                $log[] = 'алерт ' . substr($tag, \strlen(self::TAG)) . ' снят (без отметки)';
            }
        }

        return $log;
    }
}
