<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Entity\Group;

use Dsefremov\Tasksync\Entity\PreservedOnMatch;
use Dsefremov\Tasksync\Entity\RefResolver;
use Dsefremov\Tasksync\Entity\User\UserHandler;

/**
 * Рабочие группы (#20, ADR-033): уходят как зависимости задач; на получателе — сопоставление по названию,
 * иначе автосоздание с тем же GUID (владелец — по GUID пользователя). Найденная группа при первой встрече не
 * меняется. Дальше синхронизируются название, описание, владелец, VISIBLE/OPENED (LWW по полю) и участники —
 * два множества GUID пользователей MODERATORS и MEMBERS (слияние по элементам, ADR-015); смена роли — «убрать»
 * из одного и «добавить» в другое. Пользователь в обоих после слияния — модератор; владелец в списках не участвует.
 */
final class GroupHandler implements PreservedOnMatch
{
    public const TYPE = 'group';
    private const SETS = ['MODERATORS', 'MEMBERS'];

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
        return 2;
    }

    public function supportedSchemaVersions(): array
    {
        return [1, 2];
    }

    public function snapshot(int $localId): ?array
    {
        $g = $this->groups->get($localId);
        if ($g === null) {
            return null;
        }
        $m = $this->groups->members($localId);

        return [
            'NAME' => $g['NAME'],
            'DESCRIPTION' => $g['DESCRIPTION'],
            'OWNER' => $this->refs->guidOf(UserHandler::TYPE, $g['OWNER_ID']),
            'VISIBLE' => $g['VISIBLE'],
            'OPENED' => $g['OPENED'],
            'MODERATORS' => $this->guids(array_diff($m['MODERATORS'], [$g['OWNER_ID']])),
            'MEMBERS' => $this->guids(array_diff($m['MEMBERS'], $m['MODERATORS'], [$g['OWNER_ID']])),
        ];
    }

    /** схема 1 (до ADR-033) участников не несла: их поля просто отсутствуют — участники не трогаются */
    public function upgrade(int $fromVersion, array $fields): array
    {
        return $fields;
    }

    public function match(array $fields): array
    {
        $name = \is_string($fields['NAME'] ?? null) ? trim($fields['NAME']) : '';

        return $name === '' ? [] : $this->groups->findByName($name);
    }

    public function apply(?int $localId, array $fields): int
    {
        $current = $localId !== null ? $this->groups->get($localId) : null;
        if ($localId !== null && $current !== null) {
            $update = [];
            if (\is_string($fields['NAME'] ?? null) && trim($fields['NAME']) !== '') {
                $update['NAME'] = trim($fields['NAME']);
            }
            if (\is_string($fields['DESCRIPTION'] ?? null)) {
                $update['DESCRIPTION'] = $fields['DESCRIPTION'];
            }
            foreach (['VISIBLE', 'OPENED'] as $k) {
                if (\is_bool($fields[$k] ?? null)) {
                    $update[$k] = $fields[$k];
                }
            }
            if (\is_string($fields['OWNER'] ?? null) && ($owner = $this->refs->localIdOf($fields['OWNER'])) !== null) {
                $update['OWNER_ID'] = $owner;
            }
            $changed = array_filter($update, static fn(mixed $v, string $k): bool => $v !== $current[$k], ARRAY_FILTER_USE_BOTH);
            if ($changed !== []) {
                $this->groups->update($localId, $changed);
            }
            $this->applyMembers($localId, $fields);

            return $localId;
        }
        $name = \is_string($fields['NAME'] ?? null) ? trim($fields['NAME']) : '';
        if ($name === '') {
            throw new \InvalidArgumentException('группа без названия');
        }
        $owner = \is_string($fields['OWNER'] ?? null) ? $this->refs->localIdOf($fields['OWNER']) : null;
        $id = $this->groups->create([
            'NAME' => $name,
            'DESCRIPTION' => \is_string($fields['DESCRIPTION'] ?? null) ? $fields['DESCRIPTION'] : '',
            'OWNER_ID' => $owner ?? 0,
            'VISIBLE' => ($fields['VISIBLE'] ?? false) === true,
            'OPENED' => ($fields['OPENED'] ?? false) === true,
        ]);
        $this->applyMembers($id, $fields);

        return $id;
    }

    public function setFields(): array
    {
        return self::SETS;
    }

    public function delete(int $localId): void {}

    public function restore(int $localId): bool
    {
        return true;
    }

    public function dependencies(array $fields): array
    {
        $deps = \is_string($fields['OWNER'] ?? null) ? [$fields['OWNER']] : [];
        foreach (self::SETS as $f) {
            foreach (\is_array($fields[$f] ?? null) ? $fields[$f] : [] as $guid) {
                if (\is_string($guid)) {
                    $deps[] = $guid;
                }
            }
        }

        return array_values(array_unique($deps));
    }

    /** @param array<string, mixed> $fields */
    private function applyMembers(int $id, array $fields): void
    {
        if (!\array_key_exists('MODERATORS', $fields) && !\array_key_exists('MEMBERS', $fields)) {
            return; // схема 1 или поля не менялись
        }
        $current = $this->groups->members($id);
        $owner = $this->groups->get($id)['OWNER_ID'] ?? 0;
        $moderators = \array_key_exists('MODERATORS', $fields) ? $this->localIds($fields['MODERATORS']) : $current['MODERATORS'];
        $members = \array_key_exists('MEMBERS', $fields) ? $this->localIds($fields['MEMBERS']) : array_values(array_diff($current['MEMBERS'], $current['MODERATORS']));
        $moderators = array_values(array_diff(array_unique($moderators), [$owner]));
        $members = array_values(array_diff(array_unique($members), $moderators, [$owner])); // в обоих — модератор
        sort($moderators);
        sort($members);
        $this->groups->setMembers($id, $moderators, $members);
    }

    /** @return list<int> */
    private function localIds(mixed $guids): array
    {
        $ids = [];
        foreach (\is_array($guids) ? $guids : [] as $guid) {
            if (\is_string($guid) && ($id = $this->refs->localIdOf($guid)) !== null) {
                $ids[] = $id;
            }
        }

        return $ids;
    }

    /**
     * @param array<int, int> $ids
     *
     * @return list<string>
     */
    private function guids(array $ids): array
    {
        $out = [];
        foreach ($ids as $id) {
            if (($g = $this->refs->guidOf(UserHandler::TYPE, (int) $id)) !== null) {
                $out[] = $g;
            }
        }
        sort($out);

        return $out;
    }
}
