<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Guid;

/**
 * UUID v4 (RFC 9562) для GUID синхронизируемых элементов (ARCH.md 3.12.3).
 * В реестре (b_tasksync_guid) хранится как BINARY(16), в конверте — строкой в нижнем регистре (docs/decisions.md, ADR-004).
 */
final class Uuid
{
    private const PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/';

    public static function v4(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0F) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3F) | 0x80);

        return self::fromBinary($bytes);
    }

    public static function isValid(string $uuid): bool
    {
        return preg_match(self::PATTERN, $uuid) === 1;
    }

    public static function toBinary(string $uuid): string
    {
        if (!self::isValid($uuid)) {
            throw new \InvalidArgumentException('Not a lowercase UUID v4: ' . $uuid);
        }
        $binary = hex2bin(str_replace('-', '', $uuid));
        \assert(\is_string($binary));

        return $binary;
    }

    public static function fromBinary(string $binary): string
    {
        if (\strlen($binary) !== 16) {
            throw new \InvalidArgumentException('UUID binary must be 16 bytes');
        }
        $hex = bin2hex($binary);

        return \sprintf(
            '%s-%s-%s-%s-%s',
            substr($hex, 0, 8),
            substr($hex, 8, 4),
            substr($hex, 12, 4),
            substr($hex, 16, 4),
            substr($hex, 20, 12),
        );
    }
}
