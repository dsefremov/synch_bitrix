<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Bitrix\Disk;

use Bitrix\Main\Event;
use Dsefremov\Tasksync\Bitrix\ActingUser;
use Dsefremov\Tasksync\Bitrix\ServiceFactory;
use Dsefremov\Tasksync\Entity\File\FileHandler;
use Dsefremov\Tasksync\Entity\Task\TaskHandler;
use Dsefremov\Tasksync\Envelope\Envelope;
use Dsefremov\Tasksync\Module;
use Dsefremov\Tasksync\Sync\NodeRefs;
use Dsefremov\Tasksync\Sync\SyncContext;

/**
 * disk:onAfterAddVersion / onAfterRenameObject (#25): новая версия или имя уже синхронизируемого файла.
 * Повторная правка тем же автором в течение 5 минут склеивается с последней версией (File::addVersion →
 * joinVersion) без onAfterAddVersion — поэтому содержимое ловит ещё ORM FileTable::OnAfterUpdate по FILE_ID
 * (проверено на стендах, ревью этапа 3, п. 13); лишние срабатывания отсекает отпечаток снимка.
 * Файлы, о которых модуль не знает, не трогаем — они попадут в синхронизацию, когда их прикрепят к задаче
 * или сообщению; копия известного файла (ADR-032) правится как он сам.
 */
final class DiskEvents
{
    public static function onAfterAddVersion(mixed $event): void
    {
        $version = $event instanceof Event ? $event->getParameter(0) : $event;
        if (\is_object($version) && method_exists($version, 'getObjectId')) {
            self::record((int) $version->getObjectId());
        }
    }

    /** ORM \Bitrix\Disk\Internals\File::OnAfterUpdate: сменилось содержимое (FILE_ID) или имя файла */
    public static function onFileUpdate(mixed $event): void
    {
        if (!$event instanceof Event) {
            return;
        }
        $fields = $event->getParameter('fields');
        if (!\is_array($fields) || (!\array_key_exists('FILE_ID', $fields) && !\array_key_exists('NAME', $fields))) {
            return;
        }
        $primary = $event->getParameter('id');
        self::record((int) (\is_array($primary) ? ($primary['ID'] ?? 0) : $primary));
    }

    public static function onAfterRenameObject(mixed $event): void
    {
        $object = $event instanceof Event ? $event->getParameter(0) : $event;
        if ($object instanceof \Bitrix\Disk\File) {
            self::record((int) $object->getId());
        }
    }

    /**
     * ORM AttachedObject::OnAfterAdd (и открепление): новое вложение задачи сохраняется после OnTaskUpdate (в момент события
     * задачи его ещё нет) — задача уходит ещё раз с актуальными вложениями (лишнее отсечёт отпечаток снимка)
     */
    public static function onAttachedObjectAdd(mixed $event): void
    {
        $fields = $event instanceof Event ? $event->getParameter('fields') : null;
        if (!\is_array($fields) || ($fields['MODULE_ID'] ?? null) !== 'tasks' || ($fields['ENTITY_TYPE'] ?? null) !== \Bitrix\Tasks\Integration\Disk\Connector\Task::class) {
            return;
        }
        $taskId = (int) ($fields['ENTITY_ID'] ?? 0);
        if ($taskId <= 0 || SyncContext::isApplying()) {
            return;
        }
        try {
            $f = ServiceFactory::get();
            if ($f->node->registry->findByLocal(TaskHandler::TYPE, $taskId) !== null) {
                $f->recorder->onLocalChange(TaskHandler::TYPE, $taskId, Envelope::OP_UPSERT, ActingUser::current());
            }
        } catch (\Throwable $e) {
            AddMessage2Log(sprintf('[tasksync] вложение задачи %d: %s', $taskId, $e->getMessage()), Module::ID);
        }
    }

    /** @var array<int, int> вложение → задача (между OnDelete и OnAfterDelete строки уже нет) */
    private static array $detaching = [];

    /** ORM AttachedObject::OnDelete: запомнить задачу открепляемого вложения */
    public static function onAttachedObjectDelete(mixed $event): void
    {
        $primary = $event instanceof Event ? $event->getParameter('id') : null;
        $id = (int) (\is_array($primary) ? ($primary['ID'] ?? 0) : $primary);
        if ($id <= 0) {
            return;
        }
        $row = \Bitrix\Main\Application::getConnection()->query('SELECT MODULE_ID, ENTITY_TYPE, ENTITY_ID FROM b_disk_attached_object WHERE ID = ' . $id)->fetch();
        if (\is_array($row) && $row['MODULE_ID'] === 'tasks' && $row['ENTITY_TYPE'] === \Bitrix\Tasks\Integration\Disk\Connector\Task::class) {
            self::$detaching[$id] = (int) $row['ENTITY_ID'];
        }
    }

    /** ORM AttachedObject::OnAfterDelete: открепление сохраняется после OnTaskUpdate — задача уходит ещё раз */
    public static function onAttachedObjectAfterDelete(mixed $event): void
    {
        $primary = $event instanceof Event ? $event->getParameter('id') : null;
        $id = (int) (\is_array($primary) ? ($primary['ID'] ?? 0) : $primary);
        $taskId = self::$detaching[$id] ?? 0;
        unset(self::$detaching[$id]);
        if ($taskId > 0) {
            self::onAttachedObjectAdd(new Event('disk', 'detach', ['fields' => ['MODULE_ID' => 'tasks', 'ENTITY_TYPE' => \Bitrix\Tasks\Integration\Disk\Connector\Task::class, 'ENTITY_ID' => $taskId]]));
        }
    }

    private static function record(int $fileId): void
    {
        if ($fileId <= 0 || SyncContext::isApplying()) {
            return;
        }
        try {
            $f = ServiceFactory::get();
            if (!$f->node->handlers->has(FileHandler::TYPE)) {
                return;
            }
            if ($f->node->registry->findByLocal(FileHandler::TYPE, $fileId) === null) {
                // ADR-032: правят копию, которую Диск сделал при прикреплении, — у неё GUID исходника; правка
                // переносит GUID на копию (последняя правка — содержимое файла у пира)
                $guid = (new NodeRefs($f->node))->copyOf(FileHandler::TYPE, $fileId);
                if ($guid === null) {
                    return;
                }
                if ($f->node->registry->findByLocal(FileHandler::TYPE, $fileId) === null) { // copyOf мог уже перенести GUID
                    $f->node->registry->relink($guid, $fileId);
                }
            }
            $f->recorder->onLocalChange(FileHandler::TYPE, $fileId, Envelope::OP_UPSERT);
        } catch (\Throwable $e) {
            AddMessage2Log(sprintf('[tasksync] файл %d: %s', $fileId, $e->getMessage()), Module::ID);
        }
    }
}
