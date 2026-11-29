<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Queue;

use Dsefremov\Tasksync\Db\Db;
use Dsefremov\Tasksync\Guid\Uuid;
use Dsefremov\Tasksync\Registry\SqlGuidRegistry;

/**
 * Очередь скачивания содержимого файлов (ADR-022). Конверт файла применяется без содержимого и ставит сюда
 * задание; воркер получателя после коммита качает поток во временный файл, проверяет sha256 и прикрепляет.
 * Один GUID — одно задание: новое состояние файла (переименование, новая версия) заменяет поля.
 */
final class SqlFileJobs
{
    public const PENDING = 'pending';
    public const DEAD = 'dead';

    public function __construct(private readonly Db $db) {}

    /**
     * @param array<string, mixed> $fields NAME, SIZE, MIME, SHA256
     * @param int|null $localId файл здесь уже есть — новая версия его содержимого
     */
    public function enqueue(string $guid, ?int $localId, array $fields, int $now): void
    {
        $hex = SqlGuidRegistry::hex($guid);
        $json = json_encode($fields, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $updated = $this->db->execute(
            'UPDATE b_tasksync_file_job SET LOCAL_ID = ?, FIELDS = ?, STATUS = ?, ATTEMPTS = 0, NEXT_AT = ?, LAST_ERROR = NULL, UPDATED_AT = ? WHERE GUID = UNHEX(?)',
            [$localId, $json, self::PENDING, $now, $now, $hex],
        );
        if ($updated === 0) {
            $this->db->execute(
                'INSERT INTO b_tasksync_file_job (GUID, LOCAL_ID, FIELDS, STATUS, ATTEMPTS, NEXT_AT, CREATED_AT, UPDATED_AT) VALUES (UNHEX(?), ?, ?, ?, 0, ?, ?, ?)',
                [$hex, $localId, $json, self::PENDING, $now, $now, $now],
            );
        }
    }

    /** @return list<array{id: int, guid: string, local_id: int|null, fields: array<string, mixed>, attempts: int, created_at: int}> */
    public function due(int $now, int $limit): array
    {
        $out = [];
        $rows = $this->db->fetchAll(
            'SELECT ID, LOWER(HEX(GUID)) AS H, LOCAL_ID, FIELDS, ATTEMPTS, CREATED_AT FROM b_tasksync_file_job WHERE STATUS = ? AND NEXT_AT <= ? ORDER BY NEXT_AT, ID LIMIT ' . max(1, $limit),
            [self::PENDING, $now],
        );
        foreach ($rows as $row) {
            $fields = json_decode((string) $row['FIELDS'], true);
            $clean = [];
            foreach (\is_array($fields) ? $fields : [] as $k => $v) {
                $clean[(string) $k] = $v;
            }
            $out[] = [
                'id' => (int) $row['ID'],
                'guid' => Uuid::fromBinary((string) hex2bin((string) $row['H'])),
                'local_id' => $row['LOCAL_ID'] === null ? null : (int) $row['LOCAL_ID'],
                'fields' => $clean,
                'attempts' => (int) $row['ATTEMPTS'],
                'created_at' => (int) $row['CREATED_AT'],
            ];
        }

        return $out;
    }

    /** @return array{status: string, attempts: int, next_at: int, error: string|null}|null */
    public function find(string $guid): ?array
    {
        $row = $this->db->fetchOne('SELECT STATUS, ATTEMPTS, NEXT_AT, LAST_ERROR FROM b_tasksync_file_job WHERE GUID = UNHEX(?)', [SqlGuidRegistry::hex($guid)]);

        return $row === null ? null : [
            'status' => (string) $row['STATUS'],
            'attempts' => (int) $row['ATTEMPTS'],
            'next_at' => (int) $row['NEXT_AT'],
            'error' => $row['LAST_ERROR'] === null ? null : (string) $row['LAST_ERROR'],
        ];
    }

    /** Имя файла из конверта задания (для пометки сообщения и журнала) */
    public function name(string $guid): ?string
    {
        $row = $this->db->fetchOne('SELECT FIELDS FROM b_tasksync_file_job WHERE GUID = UNHEX(?)', [SqlGuidRegistry::hex($guid)]);
        $fields = $row === null ? null : json_decode((string) $row['FIELDS'], true);

        return \is_array($fields) && \is_string($fields['NAME'] ?? null) ? $fields['NAME'] : null;
    }

    public function done(int $id): void
    {
        $this->db->execute('DELETE FROM b_tasksync_file_job WHERE ID = ?', [$id]);
    }

    /** Повтор позже; $attempts — уже израсходованные попытки (пир недоступен — не растут, ADR-019) */
    public function retry(int $id, int $attempts, int $nextAt, string $error, int $now): void
    {
        $this->db->execute(
            'UPDATE b_tasksync_file_job SET ATTEMPTS = ?, NEXT_AT = ?, LAST_ERROR = ?, UPDATED_AT = ? WHERE ID = ?',
            [$attempts, $nextAt, mb_substr($error, 0, 1000), $now, $id],
        );
    }

    public function dead(int $id, int $attempts, string $error, int $now): void
    {
        $this->db->execute(
            'UPDATE b_tasksync_file_job SET STATUS = ?, ATTEMPTS = ?, LAST_ERROR = ?, UPDATED_AT = ? WHERE ID = ?',
            [self::DEAD, $attempts, mb_substr($error, 0, 1000), $now, $id],
        );
    }

    /** @return array<string, int> число заданий по статусам */
    public function counts(): array
    {
        $out = [];
        foreach ($this->db->fetchAll('SELECT STATUS, COUNT(*) AS C FROM b_tasksync_file_job GROUP BY STATUS') as $row) {
            $out[(string) $row['STATUS']] = (int) $row['C'];
        }

        return $out;
    }
}
