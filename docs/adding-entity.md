# Как добавить новую синхронизируемую сущность

Практическое руководство для разработчика модуля `dsefremov.tasksync`. Краткая шпаргалка по интерфейсу — в [handlers.md](handlers.md); архитектурные решения — в [decisions.md](decisions.md).

В [handlers.md](handlers.md) и ARCH 3.10 сказано, что ядро (реестр GUID, outbox/inbox, транспорт, HLC и конфликты) ничего не знает о задачах, чате или CRM, а новый тип подключается только обработчиком `Dsefremov\Tasksync\Entity\EntityHandler`. **В текущем коде это не полностью так:** при добавлении встроенного типа приходится править и ядро — фиксированные списки типов в outbox, первичной выгрузке, сопоставлении и сверке. Честный перечень мест — в § 3. Транспортный протокол и формат конверта `tasksync.envelope/1` при этом не меняются.

Все имена классов, методов, констант и опций ниже существуют в коде. Примеры «сделки CRM» (`crm_deal`) — учебный скелет, такого обработчика в модуле нет.

## 1. Поток данных

```
событие портала (tasks / im / disk / socialnetwork / main)
        │
        ▼
ChangeRecorder::onLocalChange(тип, localId, op, actorId?)
        │  • SyncContext::isApplying() → suppressed (эхо входящего применения)
        │  • снимок совпал с lastSyncedHash → echo
        │  • иначе: реестр GUID, метки HLC изменившимся полям, запись в outbox
        ▼
b_tasksync_outbox
        │  порядок партии — SqlOutbox::LEVEL_SQL (зашитые типы, § 3 п. 7)
        ▼
Worker::runOnce() + EnvelopeFactory::freeze()
        │  • снимок → конверт tasksync.envelope/1
        │  • depends_on = handler->dependencies(snapshot)
        │  • actor — GUID пользователя (ADR-018)
        ▼
транспорт (HMAC, nonce, IP) → пир: Receiver::receive()
        │  • дедупликация по event_id и op_key
        │  • схема и часы; отсутствующие GUID из depends_on → parked / waiting_dep
        │  • пополевой LWW (множества — слияние элементов, ADR-015)
        │  • удаление побеждает параллельную правку (ADR-003, ADR-011)
        ▼
SyncContext::applying(handler->apply / delete / restore)
        │  • локальные события модуля в outbox не пишутся
        ▼
inbox (applied / skipped / conflict / failed) + сдвиг applied_seq
```

Соответствие GUID ↔ (тип, локальный ID) живёт только в реестре (`lib/Registry`, таблица `b_tasksync_guid`, ADR-004). Локальные числовые ID в конверт не входят: в полях снимка ссылки — только GUID.

Защита от петли — на двух уровнях (`ChangeRecorder`, ARCH 3.2):

1. флаг `SyncContext` на время применения входящего изменения;
2. хеш снимка (`ChangeRecorder::fingerprint`): повтор события без реальной правки даёт статус `echo`.

Конфликты решает ядро, не обработчик: `FieldResolver` — пополевой LWW по HLC; ничья по времени — победа `primary_node` (стенд 1, ADR-013); параллельное удаление побеждает правку. Проигравшие значения пишутся в `b_tasksync_conflict_log` (`lww`, `tie_primary`, `delete_wins`, `set_element`, `initial_primary_wins`).

Статусы inbox (`SqlInbox`): `applied`, `skipped`, `conflict`, `failed` (финальные); `parked` (зависимости ещё нет в реестре — отправитель повторит); `waiting_dep` (зависимость сейчас не создать: лимит автосоздания, нерешённая пара первичной выгрузки — отправитель ждёт без расхода попыток, ADR-019).

## 2. Какие типы уже есть

Регистрируются в `Bitrix\ServiceFactory` напрямую (не через событие `OnTaskSyncCollectHandlers` — оно уходит раньше и предназначено внешним модулям). На портале встроенные типы включаются при `enable_task_sync=Y` и загруженных модулях `tasks` и `socialnetwork`; заглушка — отдельно.

| Тип (`type()`) | Класс | Доп. интерфейсы | События / наблюдение | Первичная выгрузка |
|---|---|---|---|---|
| `stub_note` | `Entity\Stub\NoteHandler` | — | `NoteStore::listen` → `onLocalChange` (опция `enable_stub_handler=Y`) | **нет** (нет в `InitialSync::ORDER`) |
| `user` | `Entity\User\UserHandler` | `MatchingHandler` | `main:OnAfterUserAdd` (`UserEvents`) | да, первая в `ORDER` |
| `group` | `Entity\Group\GroupHandler` | `PreservedOnMatch` | `socialnetwork` (`GroupEvents`) | да |
| `file` | `Entity\File\FileHandler` | `GuidAwareHandler`, `DeferredContentHandler`, `ContentAddressedHandler`, `LineageHandler` | `disk` (`DiskEvents`) | да, до задач и сообщений |
| `task` | `Entity\Task\TaskHandler` | — (`createdDate()` — только для сопоставления) | `tasks` (`TaskEvents`) | да |
| `checklist_item` | `Entity\Checklist\ChecklistHandler` | — | ORM чек-листа + сверка `ChecklistReconciler` / `ChecklistRevisionWatch` | да |
| `chat_message` | `Entity\Chat\ChatMessageHandler` | `GuidAwareHandler` | `im` (`ChatEvents`) | да |
| `reminder` | `Entity\Reminder\ReminderHandler` | — | событий правки/удаления нет: `ReminderWatch` на каждом проходе воркера (ADR-034) | **нет** (нет в `ORDER` и в `BitrixLocalInventory`) |

