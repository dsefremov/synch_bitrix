<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Transport;

/**
 * Проверка входящего запроса (#16, ARCH.md 3.9): HTTPS, IP из списка, ключ из набора (ротация — два ключа),
 * окно ±300 с, одноразовый nonce (хранится 10 мин), подпись через hash_equals.
 * Порядок: 403 за транспорт/IP до разбора подписи; всё про подпись — 401 с общим текстом.
 */
final class RequestVerifier
{
    public const WINDOW_SECONDS = 300;
    public const NONCE_TTL_SECONDS = 600;

    public function __construct(
        private readonly TransportConfig $config,
        private readonly NonceStore $nonces,
    ) {}

    /**
     * @param array<string, string> $headers имена в любом регистре
     *
     * @return string id принятого ключа
     *
     * @throws AuthException
     */
    public function verify(string $method, string $path, array $headers, string $body, string $remoteIp, bool $https, int $now): string
    {
        if ($this->config->requireHttps && !$https) {
            throw new AuthException(403, 'not https');
        }
        if (!(new IpAllowList($this->config->allowedIps))->allows($remoteIp)) {
            throw new AuthException(403, 'ip not allowed: ' . $remoteIp);
        }
        $h = array_change_key_case($headers, CASE_LOWER);
        $keyId = $h[strtolower(Signer::H_KEY_ID)] ?? '';
        $ts = $h[strtolower(Signer::H_TIMESTAMP)] ?? '';
        $nonce = $h[strtolower(Signer::H_NONCE)] ?? '';
        $sig = $h[strtolower(Signer::H_SIGNATURE)] ?? '';
        if ($keyId === '' || $ts === '' || $nonce === '' || $sig === '') {
            throw new AuthException(401, 'missing headers');
        }
        if (preg_match('/^\d{1,12}$/', $ts) !== 1 || abs($now - (int) $ts) > self::WINDOW_SECONDS) {
            throw new AuthException(401, 'timestamp outside window');
        }
        if (preg_match('/^[A-Za-z0-9_-]{16,64}$/', $nonce) !== 1) {
            throw new AuthException(401, 'bad nonce');
        }
        $secret = $this->config->keys[$keyId] ?? null;
        if ($secret === null) {
            throw new AuthException(401, 'unknown key id');
        }
        $expected = Signer::signature($secret, Signer::canonical($method, $path, (int) $ts, $nonce, $body));
        if (!hash_equals($expected, strtolower($sig))) {
            throw new AuthException(401, 'bad signature');
        }
        if (!$this->nonces->remember($keyId, $nonce, $now)) {
            throw new AuthException(401, 'nonce replay');
        }

        return $keyId;
    }
}
