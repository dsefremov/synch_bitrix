<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Tests\Support;

use Dsefremov\Tasksync\Entity\Chat\ChatMessageHandler;
use Dsefremov\Tasksync\Entity\Checklist\ChecklistHandler;
use Dsefremov\Tasksync\Entity\File\FileHandler;
use Dsefremov\Tasksync\Entity\Group\GroupHandler;
use Dsefremov\Tasksync\Entity\Task\TaskHandler;
use Dsefremov\Tasksync\Entity\User\UserHandler;
use Dsefremov\Tasksync\Initial\LocalInventory;

/** Существующие сущности стенда в памяти — как SQL-перечень на портале (BitrixLocalInventory) */
final class FakeInventory implements LocalInventory
{
    public function __construct(private readonly TestNode $n) {}

    public function ids(string $entityType, int $afterId, int $limit): array
    {
        $all = match ($entityType) {
            UserHandler::TYPE => array_keys($this->n->users->rows), // как b_user: боты тоже, снимок их отсеет
            GroupHandler::TYPE => array_keys($this->n->groups->rows),
            TaskHandler::TYPE => array_keys($this->n->tasks->rows),
            ChecklistHandler::TYPE => array_keys($this->n->checklists->rows),
            ChatMessageHandler::TYPE => array_keys(array_filter($this->n->chat->rows, static fn(array $m): bool => !$m['SYSTEM'] && !$m['DELETED'])),
            FileHandler::TYPE => $this->files(),
            default => [],
        };
        $ids = array_values(array_filter(array_map(intval(...), $all), static fn(int $id): bool => $id > $afterId));
        sort($ids);

        return \array_slice($ids, 0, $limit);
    }

    /** @return list<int> вложения задач и сообщений чата задач */
    private function files(): array
    {
        $ids = [];
        foreach ($this->n->tasks->rows as $t) {
            foreach (\is_array($t['FILES'] ?? null) ? $t['FILES'] : [] as $id) {
                $ids[] = \is_numeric($id) ? (int) $id : 0;
            }
        }
        foreach ($this->n->chat->rows as $m) {
            foreach ($m['FILE_IDS'] as $id) {
                $ids[] = $id;
            }
        }

        return array_values(array_unique($ids));
    }
}