`InitialSync::types()` обходит только `ORDER`. Тип, зарегистрированный в `HandlerRegistry`, но отсутствующий в `ORDER`, при `stamp` / `export` / `match` / `baseline` **молча пропускается**. Так устроены `reminder` и `stub_note`. Живые изменения напоминаний после связки стендов находит `ReminderWatch`; отдельного ADR о том, покрывает ли первый проход наблюдателя уже существующие наборы в момент первой связки, нет.

Автозагрузка: `Loader::registerNamespace('Dsefremov\\Tasksync', …/lib)` в `include.php` (PSR-4, имена файлов в регистре класса).

## 3. Чеклист: все места, которые нужно тронуть

Сейчас путь добавления встроенного типа не сводится к одному обработчику и событию модуля. Нужно согласовать правки во всех перечисленных файлах. Пути — от `local/modules/dsefremov.tasksync/`.

### 3.1. Обработчик и адаптер портала

1. **`lib/Entity/<Name>/<Name>Handler.php`** — класс с `EntityHandler` (и доп. интерфейсами из § 5, если нужны). Обработчик не вызывает API Битрикс напрямую.
2. **`lib/Entity/<Name>/<Name>Gateway.php`** — интерфейс шлюза (как `TaskGateway`, `UserGateway`, `ReminderGateway`). Изолирует портал.
3. **`lib/Bitrix/<модуль>/<Name>GatewayBitrix.php`** — реализация шлюза. Каталог `lib/Bitrix` PHPStan не анализирует (`phpstan.neon.dist`): его проверяют `php -l` и стенды.
4. **`lib/Bitrix/<модуль>/<Name>Events.php`** — подписки на события портала, если они есть. Шаблон — `Bitrix\Tasks\TaskEvents`: ошибка модуля не ломает действие пользователя (`AddMessage2Log`), выход при `SyncContext::isApplying()`.

### 3.2. Регистрация, подписки, схема БД

5. **Подписки и миграции (ADR-023).**
   - `lib/Install/Events.php` — новые строки в `Events::LIST`: кортеж `[модуль, событие, класс, метод]`. `Migrator::syncEvents()` при обновлении приводит `b_module_to_module` ровно к этому списку: недостающее регистрируется, лишние обработчики модуля снимаются. Править подписки вручную на портале бессмысленно.
   - Если нужна своя таблица или колонка модуля (как `b_tasksync_reminder_set` в схеме 7): дописать DDL в `install/db/mysql/install.sql` и `uninstall.sql`; поднять `Migrator::SCHEMA`, массивы `VERSIONS` и `NOTES` в `lib/Install/Migrator.php`; обновить `install/version.php`. `SchemaDefinition` читает `install.sql` как единственный источник DDL — сам класс парсера править не нужно. Переустановка модуля запрещена: она стирает реестр GUID.
6. **`lib/Bitrix/ServiceFactory.php`** — создать шлюз и `register()` обработчик рядом с существующими типами (строки 94–123). Встроенные типы **обходят** документированное событие `OnTaskSyncCollectHandlers`: фабрика шлёт его раньше (строка 75), до регистрации `user` / `task` / …. Внешний модуль подключается только этим событием (см. § 6) и не должен занимать уже занятое имя типа — вторая регистрация бросит `LogicException`. Флаг опции (`enable_stub_handler`, `enable_task_sync`) — только если тип можно отключать.

### 3.3. Ядро, которое всё ещё знает список типов

Эти правки обязательны, если сущность участвует в живой очереди и/или в первичной выгрузке. Забыть их — типичная ошибка: тип «работает в unit-тесте на пустой базе», но на паре стендов уезжает не в том порядке, не выгружается или неудачно сопоставляется.

7. **`lib/Queue/SqlOutbox.php` — `LEVEL_SQL` (строки 40–41).** Порядок записей в партии (ARCH 3.13.4). Сейчас зашито:

   | Операция | Тип | Уровень |
   |---|---|---|
   | upsert | `user` | 0 |
   | upsert | `group` | 1 |
   | upsert | `file` | 2 |
   | upsert | `task` | 3 |
   | upsert | `checklist_item`, `chat_message` | 4 |
   | upsert | **всё остальное (`ELSE`)** | **5** |
   | delete | **всё, чего нет в ветках ниже (`ELSE`)** | **10** |
   | delete | `task` | 11 |
   | delete | `group` | 12 |
   | delete | `user` | 13 |

   Новый тип, не внесённый в `CASE`, при upsert уходит **после** задач, пунктов и сообщений (уровень 5), а при удалении — **раньше всех типизированных удалений** (уровень 10: раньше `task` / `group` / `user`; на одном уровне с незашитыми `file`, `checklist_item`, `chat_message`, `reminder`, `stub_note`). Для листовой сущности (как напоминание) это часто приемлемо. Для родителя, на которого ссылаются задачи или другие типы, это неверно: зависимость уедет позже ссылающейся записи (получатель поставит её в `parked`), а удаление родителя уедет раньше детей. Вписывайте уровни явно: upsert — после зависимостей и до зависимых; delete — в обратном порядке.

8. **`lib/Initial/InitialSync.php`.**
   - Константа `ORDER` (строка 30) — единственный список типов первичной выгрузки: сейчас `user`, `group`, `file`, `task`, `checklist_item`, `chat_message`. Метод `types()` (строки 410–418) обходит только его: чего нет в `ORDER`, то молча не штампуется, не выгружается и не сопоставляется.
   - `emptyRequired()` (строки 209–218) проверяет обязательное поле при штампе (`TITLE` у задачи и пункта, `LOGIN` у пользователя, `NAME` у группы и файла). Для неизвестного типа возвращает `null` — пустое обязательное поле не попадёт в аномалии, пока ветку не добавят.

