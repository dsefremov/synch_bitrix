-- Таблицы ядра синхронизации (ARCH.md 3.1, 3.12.8, 3.13; docs/decisions.md ADR-004: GUID только здесь).
-- Время в служебных полях — Unix-секунды (INT), чтобы SQL хранилищ был переносим (тесты на SQLite).

-- Реестр GUID ↔ локальный ID (#13). STATE: active | deleted (надгробие, HLC_DELETED — метка удаления;
-- HLC_RESTORED — метка последнего восстановления, ADR-011). UF-полей модуль не создаёт (ADR-004).
CREATE TABLE IF NOT EXISTS b_tasksync_guid (
    ID INT UNSIGNED NOT NULL AUTO_INCREMENT,
    GUID BINARY(16) NOT NULL,
    ENTITY_TYPE VARCHAR(32) NOT NULL,
    LOCAL_ID BIGINT UNSIGNED NULL,
    ORIGIN_NODE VARCHAR(32) NOT NULL,
    STATE VARCHAR(16) NOT NULL DEFAULT 'active',
    HLC_DELETED VARCHAR(64) NULL,
    HLC_RESTORED VARCHAR(64) NULL,
    CREATED_AT DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UPDATED_AT DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (ID),
    UNIQUE KEY ux_tasksync_guid (GUID),
    UNIQUE KEY ux_tasksync_guid_local (ENTITY_TYPE, LOCAL_ID)
);

