# synch_bitrix
Модуль для синхронизации данных сущностей Битрикс24 между 2-мя стендами, каждый Битрикс24 на своем сервере.

Модуль `dsefremov.tasksync` (ARCH.md v0.2: свой модуль на событиях tasks/im + outbox + подписанный push + ночная сверка).
Ядро Битрикс в репозиторий не входит: здесь только модуль, тесты, CI и скрипты стендов.

## Структура

```
local/modules/dsefremov.tasksync/   модуль: include.php, install/ (установщик, version.php, SQL), lib/, lang/, options.php
tests/Unit/                         unit-тесты без живого Битрикс
docs/decisions.md                   архитектурные решения (ADR) по итогам прототипов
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
- Секреты (адрес второго стенда, общий ключ HMAC) — в `/bitrix/.settings_extra.php` портала по образцу
  `.settings_extra.php.example`. В git, БД-настройках модуля и логах их нет.

## Проверки локально

```bash
bin/check-docker.sh          # одной командой в контейнере PHP 8.4.28: composer validate, php -l, php-cs-fixer, PHPStan, PHPUnit
composer install && composer check   # то же при PHP 8.4 + composer на хосте
```

CI (`.github/workflows/ci.yml`) запускает те же шаги только на `pull_request` в `develop`/`main` — без push,
`workflow_dispatch` и расписания. Секретов стендов в CI нет.

## Ветки

`main` ← `develop` ← `feature/*`. PR из feature-веток в `develop`; `develop` → `main` делает владелец репозитория.
