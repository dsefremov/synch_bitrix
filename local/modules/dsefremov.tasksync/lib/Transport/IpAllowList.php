<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Transport;

final class IpAllowList
{
    /** @param list<string> $entries адреса или CIDR (IPv4/IPv6) */
    public function __construct(private readonly array $entries) {}

    public function allows(string $ip): bool
    {
        $addr = @inet_pton($ip);
        if ($addr === false) {
            return false;
        }
        foreach ($this->entries as $entry) {
            $parts = explode('/', $entry, 2);
            $net = $parts[0];
            $bits = $parts[1] ?? null;
            $netAddr = @inet_pton($net);
            if ($netAddr === false || \strlen($netAddr) !== \strlen($addr)) {
                continue;
            }
            $maxBits = \strlen($addr) * 8;
            $prefix = $bits === null ? $maxBits : (int) $bits;
            if ($prefix < 0 || $prefix > $maxBits) {
                continue;
            }
            $bytes = intdiv($prefix, 8);
            $rest = $prefix % 8;
            if (strncmp($addr, $netAddr, $bytes) !== 0) {
                continue;
            }
            if ($rest === 0) {
                return true;
            }
            $mask = (0xFF << (8 - $rest)) & 0xFF;
            if ((\ord($addr[$bytes]) & $mask) === (\ord($netAddr[$bytes]) & $mask)) {
                return true;
            }
        }

        return false;
    }
}
