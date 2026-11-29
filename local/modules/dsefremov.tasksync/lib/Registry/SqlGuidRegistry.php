<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Registry;

use Dsefremov\Tasksync\Clock\Hlc;
use Dsefremov\Tasksync\Db\Db;
use Dsefremov\Tasksync\Guid\Uuid;

final class SqlGuidRegistry implements GuidRegistry
{
    private const COLUMNS = 'LOWER(HEX(GUID)) AS GUID_HEX, ENTITY_TYPE, LOCAL_ID, ORIGIN_NODE, STATE, HLC_DELETED, HLC_RESTORED';

    public function __construct(private readonly Db $db) {}

    public function findByGuid(string $guid): ?GuidRecord
    {
        $hex = self::hex($guid);
        $row = $this->db->fetchOne('SELECT ' . self::COLUMNS . ' FROM b_tasksync_guid WHERE GUID = UNHEX(?)', [$hex]);
        if ($row === null) {
            $alias = $this->db->fetchOne(
                'SELECT LOWER(HEX(GUID)) AS MAIN FROM b_tasksync_guid_alias WHERE ALIAS_GUID = UNHEX(?)',
                [$hex],
            );
            if ($alias !== null) {
                $row = $this->db->fetchOne(
                    'SELECT ' . self::COLUMNS . ' FROM b_tasksync_guid WHERE GUID = UNHEX(?)',
                    [(string) $alias['MAIN']],
                );
            }
        }

        return $row === null ? null : self::record($row);
    }

    public function findByLocal(string $entityType, int $localId): ?GuidRecord
    {
        $row = $this->db->fetchOne(
            'SELECT ' . self::COLUMNS . ' FROM b_tasksync_guid WHERE ENTITY_TYPE = ? AND LOCAL_ID = ?',
            [$entityType, $localId],
        );

        return $row === null ? null : self::record($row);
    }

    public function registerLocal(string $entityType, int $localId, string $originNode): GuidRecord
    {
        $existing = $this->findByLocal($entityType, $localId);
        if ($existing !== null) {
            return $existing;
        }
        try {
            $this->insert(Uuid::v4(), $entityType, $localId, $originNode, GuidRecord::STATE_ACTIVE, null);
        } catch (\Throwable $e) {
            // гонка двух обработчиков одного события: выигравший уже вставил запись
            if (!$this->db->isDuplicateKey($e)) {
                throw $e;
            }
        }

        return $this->findByLocal($entityType, $localId) ?? throw new \LogicException('Запись реестра не найдена после вставки');
    }

    public function bind(string $guid, string $entityType, int $localId, string $originNode): GuidRecord
    {
        $byGuid = $this->findByGuid($guid);
        $byLocal = $this->findByLocal($entityType, $localId);
        if ($byLocal !== null && $byLocal->guid !== ($byGuid->guid ?? $guid)) {
            throw new RegistryConflictException(sprintf('%s #%d уже связан с GUID %s', $entityType, $localId, $byLocal->guid));
        }
        if ($byGuid !== null) {
            if ($byGuid->entityType !== $entityType) {
                throw new RegistryConflictException(sprintf('GUID %s принадлежит типу %s', $guid, $byGuid->entityType));
            }
            if ($byGuid->localId === $localId) {
                return $byGuid;
            }
            if ($byGuid->localId !== null) {
                throw new RegistryConflictException(sprintf('GUID %s уже связан с #%d', $guid, $byGuid->localId));
            }
            $this->db->execute(
                'UPDATE b_tasksync_guid SET LOCAL_ID = ? WHERE GUID = UNHEX(?)',
                [$localId, self::hex($byGuid->guid)],
            );
        } else {
            $this->insert($guid, $entityType, $localId, $originNode, GuidRecord::STATE_ACTIVE, null);
        }

        return $this->findByGuid($guid) ?? throw new \LogicException('Запись реестра не найдена после связывания');
    }