-- Слияние дублей: старый GUID → основной (#13, ARCH.md 3.1)
CREATE TABLE IF NOT EXISTS b_tasksync_guid_alias (
    ALIAS_GUID BINARY(16) NOT NULL,
    GUID BINARY(16) NOT NULL,
    CREATED_AT INT UNSIGNED NOT NULL,
    PRIMARY KEY (ALIAS_GUID)
);

-- Состояние синхронизации сущности: версии и хеш последнего синхронизированного снимка (эхо по хешу, #17)
CREATE TABLE IF NOT EXISTS b_tasksync_state (
    GUID BINARY(16) NOT NULL,
    LOCAL_VERSION BIGINT UNSIGNED NOT NULL DEFAULT 0,
    PEER_VERSION_SEEN BIGINT UNSIGNED NOT NULL DEFAULT 0,
    LAST_SYNCED_HASH CHAR(64) NULL,
    UPDATED_AT INT UNSIGNED NOT NULL,
    PRIMARY KEY (GUID)
);

-- Пополевые метки для LWW (#18). BASE_HLC — метка версии, которую заменила локальная правка:
-- входящее значение с меткой не новее BASE_HLC устарело, это не конфликт
CREATE TABLE IF NOT EXISTS b_tasksync_field_state (
    GUID BINARY(16) NOT NULL,
    FIELD VARCHAR(64) NOT NULL,
    VALUE_HASH CHAR(64) NOT NULL,
    HLC VARCHAR(64) NOT NULL,
    NODE VARCHAR(32) NOT NULL,
    BASE_HLC VARCHAR(64) NULL,
    PRIMARY KEY (GUID, FIELD)
);

-- Исходящая очередь (#15). SEQ назначается при «заморозке» конверта, без дыр (курсор out_seq).
-- STATUS: pending | sending | sent | failed | parked | dead. GAP_STATE: pending | sent — служебный конверт gap
-- для seq, который получатель так и не получит (dead или отказ пачки), ADR-012.
CREATE TABLE IF NOT EXISTS b_tasksync_outbox (
    ID BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    SEQ BIGINT UNSIGNED NULL,
    EVENT_ID CHAR(36) NULL,
    OP_KEY CHAR(64) NULL,
    ENTITY_TYPE VARCHAR(32) NOT NULL,
    GUID BINARY(16) NOT NULL,
    OP VARCHAR(8) NOT NULL,
    PAYLOAD MEDIUMTEXT NULL,
    STATUS VARCHAR(16) NOT NULL,
    ATTEMPTS INT UNSIGNED NOT NULL DEFAULT 0,
    NEXT_ATTEMPT_AT INT UNSIGNED NOT NULL DEFAULT 0,
    LAST_ERROR TEXT NULL,
    GAP_EVENT_ID CHAR(36) NULL,
    GAP_STATE VARCHAR(8) NULL,
    ACTOR_ID INT UNSIGNED NULL,
    WAITING_SINCE INT UNSIGNED NULL,
    CREATED_AT INT UNSIGNED NOT NULL,
    UPDATED_AT INT UNSIGNED NOT NULL,
    PRIMARY KEY (ID),
    UNIQUE KEY ux_tasksync_outbox_seq (SEQ),
    UNIQUE KEY ux_tasksync_outbox_event (EVENT_ID),
    KEY ix_tasksync_outbox_status (STATUS, NEXT_ATTEMPT_AT),
    KEY ix_tasksync_outbox_guid (GUID)
);

-- Входящий журнал (#15, #17). STATUS: applied | skipped | conflict | failed | parked
CREATE TABLE IF NOT EXISTS b_tasksync_inbox (
    ID BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    EVENT_ID CHAR(36) NOT NULL,
    OP_KEY CHAR(64) NOT NULL,
    ORIGIN_NODE VARCHAR(32) NOT NULL,
    SEQ BIGINT UNSIGNED NOT NULL,
    ENTITY_TYPE VARCHAR(32) NOT NULL,
    GUID BINARY(16) NOT NULL,
    STATUS VARCHAR(16) NOT NULL,
    WAITING_FOR TEXT NULL,
    RESULT TEXT NULL,
    RECEIVED_AT INT UNSIGNED NOT NULL,
    PARKED_SINCE INT UNSIGNED NULL,
    REQUESTED_AT INT UNSIGNED NULL,
    PRIMARY KEY (ID),
    UNIQUE KEY ux_tasksync_inbox_event (EVENT_ID),
    KEY ix_tasksync_inbox_opkey (OP_KEY),
    KEY ix_tasksync_inbox_seq (ORIGIN_NODE, SEQ),
    KEY ix_tasksync_inbox_received (RECEIVED_AT)
);

-- Журнал конфликтов: проигравшее значение (#18)
CREATE TABLE IF NOT EXISTS b_tasksync_conflict_log (
    ID BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    GUID BINARY(16) NOT NULL,
    ENTITY_TYPE VARCHAR(32) NOT NULL,
    FIELD VARCHAR(64) NOT NULL,
    RULE_CODE VARCHAR(32) NOT NULL,
    WINNER_HLC VARCHAR(64) NOT NULL,
    LOSER_HLC VARCHAR(64) NOT NULL,
    LOSER_VALUE MEDIUMTEXT NULL,
    CREATED_AT INT UNSIGNED NOT NULL,
    PRIMARY KEY (ID),
    KEY ix_tasksync_conflict_guid (GUID)
);

-- Одноразовые nonce подписанных запросов, хранятся 10 мин (#16)
CREATE TABLE IF NOT EXISTS b_tasksync_nonce (
    KEY_ID VARCHAR(32) NOT NULL,
    NONCE VARCHAR(64) NOT NULL,
    SEEN_AT INT UNSIGNED NOT NULL,
    PRIMARY KEY (KEY_ID, NONCE),
    KEY ix_tasksync_nonce_seen (SEEN_AT)
);

-- Курсоры: out_seq, applied_seq:<узел>, peer_acked_seq:<узел>, restore_epoch (ARCH.md 3.13.2)
CREATE TABLE IF NOT EXISTS b_tasksync_cursor (
    NAME VARCHAR(64) NOT NULL,
    VALUE BIGINT NOT NULL,
    PRIMARY KEY (NAME)
);

-- Сигналы для администратора до админки этапа 7 (ADR-012, ADR-013, ADR-014)
CREATE TABLE IF NOT EXISTS b_tasksync_signal (
    ID BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    CODE VARCHAR(32) NOT NULL,
    LEVEL VARCHAR(8) NOT NULL DEFAULT 'warn',
    MESSAGE TEXT NOT NULL,
    CREATED_AT INT UNSIGNED NOT NULL,
    PRIMARY KEY (ID),
    KEY ix_tasksync_signal_code (CODE, CREATED_AT)
);

-- Список «грязных» GUID, уровень 1 восстановления (ARCH.md 3.13.3, ADR-012)
CREATE TABLE IF NOT EXISTS b_tasksync_dirty (
    GUID BINARY(16) NOT NULL,
    ENTITY_TYPE VARCHAR(32) NOT NULL,
    REASON VARCHAR(16) NOT NULL,
    SINCE INT UNSIGNED NOT NULL,
    UPDATED_AT INT UNSIGNED NOT NULL,
    PRIMARY KEY (GUID)
);

-- Состояние элементов полей-множеств (соисполнители, наблюдатели, теги): слияние по «добавить» и «убрать»,
-- у каждого элемента своя метка HLC; PRESENT=0 — элемент убран (надгробие элемента), ARCH.md 3.3, ADR-015
CREATE TABLE IF NOT EXISTS b_tasksync_set_state (
    GUID BINARY(16) NOT NULL,
    FIELD VARCHAR(64) NOT NULL,
    ELEM_HASH CHAR(64) NOT NULL,
    ELEM TEXT NOT NULL,
    PRESENT TINYINT NOT NULL,
    HLC VARCHAR(64) NOT NULL,
    BASE_HLC VARCHAR(64) NULL,
    PRIMARY KEY (GUID, FIELD, ELEM_HASH)
);

-- Владелец дочерней сущности (пункт чек-листа, сообщение, файл → задача): сверка удалений без событий (ADR-001)
CREATE TABLE IF NOT EXISTS b_tasksync_owner (
    ENTITY_TYPE VARCHAR(32) NOT NULL,
    LOCAL_ID BIGINT UNSIGNED NOT NULL,
    OWNER_ID BIGINT UNSIGNED NOT NULL,
    PRIMARY KEY (ENTITY_TYPE, LOCAL_ID),
    KEY ix_tasksync_owner (ENTITY_TYPE, OWNER_ID)
);

-- Происхождение файлов (ADR-032): ключ линии — корневой b_file (b_file_duplicate.ORIGINAL_ID или свой FILE_ID)
-- версий файла Диска. Копия Диска (File::copyTo → CFile::CloneFile → AddDuplicate) делит ключ с исходником,
-- поэтому получает его GUID; запись переживает физическое удаление исходника.
CREATE TABLE IF NOT EXISTS b_tasksync_file_lineage (
    LINEAGE_KEY BIGINT UNSIGNED NOT NULL,
    GUID BINARY(16) NOT NULL,
    CREATED_AT INT UNSIGNED NOT NULL,
    PRIMARY KEY (LINEAGE_KEY, GUID),
    KEY ix_tasksync_file_lineage_guid (GUID)
);

-- Очередь скачивания содержимого файлов (ADR-022): конверт файла применяется без содержимого, скачивание —
-- после коммита воркером получателя (поток во временный файл, sha256, затем вложение). Один GUID — одна строка;
-- LOCAL_ID задан — новая версия содержимого уже известного файла. pending → (готово: строка удаляется) | dead.
CREATE TABLE IF NOT EXISTS b_tasksync_file_job (
    ID BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    GUID BINARY(16) NOT NULL,
    LOCAL_ID INT UNSIGNED NULL,
    FIELDS TEXT NOT NULL,
    STATUS VARCHAR(16) NOT NULL,
    ATTEMPTS INT UNSIGNED NOT NULL DEFAULT 0,
    NEXT_AT INT UNSIGNED NOT NULL DEFAULT 0,
    LAST_ERROR TEXT NULL,
    CREATED_AT INT UNSIGNED NOT NULL,
    UPDATED_AT INT UNSIGNED NOT NULL,
    PRIMARY KEY (ID),
    UNIQUE KEY ux_tasksync_file_job_guid (GUID),
    KEY ix_tasksync_file_job_due (STATUS, NEXT_AT)
);

-- Первичная выгрузка (#26–#27, ADR-024). Чекпоинты фаз: простановка GUID (stamp), выгрузка (export),
-- сопоставление (match) — по типам сущностей; LAST_ID — последний обработанный локальный ID (stamp).
CREATE TABLE IF NOT EXISTS b_tasksync_stamp_progress (
    PHASE VARCHAR(16) NOT NULL,
    ENTITY_TYPE VARCHAR(32) NOT NULL,
    LAST_ID BIGINT UNSIGNED NOT NULL DEFAULT 0,
    DONE TINYINT NOT NULL DEFAULT 0,
    UPDATED_AT INT UNSIGNED NOT NULL,
    PRIMARY KEY (PHASE, ENTITY_TYPE)
);

-- Неоднозначные пары первичной выгрузки (ARCH 3.12.6): элемент стенда 1 (PEER_GUID) и несколько кандидатов
-- этого стенда (CANDIDATES — локальные ID). Пока STATUS=open, кандидаты не получают GUID и не отправляются.
-- Решение администратора (link — DECISION_LOCAL_ID; distinct; defer) хранится тут же и повторяется прогонами.
CREATE TABLE IF NOT EXISTS b_tasksync_match_candidate (
    ID BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    ENTITY_TYPE VARCHAR(32) NOT NULL,
    PEER_GUID BINARY(16) NOT NULL,
    CANDIDATES TEXT NOT NULL,
    REASON VARCHAR(255) NOT NULL,
    STATUS VARCHAR(16) NOT NULL,
    DECISION_LOCAL_ID BIGINT UNSIGNED NULL,
    CREATED_AT INT UNSIGNED NOT NULL,
    UPDATED_AT INT UNSIGNED NOT NULL,
    PRIMARY KEY (ID),
    UNIQUE KEY ux_tasksync_match_peer (ENTITY_TYPE, PEER_GUID),
    KEY ix_tasksync_match_status (STATUS)
);

-- Прогоны первичной выгрузки: фаза (stamp, export, match, baseline), dry-run, отчёт JSON (счётчики, аномалии)
CREATE TABLE IF NOT EXISTS b_tasksync_initial_run (
    ID BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    PHASE VARCHAR(16) NOT NULL,
    DRY_RUN TINYINT NOT NULL DEFAULT 0,
    REPORT MEDIUMTEXT NOT NULL,
    STARTED_AT INT UNSIGNED NOT NULL,
    FINISHED_AT INT UNSIGNED NOT NULL,
    PRIMARY KEY (ID),
    KEY ix_tasksync_initial_run_phase (PHASE, ID)
);

-- Прогоны сверки и пересинхронизации (#30, ARCH 3.13.7 п. 4): вид (reconcile, resync), dry-run, итог, число
-- расхождений, отчёт JSON (по типам), длительность; журнал для админки
CREATE TABLE IF NOT EXISTS b_tasksync_run (
    ID BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    KIND VARCHAR(16) NOT NULL,
    TRIGGERED_BY VARCHAR(16) NOT NULL,
    DRY_RUN TINYINT NOT NULL DEFAULT 0,
    STATUS VARCHAR(16) NOT NULL,
    DIFFER INT UNSIGNED NOT NULL DEFAULT 0,
    REPORT MEDIUMTEXT NULL,
    ERROR TEXT NULL,
    STARTED_AT INT UNSIGNED NOT NULL,
    FINISHED_AT INT UNSIGNED NULL,
    PRIMARY KEY (ID),
    KEY ix_tasksync_run_kind (KIND, ID)
);

-- Набор напоминаний пользователя в задаче (ADR-034): у ядра нет ID набора — локальный ID сущности reminder;
-- HASH — отпечаток последнего виденного набора (правка и удаление напоминаний событий не дают, ReminderWatch)
CREATE TABLE IF NOT EXISTS b_tasksync_reminder_set (
    ID BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    TASK_ID INT UNSIGNED NOT NULL,
    USER_ID INT UNSIGNED NOT NULL,
    HASH CHAR(40) NULL,
    PRIMARY KEY (ID),
    UNIQUE KEY ux_tasksync_reminder_set (TASK_ID, USER_ID)
);
