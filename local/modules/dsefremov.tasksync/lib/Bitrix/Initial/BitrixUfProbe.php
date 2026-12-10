<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Bitrix\Initial;

use Dsefremov\Tasksync\Db\Db;
use Dsefremov\Tasksync\Entity\Group\GroupHandler;
use Dsefremov\Tasksync\Entity\Task\TaskHandler;
use Dsefremov\Tasksync\Entity\User\UserHandler;
use Dsefremov\Tasksync\Initial\UfProbe;

/** UF_SYNC_UID на портале — только чтение, для аномалий отчёта простановки (ADR-004: модуль поле не пишет) */
final class BitrixUfProbe implements UfProbe
{
    private const FIELD = 'UF_SYNC_UID';
    /** тип → [ENTITY_ID пользовательского поля, таблица значений] */
    private const ENTITIES = [
        TaskHandler::TYPE => ['TASKS_TASK', 'b_uts_tasks_task'],
        UserHandler::TYPE => ['USER', 'b_uts_user'],
        GroupHandler::TYPE => ['SONET_GROUP', 'b_uts_sonet_group'],
    ];

    public function __construct(private readonly Db $db) {}

    public function exists(string $entityType): bool
    {
        $entity = self::ENTITIES[$entityType][0] ?? null;

        return $entity !== null && $this->db->fetchOne('SELECT ID FROM b_user_field WHERE ENTITY_ID = ? AND FIELD_NAME = ?', [$entity, self::FIELD]) !== null;
    }

    public function values(string $entityType): array
    {
        if (!$this->exists($entityType)) {
            return [];
        }
        $out = [];
        try {
            foreach ($this->db->fetchAll('SELECT VALUE_ID, ' . self::FIELD . ' AS V FROM ' . self::ENTITIES[$entityType][1] . ' WHERE ' . self::FIELD . ' IS NOT NULL AND ' . self::FIELD . " <> ''") as $r) {
                $out[(int) $r['VALUE_ID']] = (string) $r['V'];
            }
        } catch (\Throwable) {
            return []; // таблицы значений ещё нет (поле без значений)
        }

        return $out;
    }
}