9. **`lib/Initial/Matcher.php` — сопоставление на стенде 2.**
   - `key()` (строки 230–237) — отпечаток для сопоставления задач, пунктов, сообщений и файлов; для прочего — `json_encode` всего снимка (совпадение только при полном тождестве полей).
   - `date()` (строки 247–252) — окно даты для `task` (`createdDate()`) и `chat_message` (`DATE`); иначе дата не участвует.
   - `candidates()`: `MatchingHandler`, кроме `file` (строка 181); отдельно порядок одинаковых пунктов/файлов (строка 198); `instanceof TaskHandler` для `CREATED_DATE` (строка 195).
   - После связи GUID: расхождения полей задач, пунктов и сообщений пишутся в журнал как `initial_primary_wins` и множества подрезаются (строка 308); пользователи, группы и файлы после сопоставления не перезаписываются (ADR-016) — только отчёт. Новый тип без правки этого списка ведёт себя как пользователь/группа/файл: расхождение в журнал `RULE_INITIAL` не попадёт, скалярные поля стенда 1 на стенд 2 не применятся.

   Параллельно, если для сопоставления нужна дата создания: то же `instanceof TaskHandler` есть в `lib/Initial/PeerInventory.php` (строки 49–50) — иначе `extra.CREATED_DATE` на инвентаре пира не появится.

10. **`lib/Bitrix/Initial/BitrixLocalInventory.php` (строки 32–42)** — SQL выборки возрастающих ID из таблиц портала. Неизвестный тип возвращает `[]`, и штамповать будет нечего, даже если тип уже стоит в `ORDER`. Что из перечня действительно синхронизируется (боты, корзина), решает `snapshot()`: он может вернуть `null`.

11. **`lib/Sync/Buckets.php` — `PRESENCE_ONLY` (строка 27).** Сейчас `[user, group]`: в сверке/пересинхронизации для них `state_hash = present` (поля после сопоставления не считаются, ADR-016). Прочие типы хэшируются по каноническому снимку. Добавляйте тип сюда, только если после сопоставления его поля в v1 сознательно не синхронизируются. Иначе сверка увидит «расхождение», которого живой обмен не закрывает — или наоборот, не увидит реальное.

### 3.4. Если у сущности нет надёжных событий портала

12. **Наблюдатель + проводы в воркер.** Как у напоминаний (ADR-034) и ревизий чек-листа (ADR-031):
    - класс `…Watch` с `tick()` (`lib/Entity/Reminder/ReminderWatch.php`, `lib/Entity/Checklist/ChecklistRevisionWatch.php`);
    - отдельное свойство фабрики и создание в `lib/Bitrix/ServiceFactory.php` (`$reminderWatch`, `$checklistWatch`);
    - вызов по имени в **двух** местах: `lib/Bitrix/Agent.php` (строки 45–46) и `cli/worker.php` (строки 53 и 58). Если забыть одно из них, наблюдатель будет тикать только в cron-воркере или только в запасном агенте.

### 3.5. Тесты, документация, совместимость пары

13. Фейк-шлюз в `tests/Support/` (как `FakeTasks`, `FakeReminders`), регистрация в `tests/Support/TestNode.php`, unit-тест на паре стендов в памяти (`tests/Support/Pair.php`), сценарий `stands/e2e-*.sh`.
14. Строка в таблице README; при новом правиле — ADR в `docs/decisions.md`.
15. Оба стенда должны иметь обработчик и принимать текущую схему (`Capabilities::incompatibilities()`, `GET /capabilities`). Пока пир не принимает `schemaVersion()`, обмен этим типом не начнётся.

### 3.6. Только для особых случаев (не каждый тип)

- Свои пользовательские поля в первичной выгрузке — ветка в `lib/Bitrix/Initial/BitrixUfProbe.php` (сейчас `task` / `user` / `group`).
- Тип сам отдаёт и качает байты, как `file`: `DeferredContentHandler`; отдача пути — `Sync\Endpoint::file()` (строки 132–134, `instanceof FileHandler` и `pathOf()`); очередь скачивания — `Sync\FileDownloads.php` (сейчас жёстко `FileHandler::TYPE`). Для вложения в уже существующий `file` достаточно списка GUID в множестве владельца (как `TaskHandler::$FILES`) — сам `Endpoint` / `FileDownloads` трогать не нужно.
- Автор изменения в конверте всегда резолвится как пользователь: `EnvelopeFactory` вызывает `NodeRefs::guidOf('user', $actorId)`.

## 4. Методы `EntityHandler`

Интерфейс: `lib/Entity/EntityHandler.php`.

```php
interface EntityHandler
{
    public function type(): string;
    public function schemaVersion(): int;
    /** @return list<int> */
    public function supportedSchemaVersions(): array;
    /** @return array<string, mixed>|null */
    public function snapshot(int $localId): ?array;
    /** @param array<string, mixed> $fields @return array<string, mixed> */
    public function upgrade(int $fromVersion, array $fields): array;
    /** @param array<string, mixed> $fields */
    public function apply(?int $localId, array $fields): int;
    /** @return list<string> */
    public function setFields(): array;
    public function delete(int $localId): void;
    public function restore(int $localId): bool;
    /** @param array<string, mixed> $fields @return list<string> */
    public function dependencies(array $fields): array;
}
```

Что обязан делать каждый метод:

