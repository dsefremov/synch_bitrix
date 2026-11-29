<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Registry;

use Dsefremov\Tasksync\Clock\Hlc;
use Dsefremov\Tasksync\Db\Db;
use Dsefremov\Tasksync\Guid\Uuid;

final class SqlGuidRegistry implements GuidRegistry
{
    private const COLUMNS = 'LOWER(HEX(GUID)) AS GUID_HEX, ENTITY_TYPE, LOCAL_ID, ORIGIN_NODE, STATE, HLC_DELETED';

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
        } elseif (!$record->isDeleted() || $record->hlcDeleted === null || $hlc->compare($record->hlcDeleted) > 0) {
            $this->db->execute(
                'UPDATE b_tasksync_guid SET STATE = ?, HLC_DELETED = ? WHERE GUID = UNHEX(?)',
                [GuidRecord::STATE_DELETED, (string) $hlc, self::hex($record->guid)],
            );
        }

        return $this->findByGuid($guid) ?? throw new \LogicException('Запись реестра не найдена после удаления');
    }

    public function restore(string $guid): void
    {
        $record = $this->findByGuid($guid);
        if ($record === null) {
            return;
        }
        $this->db->execute(
            'UPDATE b_tasksync_guid SET STATE = ?, HLC_DELETED = NULL WHERE GUID = UNHEX(?)',
            [GuidRecord::STATE_ACTIVE, self::hex($record->guid)],
        );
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

        return new GuidRecord(
            Uuid::fromBinary((string) hex2bin((string) $row['GUID_HEX'])),
            (string) $row['ENTITY_TYPE'],
            $row['LOCAL_ID'] === null ? null : (int) $row['LOCAL_ID'],
            (string) $row['ORIGIN_NODE'],
            (string) $row['STATE'],
            $hlc === null || $hlc === '' ? null : Hlc::parse((string) $hlc),
        );
    }
}
