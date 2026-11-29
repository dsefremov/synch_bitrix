<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Install;

use Dsefremov\Tasksync\Db\Db;
use Dsefremov\Tasksync\Sync\RestoreEpoch;

/**
 * Миграции схемы по версии модуля (ADR-023). Переустановка модуля не нужна и запрещена: она стирает реестр GUID.
 *
 * Номер схемы хранится в курсоре `schema_version` (b_tasksync_cursor, рядом с данными). Каждый прогон идемпотентен:
 *  1) недостающие таблицы, колонки и индексы install.sql добавляются (данные не трогаются; колонки — только добавление);
 *  2) шаги версий (STEPS) — для изменений, которые не выражаются добавлением (переименование, перенос данных); каждый
 *     шаг сам проверяет, нужен ли он, и запускается, только пока номер схемы ниже его версии;
 *  3) подписки модуля приводятся к Events::LIST (недостающие — регистрируются, лишние обработчики модуля — снимаются);
 *  4) записывается номер схемы.
 * Повторный прогон ничего не меняет и возвращает пустой список действий.
 */
final class Migrator
{
    public const CURSOR = 'schema_version';

    /** Номер схемы → версия модуля. 1 — этап 2 (develop ec78fc1); 2 — этап 3 (#20–#25, ревью); 3 — этап 4 (#26–#27); 4 — этап 5 (#28–#29); 5 — этап 6 (#30–#32) */
    public const VERSIONS = [1 => '0.1.0', 2 => '0.2.0', 3 => '0.3.0', 4 => '0.4.0', 5 => '0.5.0', 6 => '0.6.0', 7 => '0.7.0'];

    public const SCHEMA = 7;

    /** @var array<int, string> что меняет версия (для журнала; DDL — в install.sql) */
    public const NOTES = [
        2 => 'этап 3: outbox.ACTOR_ID/WAITING_SINCE, signal.LEVEL, b_tasksync_set_state, b_tasksync_owner, b_tasksync_file_job; подписки tasks/im/disk/main, в т. ч. Disk File::OnAfterUpdate',
        3 => 'этап 4: b_tasksync_stamp_progress, b_tasksync_match_candidate, b_tasksync_initial_run (первичная выгрузка)',
        4 => 'этап 5: inbox.PARKED_SINCE/REQUESTED_AT (запрос зависимости через 10 минут), restore_epoch при установке и обновлении',
        5 => 'этап 6: b_tasksync_run (журнал сверок и пересинхронизаций), b_tasksync_file_lineage (копии файлов Диска, ADR-032), файлы админки в /bitrix/admin',
        6 => 'приёмка #33–34: подписки socialnetwork на правки и участников рабочих групп (ADR-033)',
        7 => 'приёмка #33–34: b_tasksync_reminder_set — наборы напоминаний пользователей в задачах (ADR-034)',
    ];

    /** @var list<string> */
    public array $log = [];

    public function __construct(
        private readonly Db $db,
        private readonly SchemaInspector $inspector,
        private readonly SchemaDefinition $schema,
        private readonly EventBinder $events,
    ) {}

    /** @return int номер схемы до прогона (0 — модуль не ставился, 1 — 0.1.x без номера) */
    public function currentSchema(): int
    {
        if (!$this->inspector->tableExists('b_tasksync_guid')) {
            return 0;
        }
        if (!$this->inspector->tableExists('b_tasksync_cursor')) {
            return 1;
        }
        $row = $this->db->fetchOne('SELECT VALUE FROM b_tasksync_cursor WHERE NAME = ?', [self::CURSOR]);

        return $row === null ? 1 : (int) $row['VALUE'];
    }

    public function isBehind(): bool
    {
        return $this->currentSchema() < self::SCHEMA;
    }

