# synch_bitrix
Модуль для синхронизации данных сущностей Битрикс24 между 2-мя стендами, каждый Битрикс24 на своем сервере.

Модуль `dsefremov.tasksync` (ARCH.md v0.2: свой модуль на событиях tasks/im + outbox + подписанный push + ночная сверка).
Ядро Битрикс в репозиторий не входит: здесь только модуль, тесты, CI и скрипты стендов.

## Структура

```
local/modules/dsefremov.tasksync/   модуль: include.php, install/ (установщик, version.php, SQL), lib/, lang/, options.php
tests/Unit/, tests/Support/         unit-тесты без живого Битрикс (SQLite по тому же install.sql, два стенда в памяти)
docs/decisions.md                   архитектурные решения (ADR): прототипы и ядро
docs/handlers.md                    как добавить синхронизируемую сущность (обработчик + событие модуля)
prototypes/                         прототипы этапа 1 на стендах (#5–#12), итоги — prototypes/README.md
stands/                             два стенда env-docker для разработки и тестов — см. stands/README.md
.settings_extra.php.example         пример секретов модуля (настоящий /bitrix/.settings_extra.php — не в git)
.github/workflows/ci.yml            CI: только pull_request в develop/main
```

## Требования

- Битрикс24 «коробка», главный модуль 26.100.0 или новее; модули `tasks`, `im`, `disk`, `socialnetwork`, `pull`.
- **Push-сервер портала настроен и включён — обязательно.** Без него `im` отключает файлы в чатах
  (`CIMDisk::Enabled` проверяет `CPullOptions::GetNginxStatus`), и вложения комментариев задач не синхронизируются.
  Страница настроек модуля показывает ошибку «Push-сервер не настроен» с причиной; установщик в этом случае не
  блокирует установку, но оставляет уведомление в админке. На стендах push-сервер включает `stands/pull.sh`.
- NTP на обоих серверах (см. ниже), PHP 8.4, cron от пользователя веб-сервера для воркера.
- Пакет установки — только каталог `local/modules/dsefremov.tasksync` (`bin/package.sh` собирает
  `.last_version.tar.gz` из коммита); `prototypes/`, `stands/`, `tests/` в него не входят.

## Подключение модуля к порталу

- Стенды `stands/`: каталог модуля уже смонтирован в `/opt/www/local/modules/dsefremov.tasksync` каждого портала
  (только чтение), правки в репозитории видны сразу. Установка: «Marketplace → Установленные решения →
  Синхронизация задач между порталами → Установить» или `stands/module.sh <стенд> install`.
- Другой портал: скопировать (или `ln -s`) `local/modules/dsefremov.tasksync` в `<DOCUMENT_ROOT>/local/modules/`,
  затем установить штатно там же.
- Секреты (адрес второго стенда, ключи HMAC, IP пира) — в `/bitrix/.settings_extra.php` портала по образцу
  `.settings_extra.php.example` (или в env `TASKSYNC_*`). В git, БД-настройках модуля и логах их нет.
  На стендах файл пишет `stands/pair.sh`, секрет лежит вне репозитория.
- Воркер (ADR-014): основной путь — отдельная задача cron раз в минуту от пользователя веб-сервера:

  ```cron
  * * * * * php -f /home/bitrix/www/local/modules/dsefremov.tasksync/cli/worker.php -- --loop=50 >> /var/log/tasksync-worker.log 2>&1
  ```

  Путь — `<DOCUMENT_ROOT>/local/modules/…`, на стендах задачу ставит `stands/cron.sh`. Параллельные запуски
  исключает `GET_LOCK('tasksync_worker')`: второй экземпляр сразу выходит с кодом 2. Установщик ставит ещё
  агент модуля — запасной путь с тем же замком; он работает, только если cron-воркер молчит дольше 2 минут.
- Агенты портала на cron (нужны только запасному агенту и самому порталу), штатный рецепт:
  1. в `/bitrix/php_interface/dbconn.php`: `define('BX_CRONTAB_SUPPORT', true);`
  2. опции `main`: `agents_use_crontab = N`, `check_agents = N` — агенты больше не запускаются на хитах;
  3. crontab: `* * * * * php -f <DOCUMENT_ROOT>/bitrix/modules/main/tools/cron_events.php`.

  На стендах (main 26.150) агенты из `cron_events.php` при таком режиме не выполнялись (причина не
  выяснялась, ADR-014), поэтому модуль от агентов не зависит.
