<?php

declare(strict_types=1);

/**
 * Регистратор событий для прототипов этапа 1 (#5–#12). Не часть модуля.
 * Подключается двумя способами:
 *  - в CLI-сценариях: probe_listen([...]) вешает обработчики на время процесса;
 *  - для действий через веб-интерфейс: p00_probe.php register — постоянные обработчики ProbeWeb
 *    (b_module_to_module, TO_MODULE_ID=main), класс подключается из /local/php_interface/init.php стенда;
 *    запись в /opt/www/upload/tasksync-probe.jsonl.
 */

use Bitrix\Main\EventManager;

const PROBE_LOG = '/opt/www/upload/tasksync-probe.jsonl';

/** Какие события слушаем: модуль => [события] */
function probe_events(): array
{
    return [
        'tasks' => [
            'OnBeforeTaskAdd', 'OnTaskAdd', 'OnBeforeTaskUpdate', 'OnTaskUpdate', 'onTaskUpdateInternal',
            'OnBeforeTaskDelete', 'OnTaskDelete', 'OnTaskZombieDelete', 'OnAfterCommentAdd', 'OnAfterComment',
            'OnAfterCommentUpdate', 'OnTaskCommentAdd', 'OnTaskCommentUpdate', 'OnTaskCommentDelete',
            // ORM-события таблиц (D7 DataManager): задача, чек-лист задачи
            '\\Bitrix\\Tasks\\Internals\\Task::OnAfterAdd', '\\Bitrix\\Tasks\\Internals\\Task::OnAfterUpdate',
            '\\Bitrix\\Tasks\\Internals\\Task::OnAfterDelete',
            '\\Bitrix\\Tasks\\Internals\\Task\\CheckList::OnAfterAdd',
            '\\Bitrix\\Tasks\\Internals\\Task\\CheckList::OnAfterUpdate',
            '\\Bitrix\\Tasks\\Internals\\Task\\CheckList::OnAfterDelete',
            '\\Bitrix\\Tasks\\Internals\\Task\\CheckList::OnBeforeUpdate',
        ],
        'im' => ['OnAfterMessagesAdd', 'OnAfterMessagesUpdate', 'OnAfterMessagesDelete', 'OnBeforeMessagesAdd',
            'OnAfterChatRead', 'OnBeforeMessageDelete'],
        'forum' => ['onAfterMessageAdd', 'onAfterMessageUpdate', 'onAfterMessageDelete', 'OnAfterCommentAdd'],
        'recyclebin' => ['OnBeforeRecyclebinAdd', 'onAfterRecyclebinAdd', 'OnAfterRestore', 'onBeforeRestore',
            'OnRecyclebinRestore', 'onAdditionalDataRequest'],
        'main' => ['OnBeforeUserAdd', 'OnAfterUserAdd', 'OnBeforeEventAdd', 'OnBeforeEventSend', 'OnBeforeMailSend',
            'OnAfterUserRegister', 'OnUserTypeUpdate'],
    ];
}

/** Сжатое представление аргументов события: скаляры, массивы (усечённые), объекты по классу и id */
function probe_dump(mixed $value, int $depth = 0): mixed
{
    if ($depth > 4) {
        return '…';
    }
    if ($value instanceof \Bitrix\Main\Event) {
        return ['@event' => $value->getModuleId() . ':' . $value->getEventType(), 'params' => probe_dump($value->getParameters(), $depth + 1)];
    }
    if ($value instanceof \Bitrix\Main\Type\DateTime || $value instanceof \Bitrix\Main\Type\Date) {
        return (string) $value;
    }
    if (is_object($value)) {
        $out = ['@class' => get_class($value)];
        foreach (['getId', 'getChatId', 'getAuthorId', 'getMessage', 'getEntityType', 'getEntityId', 'getDateCreate', 'getText'] as $m) {
            if (method_exists($value, $m)) {
                try {
                    $out[$m] = probe_dump($value->$m(), $depth + 1);
                } catch (\Throwable) {
                }
            }
        }
        if ($value instanceof \ArrayAccess && method_exists($value, 'toArray')) {
            try {
                $out['toArray'] = probe_dump($value->toArray(), $depth + 1);
            } catch (\Throwable) {
            }
        }

        return $out;
    }
    if (is_array($value)) {
        $out = [];
        $i = 0;
        foreach ($value as $k => $v) {
            if (++$i > 40) {
                $out['…'] = count($value) - 40 . ' more';
                break;
            }
            $out[$k] = probe_dump($v, $depth + 1);
        }

        return $out;
    }
    if (is_string($value) && mb_strlen($value) > 300) {
        return mb_substr($value, 0, 300) . '…';
    }

    return $value;
}

$GLOBALS['PROBE_EVENTS'] = [];

function probe_record(string $module, string $event, array $args): void
{
    $row = ['t' => date('H:i:s'), 'module' => $module, 'event' => $event, 'args' => probe_dump($args)];
    $GLOBALS['PROBE_EVENTS'][] = $row;
    if (PHP_SAPI !== 'cli') {
        $row['uri'] = $_SERVER['REQUEST_URI'] ?? '';
        @file_put_contents(PROBE_LOG, json_encode($row, JSON_UNESCAPED_UNICODE) . "\n", FILE_APPEND);
    }
}

/** CLI: слушать события в текущем процессе */
function probe_listen(?array $events = null): void
{
    $em = EventManager::getInstance();
    foreach ($events ?? probe_events() as $module => $names) {
        foreach ($names as $name) {
            $em->addEventHandler($module, $name, static function (...$args) use ($module, $name) {
                probe_record($module, $name, $args);
            });
        }
    }
}

/** Снять накопленное (и вывести названия событий) */
function probe_take(): array
{
    $events = $GLOBALS['PROBE_EVENTS'];
    $GLOBALS['PROBE_EVENTS'] = [];

    return $events;
}

function probe_names(array $events): array
{
    return array_map(static fn ($e) => $e['module'] . ':' . $e['event'], $events);
}

/** Постоянный обработчик для веб-запросов: вызывается ядром как ProbeWeb::<module>__<event>(...) */
final class ProbeWeb
{
    public static function __callStatic(string $name, array $args): mixed
    {
        if (PHP_SAPI === 'cli') {
            return null; // в CLI-сценариях события ловит probe_listen()
        }
        [$module, $event] = explode('__', $name, 2) + [1 => ''];
        probe_record($module, str_replace('_BS_', '\\', str_replace('_CC_', '::', $event)), $args);

        return null;
    }
}
