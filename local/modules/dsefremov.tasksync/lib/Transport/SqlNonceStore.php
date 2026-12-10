<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Transport;

use Dsefremov\Tasksync\Db\Db;

final class SqlNonceStore implements NonceStore
{
    public function __construct(private readonly Db $db) {}

    public function remember(string $keyId, string $nonce, int $now): bool
    {
        try {
            $this->db->execute('INSERT INTO b_tasksync_nonce (KEY_ID, NONCE, SEEN_AT) VALUES (?, ?, ?)', [$keyId, $nonce, $now]);

            return true;
        } catch (\Throwable $e) {
            if ($this->db->isDuplicateKey($e)) {
                return false;
            }
            throw $e;
        }
    }

    public function purge(int $olderThan): int
    {
        return $this->db->execute('DELETE FROM b_tasksync_nonce WHERE SEEN_AT < ?', [$olderThan]);
    }
}