- Пульс воркера: каждый прогон отмечает время; нет пульса дольше 5 минут — сигнал `worker_heartbeat_missing`
  в `b_tasksync_signal` и журнал портала (проверяется на каждый подписанный запрос пира и агентом).
  Все сигналы (часы, пульс, gap, dead, `primary_node`) до админки этапа 7 — в `b_tasksync_signal`.
- `primary_node` обязан совпадать на обоих стендах (ADR-013): иначе синхронизация не начнётся.
- **NTP обязателен на обоих серверах** (ARCH.md 3.3): правки разрешаются по гибридным часам; расхождение
  больше 5 с — сигнал, события «из будущего» больше чем на 10 мин отклоняются.

## Ядро синхронизации (этап 2, #13–#19)

| Часть | Где | Что делает |
|---|---|---|
| Реестр GUID, состояние | `lib/Registry`, `lib/State`, таблицы `b_tasksync_guid`, `_guid_alias`, `_state`, `_field_state` | GUID ↔ (тип, локальный ID), надгробия и метки восстановления, пополевые метки; GUID только в реестре, установщик UF не создаёт (#13, ADR-004) |
| Конверт, capabilities | `lib/Envelope` | `tasksync.envelope/1` (+`seq`, `hlc`, ADR-010), операции upsert/delete/restore/gap, `op_key`, понятные ошибки, текущая и предыдущая схема, `primary_node` |
| Очередь | `lib/Queue`, `b_tasksync_outbox`, `_inbox`, `_cursor`, `_dirty` | seq без дыр, сжатие, повторы 30 с·2ⁿ ±20 % до 1 ч, dead после 15, gap вместо пробела (ADR-012), водяные знаки, список «грязных» GUID |
| Транспорт | `lib/Transport`, `lib/Sync/Endpoint.php`, `lib/Bitrix/Controller/Api.php` | одна процедура проверки на все действия; HMAC, ±300 с, nonce, два ключа, список IP, HTTPS, 401/403 без деталей |
| Конфликты | `lib/Clock`, `lib/Conflict`, `b_tasksync_conflict_log` | HLC, пополевой LWW, ничья → стенд 1, удаление побеждает параллельную правку, restore по метке (ADR-011), журнал проигравших |
| Подавление эха | `lib/Sync/SyncContext.php`, `ChangeRecorder` | флаг при применении + хеш состояния, дедупликация по `event_id`/`op_key` |
| Обработчики | `lib/Entity`, событие `OnTaskSyncCollectHandlers` | интерфейс сущности, реестр типов, заглушка `stub_note` |
| Воркер и приём | `lib/Sync/Worker.php`, `Receiver.php`, `Hello.php`, `Heartbeat.php`, `cli/worker.php` | отправка пачками, разбор итогов, hello раз в минуту с проверкой `primary_node`, пульс |
| Сигналы | `lib/Observe`, `b_tasksync_signal` | сигналы администратору до админки этапа 7 |

Проверка на двух стендах: `stands/e2e-stub.sh` (журнал сценариев), `stands/transport-check.sh` (отказы транспорта).

## Задачи, пользователи, группы (этап 3, #20–#22)

| Часть | Где | Что делает |
|---|---|---|
| Множества | `lib/Sync/SetMerge.php`, `b_tasksync_set_state` | соисполнители, наблюдатели, теги сливаются по «добавить»/«убрать» поэлементно (ARCH 3.3, ADR-015) |
| Пользователи | `lib/Entity/User`, `lib/Bitrix/Tasks/UserGatewayBitrix.php` | уходят как зависимости задач; на получателе XML_ID → email → логин, иначе автосоздание: та же активность, без письма, случайный пароль, корневой отдел (ADR-008); лимит `autocreate_user_limit` (100) — сигнал `autocreate_limit` |
| Группы | `lib/Entity/Group`, `GroupGatewayBitrix.php` | по названию, иначе создание с тем же GUID (владелец по GUID) |
| Задачи | `lib/Entity/Task`, `ClassicTaskGateway.php` (CTaskItem только здесь, за `TaskGateway`), `TaskEvents.php` | стандартные поля, ссылки только GUID (постановщик, ответственный, группа, родитель, соисполнители, наблюдатели), теги, скалярные UF_*, вложения `FILES`; зависимости уходят раньше задачи; удаление — в корзину, восстановление из корзины ловится ORM-событием `Task::OnAfterUpdate` (ADR-016; переход на V2 — замена шлюза) |
| Чек-листы | `lib/Entity/Checklist`, `ChecklistGatewayBitrix.php`, `ChecklistEvents.php`, `cli/reconcile.php` | пункты по GUID; события пункта — быстрый путь, удаления — сверкой по `ACTIVITY_DATE` и ночью (ADR-001, ADR-020) |
| Чат задачи | `lib/Entity/Chat`, `lib/Bitrix/Im` | сообщения с меткой `PARAMS[TASKSYNC_GUID]`, автор — сначала участник, исходная дата, правка и удаление; системные — нет (ADR-006/007, ADR-020) |
| Файлы | `lib/Entity/File`, `lib/Sync/FileDownloads.php`, `lib/Bitrix/Disk`, маршрут `file` эндпоинта | метаданные в конверте; содержимое — очередью `b_tasksync_file_job` после коммита приёма, потоком по подписанной ссылке с проверкой sha256; без дублей, лимит `max_file_size_mb` (ADR-021, ADR-022) |

Одна сущность с GUID на обоих стендах (admin) — псевдоним: канонический GUID стенда 1, перепривязки нет (ADR-017).
Изменения применяются от имени автора, иначе от `tech_user_id` (ADR-018). Зависимость, которую сейчас не создать
(лимит), — `waiting_dep` без расхода попыток, через 7 дней — dead + gap (ADR-019).
Опции: `enable_task_sync` (Y), `autocreate_user_limit` (100), `tech_user_id` (1), `max_file_size_mb` (100).
Проверка на стендах: `stands/e2e-tasks.sh`, `stands/e2e-entities.sh` (нужен push-сервер стенда: `stands/pull.sh`).

## Обновление модуля и миграции (этап 4, ADR-023)

- **Не переустанавливать** модуль ради обновления: переустановка стирает реестр GUID. Новая версия — выкладка
  файлов модуля и `php -f <DOCUMENT_ROOT>/local/modules/dsefremov.tasksync/cli/migrate.php` (`-- --status` —
  только показать номер схемы). Повтор ничего не меняет; воркер и агент догоняют схему сами.
- Целевая схема — `install/db/mysql/install.sql`, подписки — `lib/Install/Events.php`; номер схемы — курсор
  `schema_version` (0.1.x → 1, 0.2.0 → 2, 0.3.0 → 3, 0.4.0 → 4) = `install/version.php`. Любое изменение таблиц/событий —
  через них и, при необходимости, версионный шаг `Migrator` (без удаления и переименований).

## Первичная выгрузка (этап 4, #26–#27, ADR-025)

Порталы с данными до модуля. Все команды — `php -f <DOCUMENT_ROOT>/local/modules/dsefremov.tasksync/cli/initial.php -- <команда>`,
идемпотентны; `--json` — полный отчёт, `--out=<файл>` — отчёт в файл.

1. Оба стенда: `hold` (воркер не отправляет, изменения копятся).
2. Стенд 1: `stamp --dry-run` (план и аномалии, ничего не пишет), `stamp` (GUID только в реестре, пачки по 500
   с чекпоинтом; `--limit=N`, `--type=task,user`, `--restart`), `export`.
3. Стенд 2: `match --dry-run` (пары, неоднозначные, расхождения), `match`, `stamp`, `export`, `ready`.
4. Стенд 1: `baseline`; стенд 2: `baseline` — пауза снимается, дальше обычная синхронизация.
5. Неоднозначные пары (стенд 2): `candidates`; `resolve --type=task --guid=<GUID стенда 1> --decision=link --local=<ID>`
   (или `distinct`, `defer`). До решения кандидаты не получают GUID, а конверт стенда 1 ждёт в `waiting_dep`.

У связанной пары побеждает стенд 1, значения стенда 2 — в журнал конфликтов (`initial_primary_wins`).
`UF_SYNC_UID` модуль не пишет (ADR-004): если поле есть на портале, оно лишь сверяется в отчёте `stamp`.
Страница администратора для решений по парам — позже, пока CLI. Проверка: `stands/e2e-initial.sh`, `stands/e2e-migrate.sh`.

## Догонка и пересинхронизация (этап 5, #28–#29, ADR-027, ADR-028)

- **Уровень 0** — стенд недоступен: записи ждут в outbox, повторы 30 с·2ⁿ, после возврата уходят сами.
- **Уровень 1** — outbox сверх срока или лимита (опции `outbox_retention_days` 14, `outbox_max_rows` 100000,
  `outbox_max_mb` 500; предупреждение `outbox_near_limit` при 80 %): старейшие записи урезаются (`outbox_overflow`),
  GUID — в список «грязных»; когда пир снова на связи, текущее состояние догружается автоматически. Получатель,
  ждущий зависимость дольше 10 минут, сам просит её у отправителя (`dependency_requested`).
- **Dead letter** — `php -f <DOCUMENT_ROOT>/local/modules/dsefremov.tasksync/cli/deadletter.php -- <команда>`:
  `list [--type=task] [--status=dead|failed|closed] [--json]`, `retry --id=N` (текущее состояние новой записью),
  `retry-all [--type=…]`, `close --id=N --comment="…"`. Автоматического повтора нет; кнопки админки — этап 6.
- **Уровень 2** — стенд восстановлен из бэкапа или снимка ВМ (сигналы `restore_detected`, `restore_epoch`,
  `resync_required`): живая отправка пары стоит, hello идёт. На **стенде 1**:
  `php -f <DOCUMENT_ROOT>/local/modules/dsefremov.tasksync/cli/resync.php -- plan` (dry-run: что разошлось, по типам;
  ничего не меняет), затем `apply` (не позже часа после plan, иначе `--force`). `status` — эпоха, флаг, водяные знаки;
  `epoch --reset` — ручной сброс эпохи (стенд восстановлен, а сам этого не увидел).
- Метка эпохи — файл вне БД, по умолчанию `upload/dsefremov.tasksync/epoch.json`. **Путь должен быть вне бэкапа БД
  и вне бэкапа файлов сайта** (опция `epoch_marker_path`, есть на странице опций модуля), например
  `/var/lib/tasksync/epoch.json` с правами записи для пользователя PHP. Иначе восстановление «БД + файлы» вернёт и метку,
  и стенд сам откат не увидит (останется обнаружение пиром по счётчикам). Пока путь под DOCUMENT_ROOT,
  `cli/resync.php status` и страница опций показывают предупреждение.

Проверка на стендах: `stands/e2e-catchup.sh`.

## Ограничения v1

- **Перенос пункта чек-листа в другой чек-лист (смена родителя) не синхронизируется.** Сверка на стенде-источнике
  и получатель пишут сигнал `checklist_parent_changed` (один раз на расхождение) с пунктом и задачей; на втором
  стенде пункт остаётся у прежнего родителя, остальные поля пункта синхронизируются. Перенесите пункт вручную.
- Пункт чек-листа удаляется без события портала: удаление доезжает со сверкой по `ACTIVITY_DATE` или ночью (ADR-001).
- Файл больше `max_file_size_mb` не переносится: сигнал `file_too_large`, задача приходит без него, сообщение чата — с пометкой «[вложение не синхронизировано: имя, причина]» и сигналом `chat_attachment_missing` (ADR-021, ADR-024).
- Удаление файла с Диска не синхронизируется — только открепление от задачи (ARCH 3.7).
- Одна сущность с разными GUID на стендах при 0 или нескольких кандидатах сопоставления — ручное разрешение
  (`match_ambiguous`, `guid_collision`, ADR-017).
- Неоднозначные пары первичной выгрузки (несколько кандидатов сопоставления) пока решаются только через CLI:
  `cli/initial.php candidates` и `cli/initial.php resolve --guid=… --decision=link|distinct|defer` (ADR-025);
  страница администратора для решений (ARCH 3.12.6) — в бэклоге.
- Dead letter и полная пересинхронизация — пока через CLI (`cli/deadletter.php`, `cli/resync.php`); кнопки админки — этап 6.
- Полную пересинхронизацию запускает только стенд 1; сводные хэши корзин считаются по запросу, а не в каждом hello (ADR-028).

## Проверки локально

```bash
bin/check-docker.sh          # одной командой в контейнере PHP 8.4.28: composer validate, php -l, php-cs-fixer, PHPStan, PHPUnit
composer install && composer check   # то же при PHP 8.4 + composer на хосте
```

CI (`.github/workflows/ci.yml`) запускает те же шаги только на `pull_request` в `develop`/`main` — без push,
`workflow_dispatch` и расписания. Секретов стендов в CI нет.

## Ветки

`main` ← `develop` ← `feature/*`. PR из feature-веток в `develop`; `develop` → `main` делает владелец репозитория.
