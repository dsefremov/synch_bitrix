<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Tests\Support;

use Dsefremov\Tasksync\Entity\Chat\ChatGateway;

/**
 * Чат задачи как на портале (prototypes/README #5, #9): события add/update/delete; системные сообщения
 * (AUTHOR_ID=0, SYSTEM) — тоже событием; не участник задачи писать не может (без SKIP_USER_CHECK).
 */
final class FakeChat implements ChatGateway
{
    /** @var array<int, array{TASK_ID: int, AUTHOR_ID: int, MESSAGE: string, DATE: string, SYSTEM: bool, DELETED: bool, MARKER: string|null, FILE_IDS: list<int>}> */
    public array $rows = [];
    private int $nextId = 900;
    /** @var list<callable(string, int, array{AUTHOR_ID: int, SYSTEM: bool}): void> */
    private array $listeners = [];

    public function __construct(private readonly FakeTasks $tasks, private readonly ?FakeFiles $files = null) {}

    public function listen(callable $listener): void
    {
        $this->listeners[] = $listener;
    }

    /**
     * Сообщение пользователя из интерфейса
     *
     * @param list<int> $fileIds
     */
    public function post(int $taskId, int $authorId, string $message, string $dateIso = '2026-11-29T10:15:00+00:00', array $fileIds = []): int
    {
        return $this->insert($taskId, $authorId, $message, $dateIso, null, false, $fileIds);
    }

    /** Системное сообщение задачи («изменил крайний срок») */
    public function system(int $taskId, string $message): int
    {
        return $this->insert($taskId, 0, $message, '2026-11-29T10:00:00+00:00', null, true);
    }

    public function get(int $messageId): ?array
    {
        $m = $this->rows[$messageId] ?? null;

        return $m === null ? null : ['TASK_ID' => $m['TASK_ID'], 'AUTHOR_ID' => $m['AUTHOR_ID'], 'MESSAGE' => $m['MESSAGE'], 'DATE' => $m['DATE'], 'SYSTEM' => $m['SYSTEM'], 'DELETED' => $m['DELETED'], 'FILE_IDS' => $m['FILE_IDS']];
    }

    public function findByMarker(int $taskId, string $guid): ?int
    {
        foreach ($this->rows as $id => $m) {
            if ($m['TASK_ID'] === $taskId && $m['MARKER'] === $guid) {
                return $id;
            }
        }

        return null;
    }

    public function add(int $taskId, int $authorId, string $message, string $dateIso, string $guid, array $fileIds = []): int
    {
        // как «прикрепить с Диска»: в чат уходит копия файла (своя папка чата)
        $copies = [];
        foreach ($fileIds as $id) {
            $copies[] = $this->files?->copy($id) ?? $id;
        }

        return $this->insert($taskId, $authorId, $message, $dateIso, $guid, false, $copies);
    }

    public function update(int $messageId, string $message): void
    {
        $row = $this->rows[$messageId];
        $row['MESSAGE'] = $message;
        $this->rows[$messageId] = $row;
        $this->fire('update', $messageId);
    }

    public function delete(int $messageId): void
    {
        $row = $this->rows[$messageId];
        $row['DELETED'] = true; // мягкое удаление: строка остаётся
        $row['MESSAGE'] = 'Это сообщение было удалено';
        $this->rows[$messageId] = $row;
        $this->fire('delete', $messageId);
    }

    /** @return list<array{0: int, 1: string, 2: string}> автор, текст, дата видимых сообщений задачи */
    public function visible(int $taskId): array
    {
        $out = [];
        foreach ($this->rows as $m) {
            if ($m['TASK_ID'] === $taskId && !$m['DELETED'] && !$m['SYSTEM']) {
                $out[] = [$m['AUTHOR_ID'], $m['MESSAGE'], $m['DATE']];
            }
        }

        return $out;
    }

    /** @param list<int> $fileIds */
    private function insert(int $taskId, int $authorId, string $message, string $date, ?string $marker, bool $system, array $fileIds = []): int
    {
        if (!$system && !$this->isParticipant($taskId, $authorId)) {
            throw new \RuntimeException('Вы не можете отправлять сообщения в указанный чат');
        }
        $id = $this->nextId++;
        $this->rows[$id] = ['TASK_ID' => $taskId, 'AUTHOR_ID' => $authorId, 'MESSAGE' => $message, 'DATE' => $date, 'SYSTEM' => $system, 'DELETED' => false, 'MARKER' => $marker, 'FILE_IDS' => $fileIds];
        $this->fire('add', $id);

        return $id;
    }

    private function isParticipant(int $taskId, int $userId): bool
    {
        $t = $this->tasks->get($taskId);
        if ($t === null) {
            return false;
        }
        $members = [$t['CREATED_BY'], $t['RESPONSIBLE_ID']];
        foreach (['ACCOMPLICES', 'AUDITORS'] as $f) {
            foreach (\is_array($t[$f]) ? $t[$f] : [] as $id) {
                $members[] = $id;
            }
        }

        return \in_array($userId, $members, true);
    }

    private function fire(string $op, int $id): void
    {
        $m = $this->rows[$id];
        foreach ($this->listeners as $l) {
            $l($op, $id, ['AUTHOR_ID' => $m['AUTHOR_ID'], 'SYSTEM' => $m['SYSTEM']]);
        }
    }
}
