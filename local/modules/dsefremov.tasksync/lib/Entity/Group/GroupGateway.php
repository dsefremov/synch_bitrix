<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Entity\Group;

/**
 * Слой адаптера к рабочим группам (socialnetwork). OWNER_ID — локальный ID пользователя-владельца.
 * Участники (ADR-033): MODERATORS — роль «модератор» (E), MEMBERS — «участник» (K); владелец (A) — отдельно,
 * запросы и приглашения (Z) — не участники.
 */
interface GroupGateway
{
    /** @return array{NAME: string, DESCRIPTION: string, OWNER_ID: int, VISIBLE: bool, OPENED: bool}|null */
    public function get(int $id): ?array;

    /** @return list<int> все кандидаты */
    public function findByName(string $name): array;

    /** @param array{NAME: string, DESCRIPTION: string, OWNER_ID: int, VISIBLE: bool, OPENED: bool} $group */
    public function create(array $group): int;

    /** @param array{NAME?: string, DESCRIPTION?: string, OWNER_ID?: int, VISIBLE?: bool, OPENED?: bool} $fields */
    public function update(int $id, array $fields): void;

    /** @return array{MODERATORS: list<int>, MEMBERS: list<int>} */
    public function members(int $id): array;

    /**
     * Привести участников к спискам: недостающие добавить, лишних убрать, роль поменять. Владелец не трогается.
     *
     * @param list<int> $moderators
     * @param list<int> $members
     */
    public function setMembers(int $id, array $moderators, array $members): void;
}
