<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Bitrix\Tasks;

use Bitrix\Main\Type\DateTime;
use Bitrix\Recyclebin\Internals\Models\RecyclebinTable;
use Bitrix\Recyclebin\Recyclebin;
use Bitrix\Tasks\Internals\TaskTable;
use Bitrix\Tasks\Util\User;
use Dsefremov\Tasksync\Bitrix\ActingUser;
use Dsefremov\Tasksync\Entity\Task\TaskGateway;

/**
 * Задачи через классический API CTaskItem (#21): штатные события, права (от имени администратора портала),
 * корзина. Почему не Bitrix\Tasks\V2: публичные команды V2 принимают внутренние объекты Internal\Entity —
 * это и есть риск R1; адаптер держит API Битрикс в одном месте (см. docs/decisions.md, ADR-016).
 *
 * Даты — ISO 8601 в UTC; UF — только скалярные пользовательские поля (string, integer, double, boolean).
 */
final class ClassicTaskGateway implements TaskGateway
{
    private const DATES = ['DEADLINE', 'START_DATE_PLAN', 'END_DATE_PLAN'];
    private const UF_TYPES = ['string', 'integer', 'double', 'boolean'];
    private const UF_SKIP = ['UF_SYNC_UID', 'UF_CRM_TASK', 'UF_TASK_WEBDAV_FILES', 'UF_MAIL_MESSAGE'];

    private function admin(): int
    {
        return (int) User::getAdminId();
    }

    /**
     * Изменение — от имени автора или технического пользователя (ADR-018); не хватило прав — от имени
     * администратора портала (входящее изменение уже прошло проверку на стенде автора).
     *
     * @template T
     *
     * @param \Closure(int): T $call
     *
     * @return T
     */
    private function asActor(\Closure $call): mixed
    {
        $actor = ActingUser::id();
        try {
            return $call($actor);
        } catch (\TasksException $e) {
            if ($actor === $this->admin()) {
                throw $e;
            }

            return $call($this->admin());
        }
    }

    public function get(int $id): ?array
    {
        if ($id <= 0 || TaskTable::getById($id)->fetch() === false) {
            return null; // нет или в корзине
        }
        try {
            $d = (new \CTaskItem($id, $this->admin()))->getData(false);
        } catch (\Throwable) {
            return null;
        }
        $out = [
            'TITLE' => (string) $d['TITLE'],
            'DESCRIPTION' => (string) $d['DESCRIPTION'],
            'PRIORITY' => (int) $d['PRIORITY'],
            'STATUS' => (int) $d['STATUS'],
            'CREATED_BY' => (int) $d['CREATED_BY'],
            'RESPONSIBLE_ID' => (int) $d['RESPONSIBLE_ID'],
            'GROUP_ID' => (int) $d['GROUP_ID'],
            'PARENT_ID' => (int) $d['PARENT_ID'],
            'ACCOMPLICES' => array_map(intval(...), (array) ($d['ACCOMPLICES'] ?? [])),
            'AUDITORS' => array_map(intval(...), (array) ($d['AUDITORS'] ?? [])),
            'TAGS' => array_values(array_map(strval(...), (array) ($d['TAGS'] ?? []))),
            'FILES' => array_values(self::attached($id)),
            'UF' => [],
        ];
        foreach (self::DATES as $f) {
            $out[$f] = self::toIso($d[$f] ?? null);
        }
        $out['CREATED_DATE'] = self::toIso($d['CREATED_DATE'] ?? null); // сопоставление первичной выгрузки (#27)
        foreach ($this->ufMeta($id) as $code => $meta) {
            $v = $meta['VALUE'] ?? null;
            $out['UF'][$code] = $meta['MULTIPLE'] === 'Y' ? array_values((array) ($v ?? [])) : $v;
        }

        return $out;
    }

    public function add(array $fields): int
    {
        $data = $this->toBitrix($fields);
        $data += ['CREATED_BY' => ActingUser::id(), 'RESPONSIBLE_ID' => ActingUser::id()];

        return $this->asActor(static fn(int $u): int => (int) \CTaskItem::add($data, $u)->getId());
    }

    public function update(int $id, array $fields): void
    {
        $data = $this->toBitrix($fields, $id);
        if ($data !== []) {
            $this->asActor(static fn(int $u): bool => (new \CTaskItem($id, $u))->update($data) !== false);
        }
    }

    public function delete(int $id): void
    {
        try {
            $this->asActor(static fn(int $u): bool => (new \CTaskItem($id, $u))->delete() !== false); // штатно: в корзину
        } catch (\TasksException) {
            // после восстановления из корзины в том же процессе CTaskItem видит устаревшие права (кэш модуля);
            // CTasks::Delete — тот же штатный путь удаления (событие OnBeforeTaskDelete → корзина)
            (new \CTasks())->Delete($id);
        }
    }

