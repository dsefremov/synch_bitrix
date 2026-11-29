<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Entity\Group;

/** Слой адаптера к рабочим группам (socialnetwork). OWNER_ID — локальный ID пользователя-владельца. */
interface GroupGateway
{
    /** @return array{NAME: string, DESCRIPTION: string, OWNER_ID: int, VISIBLE: bool, OPENED: bool}|null */
    public function get(int $id): ?array;

    /** @return list<int> все кандидаты */
    public function findByName(string $name): array;

    /** @param array{NAME: string, DESCRIPTION: string, OWNER_ID: int, VISIBLE: bool, OPENED: bool} $group */
    public function create(array $group): int;
}
