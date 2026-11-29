<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Bitrix\Im;

use Dsefremov\Tasksync\Bitrix\ServiceFactory;
use Dsefremov\Tasksync\Entity\Chat\ChatMessageHandler;
use Dsefremov\Tasksync\Envelope\Envelope;
use Dsefremov\Tasksync\Module;
use Dsefremov\Tasksync\Sync\SyncContext;

/**
 * im:OnAfterMessagesAdd/Update/Delete (#24, prototypes/README #5). Только чат задачи (CHAT_ENTITY_TYPE =
 * TASKS_TASK), системные (SYSTEM=Y, AUTHOR_ID=0) — мимо. Удаление (мягкое и полное) — по реестру:
 * несинхронизированные сообщения ChangeRecorder пропускает сам.
 */
final class ChatEvents
{
    /** @param array<string, mixed> $fields */
    public static function onAfterMessagesAdd(mixed $id, array $fields = []): void
    {
        if (($fields['CHAT_ENTITY_TYPE'] ?? null) !== 'TASKS_TASK' || ($fields['SYSTEM'] ?? 'N') === 'Y' || (int) ($fields['AUTHOR_ID'] ?? 0) <= 0) {
            return;
        }
        self::record((int) $id, Envelope::OP_UPSERT, (int) $fields['AUTHOR_ID']);
    }

    /** @param array<string, mixed> $fields */
    public static function onAfterMessagesUpdate(mixed $id, array $fields = [], mixed $flags = null): void
    {
        if (isset($fields['CHAT_ENTITY_TYPE']) && $fields['CHAT_ENTITY_TYPE'] !== 'TASKS_TASK') {
            return;
        }
        self::record((int) $id, Envelope::OP_UPSERT, (int) ($fields['AUTHOR_ID'] ?? 0));
    }

    /** @param array<string, mixed> $fields */
    public static function onAfterMessagesDelete(mixed $id, array $fields = [], mixed $flags = null): void
    {
        if (isset($fields['CHAT_ENTITY_TYPE']) && $fields['CHAT_ENTITY_TYPE'] !== 'TASKS_TASK') {
            return;
        }
        self::record((int) $id, Envelope::OP_DELETE, (int) ($fields['AUTHOR_ID'] ?? 0));
    }

    private static function record(int $id, string $op, int $authorId): void
    {
        if ($id <= 0 || SyncContext::isApplying()) {
            return;
        }
        try {
            $f = ServiceFactory::get();
            if ($f->node->handlers->has(ChatMessageHandler::TYPE)) {
                $f->recorder->onLocalChange(ChatMessageHandler::TYPE, $id, $op, $authorId > 0 ? $authorId : null);
            }
        } catch (\Throwable $e) {
            AddMessage2Log(sprintf('[tasksync] сообщение %d (%s): %s', $id, $op, $e->getMessage()), Module::ID);
        }
    }
}
