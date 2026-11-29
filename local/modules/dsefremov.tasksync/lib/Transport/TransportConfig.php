<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Transport;

/**
 * Настройки пары стендов из .settings_extra.php (ключ `dsefremov.tasksync`) или env. Секреты только там,
 * не в коде и не в git (#16, ARCH.md 3.9). Пример — .settings_extra.php.example в корне репозитория.
 */
final readonly class TransportConfig
{
    /**
     * @param array<string, string> $keys        id ключа → секрет (hex); принимаются все, подписывается signKeyId
     * @param list<string>          $allowedIps  IPv4/IPv6 или CIDR; пусто — запрещено всё
     */
    public function __construct(
        public string $nodeId,
        public string $peerNodeId,
        public string $peerUrl,
        public string $primaryNode,
        public string $signKeyId,
        public array $keys,
        public array $allowedIps,
        public bool $requireHttps = true,
        public bool $verifyPeerTls = true,
        public ?string $peerCaFile = null,
        public int $timeoutSeconds = 20,
    ) {
        foreach ([$nodeId, $peerNodeId, $primaryNode] as $node) {
            if (preg_match('/^[a-z0-9_]{1,32}$/', $node) !== 1) {
                throw new \InvalidArgumentException('Недопустимый идентификатор узла в настройках');
            }
        }
        if (!isset($keys[$signKeyId])) {
            throw new \InvalidArgumentException('sign_key_id не найден среди keys');
        }
        foreach ($keys as $id => $secret) {
            if (preg_match('/^[A-Za-z0-9_.-]{1,32}$/', $id) !== 1 || \strlen($secret) < 32) {
                throw new \InvalidArgumentException('Ключ HMAC: id [A-Za-z0-9_.-] и секрет не короче 32 символов');
            }
        }
    }

    /**
     * @param array<mixed>         $s   значение `dsefremov.tasksync` из .settings_extra.php
     * @param array<string, mixed> $env переопределения из окружения (TASKSYNC_*)
     */
    public static function fromArray(array $s, array $env = []): self
    {
        $str = static function (string $key, string $default = '') use ($s, $env): string {
            $envKey = 'TASKSYNC_' . strtoupper($key);
            $v = $env[$envKey] ?? $s[$key] ?? $default;

            return \is_scalar($v) ? (string) $v : $default;
        };
        $keys = [];
        if (\is_array($s['keys'] ?? null)) {
            foreach ($s['keys'] as $id => $secret) {
                if (\is_string($secret) && $secret !== '') {
                    $keys[(string) $id] = $secret;
                }
            }
        }
        if (\is_string($env['TASKSYNC_KEY_SECRET'] ?? null) && $env['TASKSYNC_KEY_SECRET'] !== '') {
            $keys[$str('sign_key_id', 'k1')] = $env['TASKSYNC_KEY_SECRET'];
        }
        $ips = [];
        foreach (\is_array($s['allowed_ips'] ?? null) ? $s['allowed_ips'] : [] as $ip) {
            if (\is_string($ip) && $ip !== '') {
                $ips[] = $ip;
            }
        }
        $node = $str('node_id');

        return new self(
            $node,
            $str('peer_node_id'),
            rtrim($str('peer_url'), '/'),
            $str('primary_node', $node),
            $str('sign_key_id', 'k1'),
            $keys,
            $ips,
            ($s['require_https'] ?? true) !== false,
            ($s['verify_peer_tls'] ?? true) !== false,
            ($str('peer_ca_file') !== '') ? $str('peer_ca_file') : null,
            max(1, (int) $str('timeout_seconds', '20')),
        );
    }

    public function signSecret(): string
    {
        return $this->keys[$this->signKeyId];
    }
}