    public function markDeleted(string $guid, Hlc $hlc, ?string $entityType = null, ?string $originNode = null): GuidRecord
    {
        $record = $this->findByGuid($guid);
        if ($record === null) {
            // удаление сущности, которой здесь не было: надгробие без LOCAL_ID, чтобы опоздавший upsert не воскресил её
            if ($entityType === null || $originNode === null) {
                throw new \InvalidArgumentException('Для неизвестного GUID нужны тип и узел');
            }
            $this->insert($guid, $entityType, null, $originNode, GuidRecord::STATE_DELETED, $hlc);
        } elseif ($record->hlcRestored !== null && $hlc->compare($record->hlcRestored) <= 0) {
            // удаление, которое уже снято более поздним restore: устарело
            return $record;
        } elseif (!$record->isDeleted() || $record->hlcDeleted === null || $hlc->compare($record->hlcDeleted) > 0) {
            $this->db->execute(
                'UPDATE b_tasksync_guid SET STATE = ?, HLC_DELETED = ? WHERE GUID = UNHEX(?)',
                [GuidRecord::STATE_DELETED, (string) $hlc, self::hex($record->guid)],
            );
        }

        return $this->findByGuid($guid) ?? throw new \LogicException('Запись реестра не найдена после удаления');
    }

    public function restore(string $guid, Hlc $hlc): bool
    {
        $record = $this->findByGuid($guid);
        if ($record === null) {
            return false;
        }
        if ($record->isDeleted() && $record->hlcDeleted !== null && $hlc->compare($record->hlcDeleted) <= 0) {
            return false; // удаление новее восстановления — надгробие остаётся
        }
        if ($record->hlcRestored !== null && $hlc->compare($record->hlcRestored) <= 0 && !$record->isDeleted()) {
            return true; // это восстановление уже учтено
        }
        $this->db->execute(
            'UPDATE b_tasksync_guid SET STATE = ?, HLC_RESTORED = ? WHERE GUID = UNHEX(?)',
            [GuidRecord::STATE_ACTIVE, (string) $hlc, self::hex($record->guid)],
        );

        return true;
    }

    public function relink(string $guid, int $localId): GuidRecord
    {
        $record = $this->findByGuid($guid) ?? throw new \InvalidArgumentException('GUID не найден в реестре');
        $other = $this->findByLocal($record->entityType, $localId);
        if ($other !== null && $other->guid !== $record->guid) {
            throw new RegistryConflictException(sprintf('%s #%d уже связан с GUID %s', $record->entityType, $localId, $other->guid));
        }
        $this->db->execute('UPDATE b_tasksync_guid SET LOCAL_ID = ? WHERE GUID = UNHEX(?)', [$localId, self::hex($record->guid)]);

        return new GuidRecord($record->guid, $record->entityType, $localId, $record->originNode, $record->state, $record->hlcDeleted, $record->hlcRestored);
    }

    public function addAlias(string $aliasGuid, string $mainGuid): void
    {
        if ($this->findByGuid($mainGuid) === null) {
            throw new \InvalidArgumentException('Основной GUID не найден в реестре');
        }
        $this->db->transaction(function () use ($aliasGuid, $mainGuid): void {
            $this->db->execute('DELETE FROM b_tasksync_guid_alias WHERE ALIAS_GUID = UNHEX(?)', [self::hex($aliasGuid)]);
            $this->db->execute(
                'INSERT INTO b_tasksync_guid_alias (ALIAS_GUID, GUID, CREATED_AT) VALUES (UNHEX(?), UNHEX(?), ?)',
                [self::hex($aliasGuid), self::hex($mainGuid), time()],
            );
        });
    }

    /** Основной GUID для псевдонима (сам GUID, если он не псевдоним) */
    public function canonical(string $guid): string
    {
        if (!Uuid::isValid($guid)) {
            return $guid;
        }
        $alias = $this->db->fetchOne('SELECT LOWER(HEX(GUID)) AS MAIN FROM b_tasksync_guid_alias WHERE ALIAS_GUID = UNHEX(?)', [self::hex($guid)]);

        return $alias === null ? $guid : Uuid::fromBinary((string) hex2bin((string) $alias['MAIN']));
    }

