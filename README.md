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

## Подключение модуля к порталу

- Стенды `stands/`: каталог модуля уже смонтирован в `/opt/www/local/modules/dsefremov.tasksync` каждого портала
  (только чтение), правки в репозитории видны сразу. Установка: «Marketplace → Установленные решения →
  Синхронизация задач между порталами → Установить» или `stands/module.sh <стенд> install`.
- Другой портал: скопировать (или `ln -s`) `local/modules/dsefremov.tasksync` в `<DOCUMENT_ROOT>/local/modules/`,
  затем установить штатно там же.
- Секреты (адрес второго стенда, ключи HMAC, IP пира) — в `/bitrix/.settings_extra.php` портала по образцу
  `.settings_extra.php.example` (или в env `TASKSYNC_*`). В git, БД-настройках модуля и логах их нет.
  На стендах файл пишет `stands/pair.sh`, секрет лежит вне репозитория.
- Воркер: `php -f <DOCUMENT_ROOT>/local/modules/dsefremov.tasksync/cli/worker.php -- --loop=50` из cron раз в минуту
  (на стендах — `stands/cron.sh`); дополнительно установщик ставит агент модуля с тем же замком.
- **NTP обязателен на обоих серверах** (ARCH.md 3.3): правки разрешаются по гибридным часам; расхождение
  больше 5 с — сигнал, события «из будущего» больше чем на 10 мин отклоняются.

## Ядро синхронизации (этап 2, #13–#19)

| Часть | Где | Что делает |
|---|---|---|
| Реестр GUID, состояние | `lib/Registry`, `lib/State`, таблицы `b_tasksync_guid`, `_guid_alias`, `_state`, `_field_state` | GUID ↔ (тип, локальный ID), надгробия, пополевые метки (ADR-004: без UF) |
| Конверт, capabilities | `lib/Envelope` | `tasksync.envelope/1`, `op_key`, проверка и понятные ошибки, текущая и предыдущая схема |
| Очередь | `lib/Queue`, `b_tasksync_outbox`, `_inbox`, `_cursor` | seq без дыр, сжатие, повторы 30 с·2ⁿ ±20 % до 1 ч, dead после 15, водяные знаки |
| Транспорт | `lib/Transport`, `lib/Bitrix/Controller/Api.php` | HMAC, ±300 с, nonce, два ключа, список IP, HTTPS, 401/403 без деталей |
| Конфликты | `lib/Clock`, `lib/Conflict`, `b_tasksync_conflict_log` | HLC, пополевой LWW, ничья → стенд 1, удаление побеждает, журнал проигравших |
| Подавление эха | `lib/Sync/SyncContext.php`, `ChangeRecorder` | флаг при применении + хеш состояния, дедупликация по `event_id`/`op_key` |
| Обработчики | `lib/Entity`, событие `OnTaskSyncCollectHandlers` | интерфейс сущности, реестр типов, заглушка `stub_note` |
| Воркер и приём | `lib/Sync/Worker.php`, `Receiver.php`, `Hello.php`, `cli/worker.php` | отправка пачками, разбор итогов, hello раз в минуту |

Проверка на двух стендах: `stands/e2e-stub.sh` (журнал сценариев), `stands/transport-check.sh` (отказы транспорта).

## Проверки локально

```bash
bin/check-docker.sh          # одной командой в контейнере PHP 8.4.28: composer validate, php -l, php-cs-fixer, PHPStan, PHPUnit
composer install && composer check   # то же при PHP 8.4 + composer на хосте
```

CI (`.github/workflows/ci.yml`) запускает те же шаги только на `pull_request` в `develop`/`main` — без push,
`workflow_dispatch` и расписания. Секретов стендов в CI нет.

## Ветки

`main` ← `develop` ← `feature/*`. PR из feature-веток в `develop`; `develop` → `main` делает владелец репозитория.
