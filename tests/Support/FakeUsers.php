<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Tests\Support;

use Dsefremov\Tasksync\Entity\User\UserGateway;

/** Пользователи портала в памяти; system — боты и прочие несинхронизируемые */
final class FakeUsers implements UserGateway
{
    /** @var array<int, array{LOGIN: string, EMAIL: string, XML_ID: string, NAME: string, LAST_NAME: string, ACTIVE: bool, system?: bool, created?: bool}> */
    public array $rows = [];
    private int $nextId = 1;

    public function add(string $login, string $email = '', string $xmlId = '', bool $active = true, bool $system = false): int
    {
        $id = $this->nextId++;
        $this->rows[$id] = ['LOGIN' => $login, 'EMAIL' => $email, 'XML_ID' => $xmlId, 'NAME' => ucfirst($login), 'LAST_NAME' => '', 'ACTIVE' => $active, 'system' => $system];

        return $id;
    }

    public function get(int $id): ?array
    {
        $u = $this->rows[$id] ?? null;
        if ($u === null || ($u['system'] ?? false)) {
            return null;
        }

        return ['LOGIN' => $u['LOGIN'], 'EMAIL' => $u['EMAIL'], 'XML_ID' => $u['XML_ID'], 'NAME' => $u['NAME'], 'LAST_NAME' => $u['LAST_NAME'], 'ACTIVE' => $u['ACTIVE']];
    }

    public function findByXmlId(string $xmlId): array
    {
        return $this->find('XML_ID', $xmlId);
    }

    public function findByEmail(string $email): array
    {
        return $this->find('EMAIL', $email);
    }

    public function findByLogin(string $login): array
    {
        return $this->find('LOGIN', $login);
    }

    public function create(array $user): int
    {
        $id = $this->nextId++;
        $this->rows[$id] = $user + ['created' => true];

        return $id;
    }

    /**
     * @param 'XML_ID'|'EMAIL'|'LOGIN' $field
     *
     * @return list<int>
     */
    private function find(string $field, string $value): array
    {
        $ids = [];
        foreach ($this->rows as $id => $u) {
            if ($value !== '' && strcasecmp($u[$field], $value) === 0) {
                $ids[] = $id;
            }
        }

        return $ids;
    }
}
