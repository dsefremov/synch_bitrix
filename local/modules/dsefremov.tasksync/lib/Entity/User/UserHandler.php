<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Entity\User;

use Dsefremov\Tasksync\Entity\AutocreateLimit;
use Dsefremov\Tasksync\Entity\MatchingHandler;

/**
 * Пользователи (#20, ARCH 3.12.5–3.12.7): уходят только как зависимости задач. На получателе —
 * сопоставление XML_ID → email → логин, иначе автосоздание (та же активность, без письма, случайный
 * пароль, защитный лимит). Последующие деактивация, смена ФИО и email в v1 не синхронизируются.
 */
final class UserHandler implements MatchingHandler
{
    public const TYPE = 'user';

    public function __construct(
        private readonly UserGateway $users,
        private readonly AutocreateLimit $limit,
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
        return $this->users->get($localId);
    }

    public function upgrade(int $fromVersion, array $fields): array
    {
        return $fields;
    }

    public function match(array $fields): array
    {
        $user = self::normalize($fields);
        // XML_ID → email → логин
        if ($user['XML_ID'] !== '' && ($ids = $this->users->findByXmlId($user['XML_ID'])) !== []) {
            return $ids;
        }
        if ($user['EMAIL'] !== '' && ($ids = $this->users->findByEmail($user['EMAIL'])) !== []) {
            return $ids;
        }
        if ($user['LOGIN'] !== '') {
            return $this->users->findByLogin($user['LOGIN']);
        }

        return [];
    }

    public function apply(?int $localId, array $fields): int
    {
        if ($localId !== null && $this->users->get($localId) !== null) {
            return $localId; // v1: найденный или созданный пользователь дальше не меняется
        }
        $user = self::normalize($fields);
        if ($user['LOGIN'] === '') {
            throw new \InvalidArgumentException('пользователь без логина');
        }
        $this->limit->consume(sprintf('%s <%s>', $user['LOGIN'], $user['EMAIL']));

        return $this->users->create($user);
    }

    public function setFields(): array
    {
        return [];
    }

    public function delete(int $localId): void
    {
        // пользователей не удаляем: в v1 не синхронизируется даже деактивация
    }

    public function restore(int $localId): bool
    {
        return true;
    }

    public function dependencies(array $fields): array
    {
        return [];
    }

    /**
     * @param array<string, mixed> $f
     *
     * @return array{LOGIN: string, EMAIL: string, XML_ID: string, NAME: string, LAST_NAME: string, ACTIVE: bool}
     */
    private static function normalize(array $f): array
    {
        $s = static fn(string $k): string => \is_scalar($f[$k] ?? null) ? trim((string) $f[$k]) : '';

        return [
            'LOGIN' => $s('LOGIN'),
            'EMAIL' => $s('EMAIL'),
            'XML_ID' => $s('XML_ID'),
            'NAME' => $s('NAME'),
            'LAST_NAME' => $s('LAST_NAME'),
            'ACTIVE' => ($f['ACTIVE'] ?? true) === true,
        ];
    }
}
