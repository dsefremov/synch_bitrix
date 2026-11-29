<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Bitrix\Tasks;

use Dsefremov\Tasksync\Bitrix\ServiceFactory;
use Dsefremov\Tasksync\Module;
use Dsefremov\Tasksync\Sync\SyncContext;

/**
 * Новый пользователь портала — у пира могут ждать записи, которым он нужен (waiting_dep, ADR-019):
 * deps_epoch растёт, пир узнаёт об этом из hello и перепроверяет ожидающие сразу.
 */
final class UserEvents
{
    /** @param array<string, mixed> $fields */
    public static function onAfterUserAdd(array &$fields): void
    {
        if ((int) ($fields['ID'] ?? 0) <= 0 || ($fields['RESULT'] ?? true) === false || SyncContext::isApplying()) {
            return;
        }
        try {
            ServiceFactory::get()->node->bumpDepsEpoch();
        } catch (\Throwable $e) {
            AddMessage2Log('[tasksync] deps_epoch: ' . $e->getMessage(), Module::ID);
        }
    }
}
