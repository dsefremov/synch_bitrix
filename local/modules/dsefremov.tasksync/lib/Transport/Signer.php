<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Transport;

/**
 * Подпись запроса (ARCH.md 3.9): HMAC-SHA256 от `METHOD\npath\ntimestamp\nnonce\nsha256(body)`.
 * path — путь с query-строкой, как в REQUEST_URI.
 */
final class Signer
{
    public const H_KEY_ID = 'X-Sync-Key-Id';
    public const H_TIMESTAMP = 'X-Sync-Timestamp';
    public const H_NONCE = 'X-Sync-Nonce';
    public const H_SIGNATURE = 'X-Sync-Signature';

    public static function canonical(string $method, string $path, int $timestamp, string $nonce, string $body): string
    {
        return strtoupper($method) . "\n" . $path . "\n" . $timestamp . "\n" . $nonce . "\n" . hash('sha256', $body);
    }

    public static function signature(string $secret, string $canonical): string
    {
        return hash_hmac('sha256', $canonical, $secret);
    }

    /** @return array<string, string> заголовки запроса */
    public static function headers(string $keyId, string $secret, string $method, string $path, string $body, int $timestamp, ?string $nonce = null): array
    {
        $nonce ??= bin2hex(random_bytes(16));

        return [
            self::H_KEY_ID => $keyId,
            self::H_TIMESTAMP => (string) $timestamp,
            self::H_NONCE => $nonce,
            self::H_SIGNATURE => self::signature($secret, self::canonical($method, $path, $timestamp, $nonce, $body)),
        ];
    }
}