    public function restore(int $id): bool
    {
        if (!\Bitrix\Main\Loader::includeModule('recyclebin')) {
            return false;
        }
        $bin = RecyclebinTable::getList([
            'select' => ['ID'],
            'filter' => ['=ENTITY_ID' => $id, '=ENTITY_TYPE' => 'tasks_task'],
            'order' => ['ID' => 'DESC'],
        ])->fetch();
        if ($bin === false) {
            return false;
        }
        $r = Recyclebin::restore((int) $bin['ID'], ['skipAdminRightsCheck' => true]);

        return \is_object($r) ? $r->isSuccess() : (bool) $r;
    }

    /**
     * Вложения задачи (#25): ID вложения (b_disk_attached_object) → ID файла Диска. Файл в корзине Диска
     * (ADR-032: «удалить» в UI) вложением не считается — его строка остаётся у ядра до очистки корзины.
     *
     * @return array<int, int>
     */
    private static function attached(int $taskId, bool $trashed = false): array
    {
        $out = [];
        if ($taskId <= 0) {
            return $out;
        }
        $rows = \Bitrix\Main\Application::getConnection()->query(
            'SELECT a.ID, a.OBJECT_ID, COALESCE(o.DELETED_TYPE, 0) AS DELETED_TYPE FROM b_disk_attached_object a LEFT JOIN b_disk_object o ON o.ID = a.OBJECT_ID'
            . " WHERE a.MODULE_ID = 'tasks' AND a.ENTITY_ID = " . $taskId
            . " AND a.ENTITY_TYPE = '" . \Bitrix\Main\Application::getConnection()->getSqlHelper()->forSql(\Bitrix\Tasks\Integration\Disk\Connector\Task::class) . "' ORDER BY a.ID",
        )->fetchAll();
        foreach ($rows as $r) {
            if (((int) $r['DELETED_TYPE'] !== 0) === $trashed) {
                $out[(int) $r['ID']] = (int) $r['OBJECT_ID'];
            }
        }

        return $out;
    }

    /**
     * Список файлов Диска → значение UF_TASK_WEBDAV_FILES: уже прикреплённые — ID вложения, новые — n<ID файла>;
     * отсутствующие в списке открепляются (файл на Диске остаётся, ARCH 3.7). Вложения с файлом в корзине
     * сохраняются как есть: восстановление из корзины вернёт их в задачу (ADR-032).
     *
     * @param list<int> $fileIds
     *
     * @return list<int|string>
     */
    private static function webdavValue(int $taskId, array $fileIds): array
    {
        $byFile = array_flip(self::attached($taskId));
        $out = [];
        foreach (array_unique($fileIds) as $fileId) {
            $out[] = isset($byFile[$fileId]) ? $byFile[$fileId] : 'n' . $fileId;
        }
        foreach (array_keys(self::attached($taskId, true)) as $attachedId) {
            $out[] = $attachedId;
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $fields
     *
     * @return array<string, mixed>
     */
    private function toBitrix(array $fields, int $taskId = 0): array
    {
        $data = [];
        foreach ($fields as $k => $v) {
            if ($k === 'FILES') {
                $data['UF_TASK_WEBDAV_FILES'] = self::webdavValue($taskId, array_map(intval(...), (array) $v));
                if ($data['UF_TASK_WEBDAV_FILES'] === []) {
                    $data['UF_TASK_WEBDAV_FILES'] = ['']; // пустой список — открепить все
                }
            } elseif ($k === 'UF') {
                $allowed = $this->ufMeta();
                foreach ((array) $v as $code => $value) {
                    if (isset($allowed[$code])) {
                        $data[$code] = $value;
                    }
                }
            } elseif (\in_array($k, self::DATES, true)) {
                $data[$k] = \is_string($v) && $v !== '' ? DateTime::createFromTimestamp((int) strtotime($v)) : '';
            } elseif (\in_array($k, ['GROUP_ID', 'PARENT_ID'], true)) {
                $data[$k] = (int) $v > 0 ? (int) $v : 0;
            } elseif (\in_array($k, ['CREATED_BY', 'RESPONSIBLE_ID'], true)) {
                if ((int) $v > 0) {
                    $data[$k] = (int) $v;
                }
            } else {
                $data[$k] = $v;
            }
        }

        return $data;
    }

    /** @return array<string, array<string, mixed>> переносимые UF задачи */
    private function ufMeta(int $id = 0): array
    {
        global $USER_FIELD_MANAGER;
        $out = [];
        foreach ((array) $USER_FIELD_MANAGER->GetUserFields('TASKS_TASK', $id) as $code => $meta) {
            if (\in_array($code, self::UF_SKIP, true) || !\in_array($meta['USER_TYPE_ID'] ?? '', self::UF_TYPES, true)) {
                continue;
            }
            $out[$code] = $meta;
        }

        return $out;
    }

    private static function toIso(mixed $value): ?string
    {
        if ($value === null || $value === '' || $value === false) {
            return null;
        }
        $ts = $value instanceof DateTime ? $value->getTimestamp() : MakeTimeStamp((string) $value);

        return $ts ? gmdate('Y-m-d\TH:i:s+00:00', (int) $ts) : null;
    }
}