    /**
     * ADR-017: локальный GUID стенда 2 уступает каноническому GUID стенда 1 (primary_node). Привязка к
     * локальной сущности не меняется (LOCAL_ID тот же) — меняется ключ записи реестра и её состояния,
     * прежний GUID становится псевдонимом: ссылки по нему продолжают разрешаться.
     */
    public function rekey(string $oldGuid, string $canonicalGuid): GuidRecord
    {
        return $this->db->transaction(function () use ($oldGuid, $canonicalGuid): GuidRecord {
            $record = $this->findByGuid($oldGuid);
            if ($record === null || $record->guid !== $oldGuid) {
                throw new \InvalidArgumentException('GUID для смены ключа не найден в реестре');
            }
            if ($this->findByGuid($canonicalGuid) !== null) {
                throw new RegistryConflictException(sprintf('GUID %s уже есть в реестре', $canonicalGuid));
            }
            $old = self::hex($oldGuid);
            $new = self::hex($canonicalGuid);
            $this->db->execute('UPDATE b_tasksync_guid SET GUID = UNHEX(?) WHERE GUID = UNHEX(?)', [$new, $old]);
            foreach (['b_tasksync_state', 'b_tasksync_field_state', 'b_tasksync_set_state', 'b_tasksync_dirty', 'b_tasksync_file_lineage'] as $table) {
                $this->db->execute('DELETE FROM ' . $table . ' WHERE GUID = UNHEX(?)', [$new]);
                $this->db->execute('UPDATE ' . $table . ' SET GUID = UNHEX(?) WHERE GUID = UNHEX(?)', [$new, $old]);
            }
            // ещё не замороженные записи уйдут уже с каноническим GUID; замороженные пир разрешит по псевдониму
            $this->db->execute('UPDATE b_tasksync_outbox SET GUID = UNHEX(?) WHERE GUID = UNHEX(?) AND PAYLOAD IS NULL', [$new, $old]);
            $this->db->execute('UPDATE b_tasksync_guid_alias SET GUID = UNHEX(?) WHERE GUID = UNHEX(?)', [$new, $old]);
            $this->db->execute(
                'INSERT INTO b_tasksync_guid_alias (ALIAS_GUID, GUID, CREATED_AT) VALUES (UNHEX(?), UNHEX(?), ?)',
                [$old, $new, time()],
            );

            return new GuidRecord($canonicalGuid, $record->entityType, $record->localId, $record->originNode, $record->state, $record->hlcDeleted, $record->hlcRestored);
        });
    }

    private function insert(string $guid, string $entityType, ?int $localId, string $originNode, string $state, ?Hlc $hlcDeleted): void
    {
        $this->db->execute(
            'INSERT INTO b_tasksync_guid (GUID, ENTITY_TYPE, LOCAL_ID, ORIGIN_NODE, STATE, HLC_DELETED) VALUES (UNHEX(?), ?, ?, ?, ?, ?)',
            [self::hex($guid), $entityType, $localId, $originNode, $state, $hlcDeleted === null ? null : (string) $hlcDeleted],
        );
    }

    public static function hex(string $guid): string
    {
        if (!Uuid::isValid($guid)) {
            throw new \InvalidArgumentException('Неверный GUID');
        }

        return str_replace('-', '', strtolower($guid));
    }

    /** @param array<string, scalar|null> $row */
    private static function record(array $row): GuidRecord
    {
        $hlc = $row['HLC_DELETED'];
        $restored = $row['HLC_RESTORED'] ?? null;

        return new GuidRecord(
            Uuid::fromBinary((string) hex2bin((string) $row['GUID_HEX'])),
            (string) $row['ENTITY_TYPE'],
            $row['LOCAL_ID'] === null ? null : (int) $row['LOCAL_ID'],
            (string) $row['ORIGIN_NODE'],
            (string) $row['STATE'],
            $hlc === null || $hlc === '' ? null : Hlc::parse((string) $hlc),
            $restored === null || $restored === '' ? null : Hlc::parse((string) $restored),
        );
    }
}
