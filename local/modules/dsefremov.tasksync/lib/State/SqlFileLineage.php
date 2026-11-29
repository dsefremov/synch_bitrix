<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\State;

use Dsefremov\Tasksync\Db\Db;
use Dsefremov\Tasksync\Guid\Uuid;
use Dsefremov\Tasksync\Registry\SqlGuidRegistry;

/**
 * Происхождение файлов (ADR-032): ключи линии (корневые b_file версий файла Диска) → GUID файла модуля.
 * Нужна, чтобы копия, которую Диск делает при прикреплении, нашла GUID исходника, даже когда исходник уже
 * удалён физически (его строки в b_disk_object нет, ключ остаётся здесь).
 */
final class SqlFileLineage
{
    public function __construct(private readonly Db $db) {}

    /** @param list<int> $keys */
    public function remember(string $guid, array $keys): void
    {
        if ($keys === []) {
            return;
        }
        $hex = SqlGuidRegistry::hex($guid);
        $known = array_flip($this->keys($guid));
        foreach (array_unique($keys) as $key) {
            if ($key <= 0 || isset($known[$key])) {
                continue;
            }
            try {
                $this->db->execute('INSERT INTO b_tasksync_file_lineage (LINEAGE_KEY, GUID, CREATED_AT) VALUES (?, UNHEX(?), ?)', [$key, $hex, time()]);
            } catch (\Throwable $e) {
                if (!$this->db->isDuplicateKey($e)) {
                    throw $e;
                }
            }
        }
    }

    /** @return list<int> */
    public function keys(string $guid): array
    {
        $out = [];
        foreach ($this->db->fetchAll('SELECT LINEAGE_KEY FROM b_tasksync_file_lineage WHERE GUID = UNHEX(?) ORDER BY LINEAGE_KEY', [SqlGuidRegistry::hex($guid)]) as $row) {
            $out[] = (int) $row['LINEAGE_KEY'];
        }

        return $out;
    }

    /**
     * GUID файлов модуля с любым из ключей, в порядке появления
     *
     * @param list<int> $keys
     *
     * @return list<string>
     */
    public function guids(array $keys): array
    {
        $keys = array_values(array_filter(array_unique($keys), static fn(int $k): bool => $k > 0));
        if ($keys === []) {
            return [];
        }
        $rows = $this->db->fetchAll(
            'SELECT LOWER(HEX(GUID)) AS GUID_HEX, MIN(CREATED_AT) AS FIRST_AT FROM b_tasksync_file_lineage WHERE LINEAGE_KEY IN ('
            . implode(', ', array_fill(0, \count($keys), '?')) . ') GROUP BY GUID ORDER BY FIRST_AT, GUID_HEX',
            $keys,
        );
        $out = [];
        foreach ($rows as $row) {
            $out[] = Uuid::fromBinary((string) hex2bin((string) $row['GUID_HEX']));
        }

        return $out;
    }

    /** Перенос ключей на основной GUID (ADR-017: GUID стал псевдонимом) */
    public function rekey(string $oldGuid, string $newGuid): void
    {
        $this->remember($newGuid, $this->keys($oldGuid));
        $this->db->execute('DELETE FROM b_tasksync_file_lineage WHERE GUID = UNHEX(?)', [SqlGuidRegistry::hex($oldGuid)]);
    }
}
