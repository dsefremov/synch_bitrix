<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Tests\Support;

use Dsefremov\Tasksync\Entity\Group\GroupGateway;

final class FakeGroups implements GroupGateway
{
    /** @var array<int, array{NAME: string, DESCRIPTION: string, OWNER_ID: int, VISIBLE: bool, OPENED: bool}> */
    public array $rows = [];
    /** @var array<int, array<int, string>> группа → пользователь → роль (E — модератор, K — участник) */
    public array $roles = [];
    private int $nextId = 1;
    /** @var (\Closure(int): void)|null как socialnetwork OnSocNetGroupUpdate / OnSocNetUserToGroup* */
    private ?\Closure $listener = null;

    public function listen(\Closure $listener): void
    {
        $this->listener = $listener;
    }

    public function get(int $id): ?array
    {
        return $this->rows[$id] ?? null;
    }

    public function findByName(string $name): array
    {
        $ids = [];
        foreach ($this->rows as $id => $g) {
            if ($g['NAME'] === $name) {
                $ids[] = $id;
            }
        }

        return $ids;
    }

    public function create(array $group): int
    {
        $id = $this->nextId++;
        $this->rows[$id] = $group;
        $this->roles[$id] = [];

        return $id;
    }

    public function update(int $id, array $fields): void
    {
        $this->rows[$id] = array_replace($this->rows[$id], $fields);
        $this->fire($id);
    }

    public function members(int $id): array
    {
        $out = ['MODERATORS' => [], 'MEMBERS' => []];
        foreach ($this->roles[$id] ?? [] as $user => $role) {
            $out[$role === 'E' ? 'MODERATORS' : 'MEMBERS'][] = $user;
        }
        sort($out['MODERATORS']);
        sort($out['MEMBERS']);

        return $out;
    }

    public function setMembers(int $id, array $moderators, array $members): void
    {
        $want = array_replace(array_fill_keys($members, 'K'), array_fill_keys($moderators, 'E'));
        ksort($want);
        $now = $this->roles[$id] ?? [];
        ksort($now);
        if ($want !== $now) {
            $this->roles[$id] = $want;
            $this->fire($id);
        }
    }

    /** правка «пользователем» на стенде (как интерфейс группы) */
    public function setRole(int $id, int $user, ?string $role): void
    {
        if ($role === null) {
            unset($this->roles[$id][$user]);
        } else {
            $this->roles[$id][$user] = $role;
        }
        $this->fire($id);
    }

    private function fire(int $id): void
    {
        if ($this->listener !== null) {
            ($this->listener)($id);
        }
    }
}
