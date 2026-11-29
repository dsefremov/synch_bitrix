# Два стенда Битрикс24 для разработки и тестов (issue #2)

Два независимых портала «1С-Битрикс24: Корпоративный портал» (пробная версия) на одной машине,
каждый — отдельная копия официального [bitrix-tools/env-docker](https://github.com/bitrix-tools/env-docker)
(коммит `95e6f9b` от 27.11.2026, ARCH.md раздел 6).

Каталоги стендов, пароли, БД и файлы порталов лежат **вне репозитория**: `${STANDS_DIR:-/workspace/b24-stands}/<стенд>`.
Пароли генерируются случайно и хранятся только там (`.env_mysql`, `.env_push`, `.bxdb`, `.bx-admin-password`, права 600).

## Схема

| | b24a (стенд 1, главный для первичной выгрузки) | b24b (стенд 2) |
|---|---|---|
| HTTP / HTTPS с хоста | `http://<IP хоста>:8588/`, `https://<IP хоста>:8589/` | `http://<IP хоста>:8688/`, `https://<IP хоста>:8689/` |
| Адрес для второго стенда | `https://b24a.test/` (сеть `b24sync`) | `https://b24b.test/` (сеть `b24sync`) |
| Compose-проект / контейнеры | `b24a` / `b24a_*` | `b24b` / `b24b_*` |
| Внутренняя сеть | `10.10.10.0/24`, мост `br-b24a` | `10.10.11.0/24`, мост `br-b24b` |

```
 браузер ──8588/8589──► b24a_nginx ─┐                 ┌─ b24b_nginx ◄──8688/8689── браузер
                                    │   сеть b24sync  │
 b24a_php/cron ──https://b24b.test──┼────────────────►│  (алиас b24b.test → b24b_nginx:443)
                                    │◄────────────────┼── https://b24a.test── b24b_php/cron
```

README env-docker просит не использовать `localhost`/`127.0.0.1`: `server_name` порталов — `b24a.test`/`b24b.test`,
стенды ходят друг к другу только по этим именам. HTTPS — самоподписанные CA из контейнера `ssl` каждого стенда;
обе цепочки CA добавлены в `openssl.cafile`/`curl.cainfo` php обоих стендов (`stands/trust.sh`), проверка сертификата включена.

Отличия от исходного env-docker (`stands/patch_compose.py`): уникальные `container_name`, подсеть и порты;
PHP 8.4.28 и конфиги `php84`; Percona Server 8.4.11 вместо 8.0 по умолчанию; `innodb_buffer_pool_size=384M`
(два стенда на одной машине); выключены `lego` (порт 80 хоста, публичного домена нет), `postgres` и `sphinx`;
nginx ходит в свой php по имени контейнера (`<стенд>_php:9000`), т.к. в общей сети имя `php` неоднозначно;
модуль из репозитория смонтирован в `/opt/www/local/modules/dsefremov.tasksync` (только чтение).

## Версии (фактические, 29.11.2026)

| Компонент | b24a и b24b | ARCH.md 6 |
|---|---|---|
| PHP | 8.4.28 (`quay.io/bitrix24/php:8.4.28-fpm-v1-alpine`) | 8.4.28 ✔ |
| БД | Percona Server 8.4.11-11 | 8.4.11 ✔ |
| nginx / Redis / push | 1.30.8 / 8.2.11 / 3.3 | как в env-docker ✔ |
| main | 26.1100.0 (до 29.11 — 26.150.0) | ≥ 26.1100.0 ✔ |
| tasks | 26.1100.0 (было 25.950.0) | ≥ 26.1100.0 ✔ |
| rest | 26.1300.0 (было 26.0.0) | ≥ 26.1300.0 ✔ |
| im | 26.1500.0 (было 26.100.200) | ≥ 26.1500.0 ✔ |
| socialnetwork | 26.500.0 (было 25.475.200) | ≥ 26.500.0 ✔ |
| intranet | 26.2300.0 (было 26.0.25) | ≥ 26.2300.0 ✔ |
| forum | 26.200.0 (было 26.0.0) | ≥ 26.200.0 ✔ |
| disk / recyclebin / pull / ui | 26.1800.0 / 26.0.0 / 26.200.0 / 26.794.0 | записать ✔ |

Дистрибутив `portal/bitrix24_encode.tar.gz` собран в феврале–марте 2026. 29.11.2026 (этап 6) на оба стенда прописан
пробный лицензионный ключ (файл вне репозитория, в `bitrix/license_key.php` стенда; в git, логах и на снимках его нет),
затем «Обновление платформы» → «Установить рекомендуемые обновления» до «Рекомендуемые обновления: нет»: версии выше —
ровно минимумы ARCH. Продукт не регистрировался («Зарегистрировать продукт» не нажимали), опциональные языковые
обновления не ставились. Перед обновлением — бэкап БД и тома www обоих стендов (вне репозитория). Сервер обновлений
дважды обрывал проход (timeout, 404 на одном пакете) — повтор продолжает с места остановки.

Автообновления выключены (`update_autocheck` пусто). Агенты портала выполняются только из контейнера cron
(`stands/configure.sh` + `stands/cron.sh`, штатный рецепт «все агенты на cron»):
- опции `main`: `check_agents = N`, `agents_use_crontab = N` — на хитах агенты не выполняются;
- `dbconn.php`: `if (!(defined("CHK_EVENT") && CHK_EVENT === true)) define("BX_CRONTAB_SUPPORT", true);`;
- `/bitrix/php_interface/cron_events.php` (`CHK_EVENT`, `CAgent::CheckAgents()`, затем почтовые события) раз в
  минуту — `/etc/periodic/1min/bitrix-agents` в контейнере cron, вывод в `/tmp/bitrix-agents.log`.

Штатный `bitrix/modules/main/tools/cron_events.php` из env-docker агенты не выполняет: на main 26.x
`CAgent::CheckAgents` — фоновое задание `Application`, оно ставится только при `check_agents = Y`. До 29.11.2026
агенты на стендах так и не выполнялись (последний LAST_EXEC — 29.11 04:00 МСК). Модуль от агентов не зависит:
воркер, ревизии чек-листов (`ChecklistRevisionWatch`, ADR-031) и сверка идут из `cli/worker.php` и
`cli/reconcile.php`; агент модуля — запасной путь, когда cron-воркер молчит дольше 2 минут.
Сценарии e2e на время прогона снимают из cron и воркер, и агенты (`bitrix-agents`): иначе запасной агент модуля
через 2 минуты без cron-воркера сам гонит воркер посреди сценария; по выходу `cron.sh` возвращает всё.

## Пробные лицензии

| Стенд | Установлен | Пробный период до |
|---|---|---|
| b24a | 29.11.2026 | после пробного ключа: «осталось 136 дней» на 29.11 (≈ 14.04.2027) |
| b24b | 29.11.2026 | то же, «осталось 136 дней» |

## Подъём с нуля (≈ 5 минут на стенд при скачанном дистрибутиве)

```bash
sudo stands/firewall.sh                                   # только если в legacy-iptables FORWARD DROP (так на box)
stands/setup.sh   b24a 8588 8589 10.10.10.0/24            # копия env-docker, пароли, docker compose up
stands/setup.sh   b24b 8688 8689 10.10.11.0/24
stands/install-portal.sh b24a 8588                        # дистрибутив, БД, мастер установки, configure.sh
stands/install-portal.sh b24b 8688
stands/trust.sh   b24a b24b                               # HTTPS b24a.test <-> b24b.test
stands/module.sh  b24a install && stands/module.sh b24b install
```

Переустановка при истечении пробного периода или порче стенда (удаляет БД и файлы портала!):
`stands/reset.sh b24a 8588 8589 10.10.10.0/24`, затем `stands/trust.sh b24a b24b` и `stands/module.sh b24a install`.
Без доступа к docker-сокету — префикс `DOCKER="sudo docker"`.

Остановить/запустить: `cd /workspace/b24-stands/b24a && docker compose stop|start`.
Пароль администратора портала (логин `admin`): `/workspace/b24-stands/<стенд>/.bx-admin-password`.

## Ядро синхронизации на стендах (этап 2)

| Скрипт | Что делает |
|---|---|
| `stands/pair.sh b24a b24b [key_id]` | общий ключ HMAC (вне репозитория, `$STANDS_DIR/pair/<id>.secret`, 0600) и `/bitrix/.settings_extra.php` обоих стендов: узел, пир, `https://<пир>.test`, ключи, IP php/cron пира в сети `b24sync`. Ротация: `SIGN_KEY=k1 pair.sh a b k2` → `pair.sh a b k2` → `PAIR_DROP=k1 pair.sh a b k2` |
| `stands/cron.sh b24a b24b` | воркер, ночная сверка и агенты портала (`php_interface/cron_events.php`, его пишет `configure.sh`) раз в минуту из cron-контейнера; записи живут в контейнере |
| `stands/worker.sh <стенд> [--hello]` | один прогон воркера вручную |
| `stands/stub.sh <стенд> add/update/delete/restore/echo/state/caps/replay/reset/dead/heartbeat_age` | заметки-заглушки `stub_note` и состояние реестра, очередей, курсоров, журнала конфликтов, списка «грязных» GUID и сигналов (JSON); `dead` и `heartbeat_age` — имитации только для стендов |
| `stands/e2e-stub.sh` | сквозной сценарий: доставка в обе стороны, эхо, сжатие, конфликт, недоступность пира, повторная доставка, удаление против правки, hello, ротация ключа, restore (ADR-011), dead → gap (ADR-012), несовпадение `primary_node` (ADR-013), пульс (ADR-014) |
| `stands/tasks.sh <стенд> user_add/group_add/group_update/group_member/access/rem_add/rem_update/rem_delete/task_add/task_update/task_delete/task_restore/limit/cl_add/cl_update/cl_delete_v2/cl_move/reconcile/msg_post/msg_edit/msg_delete/file_upload/file_version/file_limit/reset/state` | задачи (через `ClassicTaskGateway` модуля), пользователи и группы, чек-листы, чат и файлы штатным API портала (CUser, CSocNetGroup, Recyclebin, фасад чек-листов, CIMMessenger/CIMDisk и im V2, Диск); `"as":"login"` — от имени пользователя — события модуля срабатывают как из интерфейса; `state` — задачи (ссылки логинами), корзина, пользователи, группы, реестр, очереди, журналы; `reset` — только тестовые стенды (все задачи, пользователи `ts_*`, группы «TS *») |
| `stands/e2e-reminders.sh` | приёмка #33–34: напоминания по GUID задачи и пользователя (ADR-034) — создание, правка и удаление как в карточке (`rem_add/rem_update/rem_delete`) в обе стороны, пересчёт «за час до срока» ядром каждого стенда без отправки |
| `stands/e2e-private-group.sh` | приёмка #33–34: закрытая невидимая группа и задача вне группы — видят только участники задачи и члены группы, посторонний — ни в списке, ни по ссылке (`access`), a→b и b→a; участники/роли/`VISIBLE`/`OPENED` в обе стороны (ADR-033); `SHOTS=<папка>` — снимки глазами постороннего (`ts_out`, пароль в `/workspace/b24-stands/<стенд>/.bx-outsider-password`, 0600, не печатается) |
| `stands/e2e-tasks.sh` | этап 3: сопоставление и автосоздание пользователей и групп, admin на обоих стендах (ADR-017), задача с UF/тегами/участниками, подзадача, правки в обе стороны без петли, LWW заголовка и слияние множеств, корзина и восстановление, удаление против правки, регрессия PR #37 (delete → restore → delete), лимит автосоздания и `waiting_dep` (ADR-019), автор изменения в корзине (ADR-018) |
| `stands/e2e-entities.sh` | этап 3: чек-листы (#23, перенос пункта — сигнал), чат задачи (#24, журнал копии файла), файлы задач и комментариев (#25): дубли, лимит, открепление, копия Диска при прикреплении в обе стороны (ADR-032), новая версия, очередь скачивания и файл 60 МБ при `memory_limit = 128M` (ADR-022; на время шага `dbconn.php` стендов получает 128M, затем 1024M обратно) |
| `stands/e2e-migrate.sh` | этап 4 (ADR-023): на `b24b` модуль 0.1.0 (`git archive ec78fc1`) с данными реестра, `cli/migrate.php` дважды, реестр (число и GUID) и форма схемы/подписок сверяются; затем данные возвращаются |
| `stands/e2e-tasks-after-install.sh` | этап 5, п. 7б: reset тестовых данных портала, штатное удаление и установка модуля на обоих стендах, затем `e2e-tasks.sh` с `E2E_NO_RESET=1` — первый `task_add` идёт в свежеустановленный модуль. В `e2e-tasks.sh` задачи создаются через `newtask` (`stands/e2e-lib.sh`): пустой GUID после `task_add` — стоп сразу (п. 7а); проверка помощника без стендов — `tests/stands/e2e-lib-test.sh` |
| `stands/e2e-catchup.sh` | этап 5, #28–#29: уровень 0 (nginx стенда 2 остановлен — записи ждут, после возврата доходят), уровень 1 (`outbox_max_rows`=5 — урезано, GUID в «грязных», после возврата догружено), dead letter (`tasks.sh dead`, `cli/deadletter.php` list/retry/close/retry-all), уровень 2: `cli/resync.php epoch --reset` на стенде 2 и восстановление БД стенда 2 из mysqldump — пара в `resync_required`, отправка на паузе, plan на стенде 2 отклонён, apply без dry-run отклонён, plan/apply на стенде 1, корзины совпали, живой поток идёт. Помощники `tasks.sh`: `option` (опции outbox из белого списка), `dead`; в `state` — `dirty` и `pair` (эпоха, флаг, водяные знаки); `reset` стирает метку эпохи и опции outbox |
| `stands/e2e-reconcile.sh` | этап 6, #30: расхождения в обход событий (правка БД без событий, потерянная запись) — сверка `cli/reconcile.php --hashes` (dry-run, затем применение) и по расписанию (`--if-due`, опция `reconcile_at`) находит их, догонка выравнивает, повторная сверка — 0 расхождений; при `resync_required` — отказ |
| `stands/e2e-deptimeout.sh` | этап 6: опция `dependency_request_minutes`=1 — стенд 2 запрашивает потерянного пользователя не раньше минуты, после — сам, задача применяется |
| `stands/e2e-admin.sh` | этап 6, #31–#32: реальные данные (неоднозначные пары, конфликты, dead letter), действия через страницы админки с sessid (без sessid — отказ), отказ пересинхронизации на стенде 2, снимки всех страниц обоих стендов в `SHOTS` с проверкой содержимого; браузер — `SHOT_JS` (playwright, вне репозитория, пароль администратора берёт из каталога стенда) |
| `stands/e2e-initial.sh` | этап 4 (#26, #27, ADR-025): оба портала с данными, `tasks.sh forget` (таблицы модуля пусты), hold → stamp/export → match --dry-run/match → baseline, побеждает стенд 1, журнал `initial_primary_wins`, неоднозначные ждут, повтор всех фаз без изменений, resolve, затем обычная синхронизация |
| `stands/pull.sh <стенд> <порт>` | включить push-сервер стенда (блок `pull` в `.settings.php`, ключ из `.env_push` не печатается); без него `im` отключает файлы в чатах |
| `stands/transport-check.sh <стенд>` | коды ответа пира на неподписанные, испорченные, старые, повторные и HTTP-запросы |

`PRIMARY_OVERRIDE_FOR=<стенд> PRIMARY_OVERRIDE=<узел> pair.sh …` — записать одному стенду другой `primary_node` (проверка ADR-013).
После изменения `install.sql` модуль на стендах переустанавливается: `module.sh <стенд> uninstall && module.sh <стенд> install`.

Порядок после пересборки стендов: `module.sh <стенд> install` (оба) → `pair.sh b24a b24b` → `stub.sh <стенд> state`
(включает заглушку) → `cron.sh b24a b24b` или `e2e-stub.sh`.
