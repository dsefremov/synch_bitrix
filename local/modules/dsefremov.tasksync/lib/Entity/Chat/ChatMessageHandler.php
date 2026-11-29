<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Entity\Chat;

use Dsefremov\Tasksync\Entity\DependencyUnavailableException;
use Dsefremov\Tasksync\Entity\File\FileHandler;
use Dsefremov\Tasksync\Entity\GuidAwareHandler;
use Dsefremov\Tasksync\Entity\OwnerDeletedException;
use Dsefremov\Tasksync\Entity\RefResolver;
use Dsefremov\Tasksync\Entity\Task\TaskGateway;
use Dsefremov\Tasksync\Entity\Task\TaskHandler;
use Dsefremov\Tasksync\Entity\User\UserHandler;
use Dsefremov\Tasksync\State\SqlOwnerStore;

/**
 * Сообщения чата задачи (#24, ADR-006/007). Снимок — задача и автор по GUID, текст, исходная дата.
 * Системные (SYSTEM=Y, без автора) и удалённые не передаются: удалённое уходит удалением. Автор, не
 * участник задачи на этом стенде, сначала становится наблюдателем (без SKIP_USER_CHECK) — изменение
 * задачи уходит пиру. Правка — текст по LWW; автор и дата не меняются.
 * Вложение комментария, которое ещё качается (очередь файлов, ADR-022), — waiting_dep (ADR-019): отправитель
 * ждёт без расхода попыток, закрытие задания скачивания будит его через deps_epoch (в im файл к готовому
 * сообщению не добавить). Не перенесённый файл (dead, больше лимита, не пришёл) — сообщение без него,
 * с пометкой «вложение не синхронизировано: <имя>, <причина>» и сигналом (этап 4, п. 1, ADR-024).
 */
final class ChatMessageHandler implements GuidAwareHandler
{
    public const TYPE = 'chat_message';

    public const SIGNAL_ATTACHMENT_WAIT = 'chat_attachment_wait';

    public const SIGNAL_ATTACHMENT_MISSING = 'chat_attachment_missing';

    public function __construct(
        private readonly ChatGateway $chat,
        private readonly TaskGateway $tasks,
        private readonly RefResolver $refs,
        private readonly SqlOwnerStore $owners,
        /** @var (\Closure(string): array{state: 'pending'|'missing', name: string, reason: string})|null состояние вложения, которого нет на Диске (Sync\AttachmentStates) */
        private readonly ?\Closure $attachmentState = null,
        /** @var (\Closure(string, string): void)|null сигнал администратору */
        private readonly ?\Closure $signal = null,
    ) {}

    public function type(): string
    {
        return self::TYPE;
    }

    public function schemaVersion(): int
    {
        return 1;
    }

    public function supportedSchemaVersions(): array
    {
        return [1];
    }

    public function snapshot(int $localId): ?array
    {
        $m = $this->chat->get($localId);
        if ($m === null || $m['SYSTEM'] || $m['DELETED'] || $m['AUTHOR_ID'] <= 0) {
            return null;
        }
        $task = $this->refs->guidOf(TaskHandler::TYPE, $m['TASK_ID']);
        $author = $this->refs->guidOf(UserHandler::TYPE, $m['AUTHOR_ID']);
        if ($task === null || $author === null) {
            return null;
        }
        $this->owners->set(self::TYPE, $localId, $m['TASK_ID']);
        $files = [];
        foreach ($m['FILE_IDS'] as $fileId) {
            $g = $this->refs->guidOf(FileHandler::TYPE, $fileId);
            if ($g !== null) {
                $files[] = $g;
            }
        }
        $out = ['TASK' => $task, 'AUTHOR' => $author, 'MESSAGE' => $m['MESSAGE'], 'DATE' => $m['DATE']];
        if ($files !== []) {
            $out['FILES'] = $files; // вложения комментария (#25); поле только у сообщений с файлами
        }

        return $out;
    }

    public function upgrade(int $fromVersion, array $fields): array
    {
        return $fields;
    }