    /** @return list<string> выполненные действия (пусто — схема уже актуальна) */
    public function migrate(): array
    {
        $this->log = [];
        $from = $this->currentSchema();
        if ($from > self::SCHEMA) {
            throw new \RuntimeException(sprintf('схема БД %d новее кода модуля (%d): откат версии модуля не поддерживается', $from, self::SCHEMA));
        }
        $dialect = $this->inspector->dialect;
        foreach ($this->schema->tables as $table => $def) {
            if (!$this->inspector->tableExists($table)) {
                foreach ($this->schema->createStatements($table, $dialect) as $sql) {
                    $this->db->execute($sql);
                }
                $this->log[] = 'таблица ' . $table . ' создана';
                continue;
            }
            $have = array_map('strtoupper', $this->inspector->columns($table));
            foreach (array_keys($def['columns']) as $column) {
                if (!\in_array(strtoupper($column), $have, true)) {
                    $this->db->execute($this->schema->addColumn($table, $column, $dialect));
                    $this->log[] = 'колонка ' . $table . '.' . $column . ' добавлена';
                }
            }
            $haveIdx = array_map('strtolower', $this->inspector->indexes($table));
            foreach (array_keys($def['indexes']) as $index) {
                if (!\in_array(strtolower($index), $haveIdx, true)) {
                    $this->db->execute($this->schema->createIndex($table, $index));
                    $this->log[] = 'индекс ' . $table . '.' . $index . ' создан';
                }
            }
        }
        foreach ($this->steps() as $version => $step) {
            if ($from < $version) {
                foreach ($step() as $line) {
                    $this->log[] = $line;
                }
            }
        }
        $this->syncEvents();
        if ($from !== self::SCHEMA) {
            if ($this->db->fetchOne('SELECT 1 AS X FROM b_tasksync_cursor WHERE NAME = ?', [self::CURSOR]) === null) {
                $this->db->execute('INSERT INTO b_tasksync_cursor (NAME, VALUE) VALUES (?, ?)', [self::CURSOR, self::SCHEMA]);
            } else {
                $this->db->execute('UPDATE b_tasksync_cursor SET VALUE = ? WHERE NAME = ?', [self::SCHEMA, self::CURSOR]);
            }
            $this->log[] = sprintf('схема %s → %s', self::VERSIONS[$from] ?? 'нет', self::VERSIONS[self::SCHEMA]);
        }

        return $this->log;
    }

    /**
     * Шаги версий, которые не сводятся к добавлению таблиц, колонок и индексов. Каждый идемпотентен.
     *
     * @return array<int, \Closure(): list<string>>
     */
    private function steps(): array
    {
        return [
            // 0.2.0: у сигналов 0.1.x нет уровня — колонка добавлена со значением 'warn' по умолчанию; info-коды поправить
            2 => function (): array {
                $n = $this->db->execute("UPDATE b_tasksync_signal SET LEVEL = 'info' WHERE CODE IN ('guid_alias', 'chat_file_copy') AND LEVEL <> 'info'");

                return $n > 0 ? ['сигналы: уровень info у ' . $n . ' записей'] : [];
            },
            // 0.4.0 (#29): restore_epoch раньше не задавался (0) — случайное значение на установку; обнаружение отката
            4 => function (): array {
                $row = $this->db->fetchOne('SELECT VALUE FROM b_tasksync_cursor WHERE NAME = ?', [RestoreEpoch::CURSOR]);
                if ($row !== null && (int) $row['VALUE'] !== 0) {
                    return [];
                }
                $row === null
                    ? $this->db->execute('INSERT INTO b_tasksync_cursor (NAME, VALUE) VALUES (?, ?)', [RestoreEpoch::CURSOR, RestoreEpoch::random()])
                    : $this->db->execute('UPDATE b_tasksync_cursor SET VALUE = ? WHERE NAME = ?', [RestoreEpoch::random(), RestoreEpoch::CURSOR]);

                return ['restore_epoch задан'];
            },
        ];
    }

    private function syncEvents(): void
    {
        $want = [];
        foreach (Events::LIST as $e) {
            $want[self::key($e)] = $e;
        }
        $have = [];
        foreach ($this->events->registered() as $e) {
            $have[self::key($e)] = $e;
        }
        foreach (array_diff_key($want, $have) as $e) {
            $this->events->register(...$e);
            $this->log[] = 'подписка ' . $e[0] . ':' . $e[1] . ' → ' . $e[3] . ' зарегистрирована';
        }
        foreach (array_diff_key($have, $want) as $e) {
            $this->events->unregister(...$e);
            $this->log[] = 'лишняя подписка ' . $e[0] . ':' . $e[1] . ' → ' . $e[3] . ' снята';
        }
    }

    /** @param array{0: string, 1: string, 2: string, 3: string} $e */
    private static function key(array $e): string
    {
        return strtolower($e[0] . '|' . $e[1] . '|' . $e[2] . '|' . $e[3]);
    }
}
