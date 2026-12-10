<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Entity\Task;

use Dsefremov\Tasksync\Entity\EntityHandler;
use Dsefremov\Tasksync\Entity\File\FileHandler;
use Dsefremov\Tasksync\Entity\Group\GroupHandler;
use Dsefremov\Tasksync\Entity\RefResolver;
use Dsefremov\Tasksync\Entity\User\UserHandler;

/**
 * Задачи (#21, #22). Снимок — стандартные поля, ссылки только GUID (постановщик, ответственный, группа,
 * родительская задача, соисполнители, наблюдатели), теги, переносимые UF_*. Соисполнители, наблюдатели и
 * теги и вложения (файлы, #25) — множества (ADR-015). Пользователи, группа и родитель — зависимости: уходят раньше задачи,
 * без них получатель паркует конверт.
 */
final class TaskHandler implements EntityHandler
{
    public const TYPE = 'task';

    private const SCALARS = ['TITLE', 'DESCRIPTION', 'PRIORITY', 'STATUS', 'DEADLINE', 'START_DATE_PLAN', 'END_DATE_PLAN'];
    /** поле => тип сущности по ссылке */
    private const REFS = ['CREATED_BY' => UserHandler::TYPE, 'RESPONSIBLE_ID' => UserHandler::TYPE, 'GROUP_ID' => GroupHandler::TYPE, 'PARENT_ID' => self::TYPE];
    private const USER_SETS = ['ACCOMPLICES', 'AUDITORS'];

    public function __construct(
        private readonly TaskGateway $tasks,
        private readonly RefResolver $refs,
    ) {}

    public function type(): string
    {
        return self::TYPE;
    }

    public function schemaVersion(): int
    {
        return 1;
    }

    public function supportedSchemaVersions(): array
    {
        return [1];
    }

    public function snapshot(int $localId): ?array
    {
        $t = $this->tasks->get($localId);
        if ($t === null) {
            return null;
        }
        $out = [];
        foreach (self::SCALARS as $f) {
            $out[$f] = $t[$f] ?? null;
        }
        foreach (self::REFS as $f => $type) {
            $id = \is_numeric($t[$f] ?? null) ? (int) $t[$f] : 0;
            $out[$f] = $id > 0 ? $this->refs->guidOf($type, $id) : null;
        }
        foreach (self::USER_SETS as $f) {
            $guids = [];
            foreach (\is_array($t[$f] ?? null) ? $t[$f] : [] as $id) {
                $guid = \is_numeric($id) ? $this->refs->guidOf(UserHandler::TYPE, (int) $id) : null;
                if ($guid !== null) {
                    $guids[] = $guid;
                }
            }
            sort($guids);
            $out[$f] = array_values(array_unique($guids));
        }
        // вложения (#25): файлы по GUID — множество; не зависимость (файл больше лимита не держит задачу)
        $files = [];
        foreach (\is_array($t['FILES'] ?? null) ? $t['FILES'] : [] as $id) {
            $guid = \is_numeric($id) ? $this->refs->guidOf(FileHandler::TYPE, (int) $id) : null;
            if ($guid !== null) {
                $files[] = $guid;
            }
        }
        sort($files);
        $out['FILES'] = array_values(array_unique($files));
        $tags = [];
        foreach (\is_array($t['TAGS'] ?? null) ? $t['TAGS'] : [] as $tag) {
            if (\is_scalar($tag)) {
                $tags[] = (string) $tag;
            }
        }
        $tags = array_values(array_unique($tags));
        sort($tags);
        $out['TAGS'] = $tags;
        foreach (\is_array($t['UF'] ?? null) ? $t['UF'] : [] as $code => $value) {
            if (self::isUf((string) $code)) {
                $out[(string) $code] = $value;
            }
        }

        return $out;
    }

    public function upgrade(int $fromVersion, array $fields): array
    {
        return $fields;
    }

    public function apply(?int $localId, array $fields): int
    {
        $data = [];
        foreach (self::SCALARS as $f) {
            if (\array_key_exists($f, $fields)) {
                $data[$f] = \in_array($f, ['PRIORITY', 'STATUS'], true) ? (int) (\is_numeric($fields[$f]) ? $fields[$f] : 0) : $fields[$f];
            }
        }
        foreach (self::REFS as $f => $type) {
            if (\array_key_exists($f, $fields)) {
                $data[$f] = \is_string($fields[$f]) ? ($this->refs->localIdOf($fields[$f]) ?? 0) : 0;
            }
        }
        foreach (self::USER_SETS as $f) {
            if (\array_key_exists($f, $fields)) {
                $ids = [];
                foreach (\is_array($fields[$f]) ? $fields[$f] : [] as $guid) {
                    $id = \is_string($guid) ? $this->refs->localIdOf($guid) : null;
                    if ($id !== null) {
                        $ids[] = $id;
                    }
                }
                $data[$f] = $ids;
            }
        }
        if (\array_key_exists('FILES', $fields)) {
            $data['FILES'] = [];
            foreach (\is_array($fields['FILES']) ? $fields['FILES'] : [] as $guid) {
                $id = \is_string($guid) ? $this->refs->localIdOf($guid) : null;
                if ($id !== null) {
                    $data['FILES'][] = $id; // не доехавший файл допишется, когда придёт (Receiver::resolveLateRefs)
                }
            }
        }
        if (\array_key_exists('TAGS', $fields)) {
            $data['TAGS'] = [];
            foreach (\is_array($fields['TAGS']) ? $fields['TAGS'] : [] as $tag) {
                if (\is_scalar($tag)) {
                    $data['TAGS'][] = (string) $tag;
                }
            }
        }
        $uf = [];
        foreach ($fields as $code => $value) {
            if (self::isUf($code)) {
                $uf[$code] = $value;
            }
        }
        if ($uf !== []) {
            $data['UF'] = $uf;
        }
        if ($localId === null || $this->tasks->get($localId) === null) {
            return $this->tasks->add($data);
        }
        if ($data !== []) {
            $this->tasks->update($localId, $data);
        }

        return $localId;
    }

    /** Дата создания (ISO 8601) — только для сопоставления первичной выгрузки (#27), не поле синхронизации */
    public function createdDate(int $localId): ?string
    {
        $value = $this->tasks->get($localId)['CREATED_DATE'] ?? null;

        return \is_string($value) && $value !== '' ? $value : null;
    }

    public function setFields(): array
    {
        return ['ACCOMPLICES', 'AUDITORS', 'TAGS', 'FILES'];
    }

    public function delete(int $localId): void
    {
        if ($this->tasks->get($localId) !== null) {
            $this->tasks->delete($localId);
        }
    }

    public function restore(int $localId): bool
    {
        return $this->tasks->restore($localId);
    }

    public function dependencies(array $fields): array
    {
        $deps = [];
        foreach (array_keys(self::REFS) as $f) {
            if (\is_string($fields[$f] ?? null)) {
                $deps[] = $fields[$f];
            }
        }
        foreach (self::USER_SETS as $f) {
            foreach (\is_array($fields[$f] ?? null) ? $fields[$f] : [] as $guid) {
                if (\is_string($guid)) {
                    $deps[] = $guid;
                }
            }
        }

        return array_values(array_unique($deps));
    }

    /** UF_* задачи, кроме служебного ключа UF_SYNC_UID (ADR-004: ключ — реестр GUID, а не UF) */
    private static function isUf(string $code): bool
    {
        return str_starts_with($code, 'UF_') && $code !== 'UF_SYNC_UID';
    }
}