    public function applyNew(string $guid, array $fields): int
    {
        $taskId = \is_string($fields['TASK'] ?? null) ? $this->refs->localIdOf($fields['TASK']) : null;
        if ($taskId === null || $this->tasks->get($taskId) === null) {
            throw new OwnerDeletedException('сообщение: задача удалена');
        }
        $existing = $this->chat->findByMarker($taskId, $guid);
        if ($existing !== null) {
            return $existing; // повторная доставка после сбоя: сообщение уже есть
        }
        $authorId = \is_string($fields['AUTHOR'] ?? null) ? $this->refs->localIdOf($fields['AUTHOR']) : null;
        if ($authorId === null) {
            throw new \RuntimeException('сообщение: автор не найден');
        }
        $text = \is_string($fields['MESSAGE'] ?? null) ? $fields['MESSAGE'] : '';
        $missing = [];
        foreach (\is_array($fields['FILES'] ?? null) ? $fields['FILES'] : [] as $g) {
            if (!\is_string($g) || $this->refs->localIdOf($g) !== null || $this->attachmentState === null) {
                continue;
            }
            $st = ($this->attachmentState)($g);
            if ($st['state'] === 'pending') {
                throw new DependencyUnavailableException(self::SIGNAL_ATTACHMENT_WAIT, sprintf('сообщение %s ждёт вложение «%s» (%s): %s; без расхода попыток, проснётся по закрытию задания скачивания', $guid, $st['name'], $g, $st['reason']));
            }
            $missing[] = $st;
        }
        foreach ($missing as $st) {
            $text .= "\n" . sprintf('[вложение не синхронизировано: %s, %s]', $st['name'], $st['reason']);
            if ($this->signal !== null) {
                ($this->signal)(self::SIGNAL_ATTACHMENT_MISSING, sprintf('сообщение %s (задача #%d) опубликовано без вложения «%s»: %s', $guid, $taskId, $st['name'], $st['reason']));
            }
        }
        $this->ensureParticipant($taskId, $authorId);
        $id = $this->chat->add(
            $taskId,
            $authorId,
            $text,
            \is_string($fields['DATE'] ?? null) ? $fields['DATE'] : gmdate('Y-m-d\TH:i:s+00:00'),
            $guid,
            $this->localFiles($fields['FILES'] ?? []),
        );
        $this->owners->set(self::TYPE, $id, $taskId);

        return $id;
    }

    public function apply(?int $localId, array $fields): int
    {
        if ($localId === null || $this->chat->get($localId) === null) {
            throw new \LogicException('новое сообщение создаётся через applyNew');
        }
        if (\is_string($fields['MESSAGE'] ?? null) && $this->chat->get($localId)['MESSAGE'] !== $fields['MESSAGE']) {
            $this->chat->update($localId, $fields['MESSAGE']);
        }

        return $localId;
    }

    public function applyExisting(string $guid, int $localId, array $fields): int
    {
        return $this->apply($localId, $fields);
    }

    public function setFields(): array
    {
        return [];
    }

    public function delete(int $localId): void
    {
        if ($this->chat->get($localId) !== null) {
            $this->chat->delete($localId);
        }
        $this->owners->remove(self::TYPE, $localId);
    }

    public function restore(int $localId): bool
    {
        return false;
    }

    public function dependencies(array $fields): array
    {
        $deps = [];
        foreach (['TASK', 'AUTHOR'] as $f) {
            if (\is_string($fields[$f] ?? null)) {
                $deps[] = $fields[$f];
            }
        }

        return $deps;
    }

    /** ADR-007: писать в чат задачи может только участник — автор сначала становится наблюдателем */
    private function ensureParticipant(int $taskId, int $userId): void
    {
        $task = $this->tasks->get($taskId);
        if ($task === null) {
            throw new OwnerDeletedException('сообщение: задача удалена');
        }
        $members = [self::id($task['CREATED_BY'] ?? 0), self::id($task['RESPONSIBLE_ID'] ?? 0)];
        $auditors = [];
        foreach (['ACCOMPLICES', 'AUDITORS'] as $f) {
            foreach (\is_array($task[$f] ?? null) ? $task[$f] : [] as $id) {
                $members[] = self::id($id);
                if ($f === 'AUDITORS') {
                    $auditors[] = self::id($id);
                }
            }
        }
        if (\in_array($userId, $members, true)) {
            return;
        }
        $auditors[] = $userId;
        $this->tasks->update($taskId, ['AUDITORS' => $auditors]);
        $this->refs->changed(TaskHandler::TYPE, $taskId);
    }

    /**
     * Файлы, уже доехавшие сюда; не доехавший (больше лимита) — сообщение без него (ARCH 3.7)
     *
     * @return list<int>
     */
    private function localFiles(mixed $guids): array
    {
        $ids = [];
        foreach (\is_array($guids) ? $guids : [] as $g) {
            $id = \is_string($g) ? $this->refs->localIdOf($g) : null;
            if ($id !== null) {
                $ids[] = $id;
            }
        }

        return $ids;
    }

    private static function id(mixed $v): int
    {
        return \is_int($v) ? $v : (\is_string($v) && is_numeric($v) ? (int) $v : 0);
    }
}
