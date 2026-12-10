<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\State;

use Dsefremov\Tasksync\Clock\Hlc;
use Dsefremov\Tasksync\Conflict\FieldVersion;
use Dsefremov\Tasksync\Db\Db;
use Dsefremov\Tasksync\Registry\SqlGuidRegistry;

/** SYNC_STATE и FIELD_STATE (#13, #17, #18) */
final class SqlStateStore
{
    public function __construct(private readonly Db $db) {}

    public function get(string $guid): SyncState
    {
        $row = $this->db->fetchOne(
            'SELECT LOCAL_VERSION, PEER_VERSION_SEEN, LAST_SYNCED_HASH FROM b_tasksync_state WHERE GUID = UNHEX(?)',
            [SqlGuidRegistry::hex($guid)],
        );
        if ($row === null) {
            return new SyncState(0, 0, null);
        }

        return new SyncState(
            (int) $row['LOCAL_VERSION'],
            (int) $row['PEER_VERSION_SEEN'],
            $row['LAST_SYNCED_HASH'] === null ? null : (string) $row['LAST_SYNCED_HASH'],
        );
    }

    public function save(string $guid, SyncState $state): void
    {
        $hex = SqlGuidRegistry::hex($guid);
        $this->db->transaction(function () use ($hex, $state): void {
            $n = $this->db->execute(
                'UPDATE b_tasksync_state SET LOCAL_VERSION = ?, PEER_VERSION_SEEN = ?, LAST_SYNCED_HASH = ?, UPDATED_AT = ? WHERE GUID = UNHEX(?)',
                [$state->localVersion, $state->peerVersionSeen, $state->lastSyncedHash, time(), $hex],
            );
            if ($n === 0 && $this->db->fetchOne('SELECT 1 AS X FROM b_tasksync_state WHERE GUID = UNHEX(?)', [$hex]) === null) {
                $this->db->execute(
                    'INSERT INTO b_tasksync_state (GUID, LOCAL_VERSION, PEER_VERSION_SEEN, LAST_SYNCED_HASH, UPDATED_AT) VALUES (UNHEX(?), ?, ?, ?, ?)',
                    [$hex, $state->localVersion, $state->peerVersionSeen, $state->lastSyncedHash, time()],
                );
            }
        });
    }

    /** @return array<string, FieldVersion> */
    public function fields(string $guid): array
    {
        $out = [];
        foreach ($this->db->fetchAll(
            'SELECT FIELD, VALUE_HASH, HLC, BASE_HLC FROM b_tasksync_field_state WHERE GUID = UNHEX(?)',
            [SqlGuidRegistry::hex($guid)],
        ) as $row) {
            $base = $row['BASE_HLC'] === null || $row['BASE_HLC'] === '' ? null : Hlc::parse((string) $row['BASE_HLC']);
            $out[(string) $row['FIELD']] = new FieldVersion((string) $row['VALUE_HASH'], Hlc::parse((string) $row['HLC']), $base);
        }

        return $out;
    }

    public function saveField(string $guid, string $field, FieldVersion $version): void
    {
        $hex = SqlGuidRegistry::hex($guid);
        $params = [$version->valueHash, (string) $version->hlc, $version->hlc->node, $version->base === null ? null : (string) $version->base, $hex, $field];
        $this->db->transaction(function () use ($hex, $field, $params): void {
            $exists = $this->db->fetchOne('SELECT 1 AS X FROM b_tasksync_field_state WHERE GUID = UNHEX(?) AND FIELD = ?', [$hex, $field]);
            $this->db->execute(
                $exists !== null
                    ? 'UPDATE b_tasksync_field_state SET VALUE_HASH = ?, HLC = ?, NODE = ?, BASE_HLC = ? WHERE GUID = UNHEX(?) AND FIELD = ?'
                    : 'INSERT INTO b_tasksync_field_state (VALUE_HASH, HLC, NODE, BASE_HLC, GUID, FIELD) VALUES (?, ?, ?, ?, UNHEX(?), ?)',
                $params,
            );
        });
    }
}
