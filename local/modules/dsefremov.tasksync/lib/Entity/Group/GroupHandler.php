<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Entity\Group;

use Dsefremov\Tasksync\Entity\MatchingHandler;
use Dsefremov\Tasksync\Entity\RefResolver;
use Dsefremov\Tasksync\Entity\User\UserHandler;

/**
 * Рабочие группы (#20): уходят как зависимости задач; на получателе — сопоставление по названию,
 * иначе автосоздание с тем же GUID (владелец — по GUID пользователя). Дальнейшие правки группы в v1
 * не синхронизируются.
 */
final class GroupHandler implements MatchingHandler
{
    public const TYPE = 'group';

    public function __construct(
        private readonly GroupGateway $groups,
        private readonly RefResolver $refs,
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
        $g = $this->groups->get($localId);
        if ($g === null) {
            return null;
        }

        return [
            'NAME' => $g['NAME'],
            'DESCRIPTION' => $g['DESCRIPTION'],
            'OWNER' => $this->refs->guidOf(UserHandler::TYPE, $g['OWNER_ID']),
            'VISIBLE' => $g['VISIBLE'],
            'OPENED' => $g['OPENED'],
        ];
    }

    public function upgrade(int $fromVersion, array $fields): array
    {
        return $fields;
    }

    public function match(array $fields): ?int
    {
        $name = \is_string($fields['NAME'] ?? null) ? trim($fields['NAME']) : '';

        return $name === '' ? null : $this->groups->findByName($name);
    }

    public function apply(?int $localId, array $fields): int
    {
        if ($localId !== null && $this->groups->get($localId) !== null) {
            return $localId;
        }
        $name = \is_string($fields['NAME'] ?? null) ? trim($fields['NAME']) : '';
        if ($name === '') {
            throw new \InvalidArgumentException('группа без названия');
        }
        $owner = \is_string($fields['OWNER'] ?? null) ? $this->refs->localIdOf($fields['OWNER']) : null;

        return $this->groups->create([
            'NAME' => $name,
            'DESCRIPTION' => \is_string($fields['DESCRIPTION'] ?? null) ? $fields['DESCRIPTION'] : '',
            'OWNER_ID' => $owner ?? 0,
            'VISIBLE' => ($fields['VISIBLE'] ?? false) === true,
            'OPENED' => ($fields['OPENED'] ?? false) === true,
        ]);
    }

    public function setFields(): array
    {
        return [];
    }

    public function delete(int $localId): void {}

    public function restore(int $localId): bool
    {
        return true;
    }

    public function dependencies(array $fields): array
    {
        return \is_string($fields['OWNER'] ?? null) ? [$fields['OWNER']] : [];
    }
}
