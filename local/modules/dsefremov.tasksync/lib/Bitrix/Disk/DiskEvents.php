<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Bitrix\Disk;

use Bitrix\Main\Event;
use Dsefremov\Tasksync\Bitrix\ServiceFactory;
use Dsefremov\Tasksync\Entity\File\FileHandler;
use Dsefremov\Tasksync\Envelope\Envelope;
use Dsefremov\Tasksync\Module;
use Dsefremov\Tasksync\Sync\SyncContext;

/**
 * disk:onAfterAddVersion / onAfterRenameObject (#25): новая версия или имя уже синхронизируемого файла.
 * Файлы, о которых модуль не знает, не трогаем — они попадут в синхронизацию, когда их прикрепят к задаче
 * или сообщению.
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

    public static function onAfterRenameObject(mixed $event): void
    {
        $object = $event instanceof Event ? $event->getParameter(0) : $event;
        if ($object instanceof \Bitrix\Disk\File) {
            self::record((int) $object->getId());
        }
    }

    private static function record(int $fileId): void
    {
        if ($fileId <= 0 || SyncContext::isApplying()) {
            return;
        }
        try {
            $f = ServiceFactory::get();
            if ($f->node->handlers->has(FileHandler::TYPE) && $f->node->registry->findByLocal(FileHandler::TYPE, $fileId) !== null) {
                $f->recorder->onLocalChange(FileHandler::TYPE, $fileId, Envelope::OP_UPSERT);
            }
        } catch (\Throwable $e) {
            AddMessage2Log(sprintf('[tasksync] файл %d: %s', $fileId, $e->getMessage()), Module::ID);
        }
    }
}