| Метод | Назначение |
|---|---|
| `type()` | Имя в контракте, `[a-z0-9_]{1,32}`. Повторная регистрация того же типа — `LogicException` (`HandlerRegistry::register`). Константа `TYPE` у существующих обработчиков. |
| `schemaVersion()` | Текущая версия полей снимка. Должна входить в `supportedSchemaVersions()`. Это не схема БД модуля (`Migrator::SCHEMA`). |
| `supportedSchemaVersions()` | Текущая и предыдущая (#14). Пир принимает конверт, только если версия есть в этом списке. |
| `snapshot($localId)` | Полное нормализованное состояние, пригодное для JSON, или `null`, если сущности нет (удалена физически). Ядро само сравнивает поля с `FIELD_STATE` и ставит метки HLC изменившимся. Пополевой LWW идёт по ключам этого массива. Множества лучше канонизировать (уникальные значения, `sort`). Ссылки — только GUID из реестра (`RefResolver::guidOf`); `guidOf` для ещё неизвестной сущности выдаёт GUID и ставит её в outbox раньше ссылающейся. `null` от `guidOf` — сущность не синхронизируется (системный пользователь, нет обработчика, ID ≤ 0). |
| `upgrade($fromVersion, $fields)` | Поля предыдущей схемы → текущая. На отправке `EnvelopeFactory` это не вызывает: апгрейд делает `Receiver` на приёме. Метки HLC идут за полем: ядро вызывает `upgrade` и для карты меток, поэтому при переименовании сохраняйте соответствие ключей (как `NoteHandler`: `TEXT` → `BODY`). |
| `apply($localId, $fields)` | Записать **выигравшие** поля: `$localId === null` — создать и вернуть новый локальный ID; иначе — обновить и вернуть тот же ID. Вызов внутри `SyncContext::applying()`: события записи не попадут в outbox. На обновлении в `$fields` только то, что нужно записать, а не полный снимок. На создании ядро передаёт полное входящее состояние. |
| `setFields()` | Имена полей-множеств (соисполнители, наблюдатели, теги, вложения, участники группы). Слияние по элементам «добавить»/«убрать», а не LWW всего списка (ADR-015). Пустой массив — множеств нет. |
| `delete($localId)` | Удалить локально (для задач — в корзину, ADR-003). Идемпотентно: повтор, если сущности уже нет, не должен падать. |
| `restore($localId)` | Штатно вернуть из корзины (ADR-011). `true` — восстановлена; `false` — восстанавливать нечем (стёрта физически): ядро сделает `apply(null, …)` и перепривяжет GUID (`SqlGuidRegistry::relink`). |
| `dependencies($fields)` | GUID, без которых применение невозможно (автор, группа, родительская задача…). Если GUID ещё нет в реестре получателя, конверт — `parked`. Не кладите сюда необязательные ссылки: файл больше лимита не должен держать задачу (`TaskHandler` вложения в `FILES` считает множеством, но не зависимостью). |

Исключения, которые обработчик может бросить при применении (ловит `Receiver`):

- `OwnerDeletedException` — дочерняя сущность пришла к уже удалённому владельцу (чек-лист, сообщение, файл): конверт `skipped`, правка в журнал `delete_wins`.
- `DependencyUnavailableException` (наследник `PermanentApplyException`) — зависимость сейчас нельзя создать (лимит автосоздания `AutocreateLimit`, сигнал `autocreate_limit`): статус `waiting_dep`, без расхода попыток отправителя (ADR-019).
- `PermanentApplyException($signalCode, $message)` — повтор не поможет (неоднозначное сопоставление, сущность отвергнута ядром): конверт `failed`, сигнал в `b_tasksync_signal`.
- Любое другое `\Throwable` — временная ошибка: получатель отвечает `Receiver::RETRY`, запись в inbox не фиксируется, отправитель повторит доставку.

## 5. Дополнительные интерфейсы

Подключаются, только если нужны. Ядро проверяет `instanceof` в `Receiver`, `NodeRefs`, `InitialSync`, `Matcher`.

### `GuidAwareHandler`

При создании нужен GUID сущности: например, метка `PARAMS[TASKSYNC_GUID]` у сообщения чата (ADR-007), чтобы повторная доставка после сбоя нашла уже созданное, а не плодила дубль. Вместо `apply()` ядро вызывает:

- `applyNew(string $guid, array $fields): int` — создание;
- `applyExisting(string $guid, int $localId, array $fields): int` — обновление (файлу GUID нужен, чтобы скачать новую версию содержимого).

### `MatchingHandler`

До автосоздания ищет «ту же» сущность на этом стенде (`match(array $fields): list<int>`). Правила по порядку; результат — кандидаты первого правила, давшего хотя бы одного (ADR-017): ровно один — однозначно, 0 — автосоздание, больше одного — `PermanentApplyException` с кодом `SqlSignalLog::MATCH_AMBIGUOUS` (ручное разрешение). Пользователь — `XML_ID`, email, логин; группа — название.

Если одна и та же сущность уже получила разные GUID на двух стендах, ядро делает псевдоним: канонический GUID — со стенда `primary_node` (`SqlGuidRegistry::rekey` / `addAlias`, ADR-017).

### `PreservedOnMatch` (расширяет `MatchingHandler`)

Найденная по правилам сущность при первой встрече не меняется (ADR-016, ADR-033, группы). Поля пира запоминаются как известные версии; применяются только следующие правки. Множества сходятся объединением.

### `ContentAddressedHandler`

Тождество по содержимому: `sameContent(int $localId): list<int>` — другие локальные сущности с тем же содержимым. Копия уже известного файла (вложение в чат копирует файл в папку чата) получает GUID оригинала (`NodeRefs`).

### `DeferredContentHandler`

Содержимое качается отдельно от конверта (файл, ADR-022). Конверт применяется без байтов: `admit()` (лимит размера; при нарушении — `PermanentApplyException`), задание в `SqlFileJobs`. Воркер после коммита вызывает `fetchVerified()` вне транзакции БД, затем в короткой транзакции — `attach()`. `contentDiffers()` решает, нужна ли новая версия. Недоступный пир — `File\FetchUnavailableException` (ждать без расхода попыток).

### `LineageHandler`

Происхождение по данным портала (ADR-032, копия файла Диска при прикреплении): `lineage()`, `byLineage()`, `exists()`, `name()`. Копия получает GUID исходника, а не новый.

### `RefResolver`

Не интерфейс обработчика, а служба ссылок (`NodeRefs` реализует его на узле). Обработчик задачи/группы/чата получает его в конструкторе:

- `guidOf($entityType, $localId): ?string` — при необходимости регистрирует сущность и ставит в outbox;
- `localIdOf($guid): ?int` — обратный перевод при `apply()`;
- `changed($entityType, $localId): void` — обработчик сам изменил другую синхронизируемую сущность при применении (автор сообщения стал наблюдателем задачи, ADR-007): изменение уйдёт пиру обычной записью outbox.

Во время сопоставления первичной выгрузки ссылки читаются в режиме `SyncContext::readOnlyRefs()`: новых GUID и записей outbox нет.

## 6. Регистрация

### В этом модуле

Встроенные типы регистрируются **напрямую** в `ServiceFactory` после события сбора (см. § 3 п. 6). Сокращённо:

```php
$this->handlers = new HandlerRegistry();
if (Option::get(Module::ID, 'enable_stub_handler', 'N') === 'Y') {
    $this->handlers->register(new NoteHandler($this->stubNotes));
}
(new Event(Module::ID, self::EVENT_COLLECT_HANDLERS, ['registry' => $this->handlers]))->send();
// затем, если enable_task_sync=Y и загружены tasks/socialnetwork:
$refs = new NodeRefs($this->node);
$this->handlers->register(new UserHandler(...));
$this->handlers->register(new GroupHandler(...));
$this->handlers->register(new TaskHandler(...));
// file, chat_message, reminder, checklist_item — по наличию модулей disk/im и шлюза
$this->recorder = new ChangeRecorder($this->node);
```

После этого тип появляется в `Capabilities::describe()` / `GET /capabilities`. Обмениваться им можно, когда он есть на обоих стендах и пир принимает текущую версию схемы.

### Из другого модуля

Без правки ядра этого репозитория внешний модуль может только зарегистрировать обработчик. Списки `LEVEL_SQL`, `InitialSync::ORDER`, `Matcher` и `Buckets::PRESENCE_ONLY` он не расширит: поведение будет как у «прочего» типа (§ 3.3). Если этого недостаточно, правки всё равно идут в этот модуль.

```php
EventManager::getInstance()->registerEventHandler(
    'dsefremov.tasksync',
    'OnTaskSyncCollectHandlers', // ServiceFactory::EVENT_COLLECT_HANDLERS
    'my.crmsync',
    MyEvents::class,
    'collect',
);

// MyEvents::collect(\Bitrix\Main\Event $event): void
$event->getParameter('registry')->register(new DealHandler(...));
```

Параметр события — `registry` (`HandlerRegistry`). Событие уходит **до** встроенных типов: не занимайте имена `task`, `user` и остальные из § 2.

### Подписки на события портала

Новые строки — в `Install\Events::LIST`. Пример существующих:

```php
['tasks', 'OnTaskAdd', \Dsefremov\Tasksync\Bitrix\Tasks\TaskEvents::class, 'onTaskAdd'],
['tasks', 'OnTaskUpdate', \Dsefremov\Tasksync\Bitrix\Tasks\TaskEvents::class, 'onTaskUpdate'],
['tasks', 'OnTaskDelete', \Dsefremov\Tasksync\Bitrix\Tasks\TaskEvents::class, 'onTaskDelete'],
['tasks', '\\Bitrix\\Tasks\\Internals\\Task::OnAfterUpdate', ...TaskEvents::class, 'onOrmAfterUpdate'],
```

Не всякое действие портала даёт ожидаемое событие: восстановление задачи из корзины не порождает `OnTaskAdd`/`OnTaskUpdate`, поэтому `TaskEvents::onOrmAfterUpdate` смотрит ORM-событие и вызывает `onLocalChange(..., Envelope::OP_RESTORE)`, только если запись в реестре помечена удалённой. Перед подпиской проверьте реальный путь ядра (как ADR-031, ADR-034).

## 7. События портала → `ChangeRecorder`

Обработчик события вызывает:

```php
ServiceFactory::get()->recorder->onLocalChange(
    DealHandler::TYPE,
    $id,
    Envelope::OP_UPSERT,              // по умолчанию; также OP_DELETE, OP_RESTORE
    ActingUser::current(),            // локальный ID автора (ADR-018); можно опустить
);
```

Константы операций: `Envelope::OP_UPSERT`, `OP_DELETE`, `OP_RESTORE` (`OP_GAP` — служебная, обработчик сущности её не шлёт).

Возвращаемые статусы `ChangeRecorder`: `recorded`, `suppressed`, `echo`, `ignored`, `pending_match` (кандидат нерешённой пары первичной выгрузки — GUID не выдаётся и в outbox не идёт, ARCH 3.12.6).

Автор изменения (`actorId`) на пире применяется от его имени (`Node::$actAs` / `ActingUser`). Если GUID автора неизвестен, используется технический пользователь (`tech_user_id`, по умолчанию 1, ADR-018, ADR-026).

## 8. Схема полей, зависимости, файлы, удаление

**Версионирование полей сущности** (это не схема БД модуля `Migrator::SCHEMA`): при смене набора полей поднимите `schemaVersion()`, оставьте предыдущую в `supportedSchemaVersions()` и переведите поля в `upgrade()`. Оба стенда обновляют согласованно; иначе тип попадёт в `Capabilities::incompatibilities()`.

**Зависимости.** `EnvelopeFactory` записывает в конверт `depends_on = handler->dependencies($snapshot)`. Получатель паркует конверт, пока GUID нет в реестре или у записи нет `localId`. Если зависимость уже приходила как `waiting_dep` или `failed`, статус будет `waiting_dep`, а не `parked`. Зависимость, пришедшая в той же пачке позже, применяется сразу: `Receiver` повторяет `parked` после разбора пакета.

`NodeRefs::guidOf` сам ставит ещё не известную зависимость в outbox раньше ссылающейся записи. Итоговый порядок в партии всё равно задаёт `LEVEL_SQL`: если новый тип не вписан и уходит с уровнем 5, зависимость может получить больший `seq`, чем ссылающаяся сущность.

**Файлы.** Содержимое не кладётся в конверт сущности-владельца. Вложение — тип `file` (`FileHandler`): метаданные в конверте файла, байты — по подписанной ссылке пира (`DeferredContentHandler`, очередь `SqlFileJobs`, воркер после коммита приёма). В снимке задачи поле `FILES` — список GUID, множество; запоздавшая ссылка дописывается через `Receiver::resolveLateRefs()`. Лимит — опция `max_file_size_mb` (по умолчанию 100). Push-сервер портала обязателен, иначе `im` отключает файлы в чатах (см. README).

**Удаление.** `onLocalChange(..., OP_DELETE)` ставит надгробие в реестре и шлёт `op=delete` с `ref.deleted_hlc`. Правка уже удалённой сущности без `restore` её не воскрешает (`ChangeRecorder` возвращает `ignored`). Входящий upsert против надгробия не применяется (удаление побеждает, конфликт в журнале). `restore` снимает надгробие, только если его метка новее метки удаления (ADR-011).

**Идемпотентность.** Повтор той же доставки закрывается по `event_id` (финальный статус из inbox) и по `op_key` (`skipped`, «op_key уже применён»). `apply()` / `delete()` должны выдерживать повторный вызов. Снимок должен быть стабильным: случайный порядок элементов множества даст ложное изменение и лишний конверт.

## 9. Первичная выгрузка

`Initial\InitialSync` (CLI `cli/initial.php`, тот же сервис в админке). Порядок на паре (ADR-025): оба стенда `hold` → стенд 1: `stamp`, `export` → стенд 2: `match` (`--dry-run`, затем apply), `stamp`, `export` → стенд 1: `baseline` → стенд 2: `baseline` (снимает паузу). Каждая фаза идемпотентна.

Чтобы тип участвовал, его недостаточно зарегистрировать в `HandlerRegistry`. Нужно:

1. Добавить его в `InitialSync::ORDER` после зависимостей и до зависимых (файлы — до задач и сообщений, чтобы вложения сопоставились по содержимому раньше владельцев).
2. Вернуть возрастающие ID из `BitrixLocalInventory::ids($entityType, $afterId, $limit)`.
3. При необходимости — ветки в `emptyRequired()`, `Matcher` (`key`, `date`, правила кандидатов и применение полей стенда 1) и, для даты создания, в `PeerInventory`.
4. Если есть переносимые UF_* — ветка в `BitrixUfProbe`.

Неоднозначные пары остаются в `b_tasksync_match_candidate` до решения (`cli/initial.php resolve`). Пока пара открыта, входящий upsert этой сущности — `waiting_dep`, а локальные правки — `pending_match`.

Ещё раз: `reminder` и `stub_note` в `ORDER` не входят и при первичной выгрузке пропускаются. Не копируйте этот пропуск по умолчанию, если существующие записи должны появиться на пире в момент первой связки.

## 10. Учебный скелет: сделка CRM

Ниже — вымышленный тип `crm_deal`. Он повторяет путь `NoteHandler` / `TaskHandler`. Класса `DealHandler` в репозитории нет. Для встроенного типа этого обработчика недостаточно: его всё равно нужно провести по чеклисту § 3, в том числе вписать уровни в `LEVEL_SQL` (если на сделку будут ссылаться задачи — upsert раньше `task`, delete позже детей), добавить тип в `ORDER`, `emptyRequired` (`TITLE`), `Matcher` и `BitrixLocalInventory`.

```php
<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Entity\Deal;

use Dsefremov\Tasksync\Entity\EntityHandler;
use Dsefremov\Tasksync\Entity\MatchingHandler;
use Dsefremov\Tasksync\Entity\RefResolver;
use Dsefremov\Tasksync\Entity\User\UserHandler;

final class DealHandler implements MatchingHandler
{
    public const TYPE = 'crm_deal';

    public function __construct(
        private readonly DealGateway $deals,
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
        $deal = $this->deals->get($localId);
        if ($deal === null) {
            return null;
        }
        $assigned = \is_numeric($deal['ASSIGNED_BY_ID'] ?? null) ? (int) $deal['ASSIGNED_BY_ID'] : 0;

        return [
            'TITLE' => $deal['TITLE'] ?? '',
            'STAGE' => $deal['STAGE_ID'] ?? '',
            'ASSIGNED' => $assigned > 0 ? $this->refs->guidOf(UserHandler::TYPE, $assigned) : null,
            'TAGS' => $this->normalizeTags($deal['TAGS'] ?? []),
        ];
    }

    public function upgrade(int $fromVersion, array $fields): array
    {
        return $fields;
    }

    public function apply(?int $localId, array $fields): int
    {
        $data = [];
        if (\array_key_exists('TITLE', $fields) && \is_string($fields['TITLE'])) {
            $data['TITLE'] = $fields['TITLE'];
        }
        if (\array_key_exists('STAGE', $fields) && \is_string($fields['STAGE'])) {
            $data['STAGE'] = $fields['STAGE'];
        }
        if (\array_key_exists('ASSIGNED', $fields)) {
            $data['ASSIGNED_BY_ID'] = \is_string($fields['ASSIGNED'])
                ? ($this->refs->localIdOf($fields['ASSIGNED']) ?? 0)
                : 0;
        }
        if (\array_key_exists('TAGS', $fields)) {
            $data['TAGS'] = $this->normalizeTags($fields['TAGS']);
        }
        if ($localId === null || $this->deals->get($localId) === null) {
            return $this->deals->add($data);
        }
        if ($data !== []) {
            $this->deals->update($localId, $data);
        }

        return $localId;
    }

    public function setFields(): array
    {
        return ['TAGS'];
    }

    public function delete(int $localId): void
    {
        if ($this->deals->get($localId) !== null) {
            $this->deals->delete($localId);
        }
    }

    public function restore(int $localId): bool
    {
        return $this->deals->restore($localId);
    }

    public function dependencies(array $fields): array
    {
        return \is_string($fields['ASSIGNED'] ?? null) ? [$fields['ASSIGNED']] : [];
    }

    public function match(array $fields): array
    {
        $title = \is_string($fields['TITLE'] ?? null) ? trim($fields['TITLE']) : '';

        return $title === '' ? [] : $this->deals->idsByTitle($title);
    }

    /** @param mixed $tags @return list<string> */
    private function normalizeTags(mixed $tags): array
    {
        $out = [];
        foreach (\is_array($tags) ? $tags : [] as $tag) {
            if (\is_scalar($tag) && (string) $tag !== '') {
                $out[] = (string) $tag;
            }
        }
        $out = array_values(array_unique($out));
        sort($out);

        return $out;
    }
}
```

`DealGateway` — ваш интерфейс в том же пространстве имён (как `TaskGateway`): `get`, `add`, `update`, `delete`, `restore`, `idsByTitle`. Реализация для портала — `Bitrix\…\DealGatewayBitrix`.

События (ошибка модуля не ломает сохранение сделки):

```php
namespace Dsefremov\Tasksync\Bitrix\Crm;

use Dsefremov\Tasksync\Bitrix\ActingUser;
use Dsefremov\Tasksync\Bitrix\ServiceFactory;
use Dsefremov\Tasksync\Entity\Deal\DealHandler;
use Dsefremov\Tasksync\Envelope\Envelope;
use Dsefremov\Tasksync\Module;
use Dsefremov\Tasksync\Sync\SyncContext;

final class DealEvents
{
    public static function onAfterAdd(mixed $id): void
    {
        self::record((int) $id, Envelope::OP_UPSERT);
    }

    public static function onAfterUpdate(mixed $id): void
    {
        self::record((int) $id, Envelope::OP_UPSERT);
    }

    public static function onAfterDelete(mixed $id): void
    {
        self::record((int) $id, Envelope::OP_DELETE);
    }

    private static function record(int $id, string $op): void
    {
        if ($id <= 0 || SyncContext::isApplying()) {
            return;
        }
        try {
            ServiceFactory::get()->recorder->onLocalChange(
                DealHandler::TYPE,
                $id,
                $op,
                ActingUser::current(),
            );
        } catch (\Throwable $e) {
            AddMessage2Log(sprintf('[tasksync] %s сделки %d: %s', $op, $id, $e->getMessage()), Module::ID);
        }
    }
}
```

В `Install\Events::LIST` — подписки модуля `crm` на соответствующие события. В `ServiceFactory` — `register(new DealHandler(new DealGatewayBitrix(), new NodeRefs($this->node)))` при загруженном `crm`.

Образец, который уже проходит тесты ядра: `Entity\Stub\NoteHandler` (тип `stub_note`, схема v2 с поддержкой v1, множество `TAGS`). Включается опцией `enable_stub_handler=Y`. Проверки: `tests/Unit/PairSyncTest.php`, `stands/e2e-stub.sh`. В первичную выгрузку заглушка не входит.

## 11. Требования к тестам и качеству

- **PHPUnit.** Тест синхронизации в обе стороны без эха, с правкой, удалением/restore (если есть корзина), конфликтом полей и зависимостями. Пара стендов в памяти: `tests/Support/Pair.php` / `TestNode.php` (SQLite по тому же `install.sql`, обмен через `LoopbackClient`). Новый тип регистрируют в `TestNode`, как существующие; шлюз — фейк в `tests/Support`. Ориентиры: `PairSyncTest`, `TaskSyncTest`, `ReminderSyncTest`. Если тип в `ORDER`, покройте штамп и сопоставление в духе `InitialSyncTest`.
- **e2e.** Сценарий `stands/e2e-<имя>.sh` на двух стендах env-docker: создание на A → появление на B, правка обратно, отсутствие эха, отдельный случай сущности. Фоновый cron-воркер на время сценария снимают, доставку гоняет `stands/worker.sh` (см. `e2e-stub.sh`).
- **PHPStan** уровня `max` (`composer stan`, `phpstan.neon.dist`). Каталог `lib/Bitrix` исключён; новый чистый обработчик в `lib/Entity` обязан проходить анализ.
- **php-cs-fixer** `@PER-CS2.0` плюс `declare_strict_types`, `no_unused_imports`, `ordered_imports`, `single_quote` (`.php-cs-fixer.dist.php`). Проверка: `composer cs:check`, правка: `composer cs:fix`. Фиксер смотрит `lib/` и `tests/` (не `stands/`).
- **`declare(strict_types=1);`** в каждом новом PHP-файле модуля и теста. PHP ≥ 8.4.
- Локально одной командой: `bin/check-docker.sh` или `composer check` (validate, `php -l`, cs, stan, phpunit). CI (`.github/workflows/ci.yml`) запускает то же на `pull_request` в `develop`/`main`.

Админка и опции: новый тип обычно не требует отдельной страницы. Общий статус пары — `Admin\PairStatus` / `cli/status.php`. Собственный флаг — в `options.php` и `default_option.php`, если тип можно включать и выключать.

## 12. Definition of done

- [ ] `EntityHandler` (+ нужные доп. интерфейсы) в `lib/Entity/…`, шлюз в `lib/Bitrix/…`; локальных ID в снимке нет.
- [ ] Регистрация в `ServiceFactory` (или только `OnTaskSyncCollectHandlers` — если сознательно принимаете ограничения «прочего» типа из § 3.3).
- [ ] События в `Install\Events::LIST` и/или наблюдатель с вызовами и в `cli/worker.php`, и в `Bitrix/Agent.php`.
- [ ] Тип вписан в `SqlOutbox::LEVEL_SQL` с явными уровнями upsert и delete (не оставлен на `ELSE`: upsert 5, delete 10).
- [ ] Если существующие записи должны выгружаться при первой связке: тип в `InitialSync::ORDER`, `emptyRequired` при необходимости, `BitrixLocalInventory`, ветки `Matcher` (и `PeerInventory`, если нужна дата); иначе в README/ADR явно сказано, почему тип пропускается, как `reminder` и `stub_note`.
- [ ] `dependencies()` / `setFields()` / `delete()` / `restore()` согласованы с жизненным циклом; при необходимости решено, входит ли тип в `Buckets::PRESENCE_ONLY`.
- [ ] При новой таблице модуля — миграция ADR-023 (`install.sql`, `Migrator::SCHEMA`, `install/version.php`), без переустановки.
- [ ] PHPUnit на паре стендов в памяти: создание, правка в обе стороны, эхо не уходит, удаление; отдельно — зависимость, конфликт и, если тип в `ORDER`, первичная выгрузка.
- [ ] e2e-сценарий на `stands/`.
- [ ] `composer check` зелёный: `php -l`, `@PER-CS2.0`, PHPStan max, PHPUnit.
- [ ] README (и ADR, если появилось новое правило). Оба стенда принимают текущую схему типа.
- [ ] Транспорт, очередь как механизм и формат конверта `tasksync.envelope/1` не менялись без отдельного ADR.

## 13. Частые ошибки

- Ограничиться обработчиком и `ServiceFactory` / событием модуля, не тронув `LEVEL_SQL`, `ORDER`, `Matcher` и инвентарь. Тип «как будто подключён», но уезжает не в том порядке, не попадает в первичную выгрузку или сопоставляется только полным совпадением снимка.
- Оставить новый тип на `ELSE` в `LEVEL_SQL`: upsert с уровнем 5 (после задач и детей), delete с уровнем 10 (раньше `task` / `group` / `user`). Для родителя оба значения неверны.
- Скопировать пропуск `reminder` / `stub_note` в `ORDER` и удивиться, что «на живую создаётся, а старые записи после связки стендов — нет». `types()` молча игнорирует всё, чего нет в `ORDER`.
- Локальный ID в снимке или в `depends_on` вместо GUID. На другом стенде этот ID — другая сущность.
- Забыть `dependencies()`: получатель создаст сущность без обязательной ссылки. Наоборот, необязательную ссылку (файл сверх лимита) в зависимости класть нельзя — конверт останется в `parked` / `waiting_dep`.
- Не учесть, что `apply()` на обновлении получает только выигравшие поля: полная перезапись сотрёт поля, которых не было во входящем наборе.
- Нестабильный снимок (разный порядок тегов) — ложные правки и эхо, которое не гасится по хешу.
- Считать, что `OnAfterAdd` / `OnAfterUpdate` покрывают корзину, тихую правку и удаление. У задач restore идёт через ORM; у чек-листов удаление в карточке V2 ловит `ChecklistRevisionWatch`; у напоминаний правки без событий ищет `ReminderWatch`. Наблюдатель, подключённый только в `cli/worker.php` или только в агенте, в одном из путей запуска не тикнет.
- Менять `schemaVersion()`, не оставив предыдущую в `supportedSchemaVersions()` и не написав `upgrade()` — пир откажется от типа, пока оба стенда не обновятся.
- Править подписки только на одном портале, минуя `Events::LIST`: следующий прогон миграции снимет «лишнее».
- Класть секреты пары, ключи HMAC или лицензию Битрикс в git, логи, чат или снимок сущности.
- Использовать `CUser::Logout()` при смене пользователя процесса: запрещено ADR-026 (`ActingUser`).
- Переустанавливать модуль «чтобы накатить схему»: это сотрёт реестр GUID. Только `Migrator`.
- Ждать, что PHPStan проверит адаптер в `lib/Bitrix`. Он исключён; ошибки типов там ловят стенды и `php -l`.
- Занимать чужой `type()` из внешнего модуля или регистрировать обработчик дважды.
- Класть содержимое файла в поля владельца вместо типа `file` и `DeferredContentHandler`.
- Менять `primary_node` только на одном стенде: синхронизация не начнётся (hello, ADR-013).

## 14. Куда смотреть в коде

| Тема | Где |
|---|---|
| Интерфейс и реестр | `lib/Entity/EntityHandler.php`, `HandlerRegistry.php` |
| Заглушка | `lib/Entity/Stub/NoteHandler.php` |
| Задача (ссылки, множества, UF) | `lib/Entity/Task/TaskHandler.php` |
| Сбор и сборка служб | `lib/Bitrix/ServiceFactory.php` |
| Подписки | `lib/Install/Events.php`, `Migrator.php` |
| Порядок очереди | `lib/Queue/SqlOutbox.php` (`LEVEL_SQL`) |
| Запись локального изменения | `lib/Sync/ChangeRecorder.php`, `Bitrix/Tasks/TaskEvents.php` |
| Конверт и совместимость | `lib/Envelope/Envelope.php`, `Capabilities.php`, `Sync/EnvelopeFactory.php` |
| Приём и конфликты | `lib/Sync/Receiver.php`, `Conflict/FieldResolver.php` |
| Отправка | `lib/Sync/Worker.php`, `cli/worker.php`, `Bitrix/Agent.php` |
| Ссылки GUID | `lib/Sync/NodeRefs.php`, `Entity/RefResolver.php` |
| Первичная выгрузка | `lib/Initial/InitialSync.php`, `Matcher.php`, `PeerInventory.php`, `Bitrix/Initial/BitrixLocalInventory.php` |
| Сверка по хэшам | `lib/Sync/Buckets.php` (`PRESENCE_ONLY`) |
| Подавление эха | `lib/Sync/SyncContext.php` |
