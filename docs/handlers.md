# Как добавить синхронизируемую сущность (#19)

Новый тип подключается обработчиком: классом с интерфейсом `Dsefremov\Tasksync\Entity\EntityHandler`. Транспорт и формат конверта `tasksync.envelope/1` при этом не меняются. На практике ядро всё ещё содержит фиксированные списки типов (порядок outbox, первичная выгрузка, сопоставление, сверка) — их тоже нужно править; перечень мест — в подробном руководстве ниже.

Подробное руководство — в [adding-entity.md](adding-entity.md): поток данных, честный чеклист всех мест в ядре, которые сейчас нужно править (очередь, первичная выгрузка, сопоставление, сверка, наблюдатели), дополнительные интерфейсы, тесты и типичные ошибки. Кратко ниже — только контракт `EntityHandler`, событие сбора и вызов `ChangeRecorder`.

## 1. Обработчик

```php
final class DealHandler implements EntityHandler
{
    public function type(): string { return 'crm_deal'; }            // имя в контракте, [a-z0-9_]{1,32}
    public function schemaVersion(): int { return 1; }               // текущая версия полей
    public function supportedSchemaVersions(): array { return [1]; } // текущая и предыдущая (#14)

    public function snapshot(int $localId): ?array                    // текущее состояние или null
    {
        // нормализованные значения; ссылки — только GUID из реестра, локальные ID наружу не уходят
        return ['TITLE' => ..., 'STAGE' => ..., 'ASSIGNED' => $guidOfUser];
    }
    public function upgrade(int $fromVersion, array $fields): array { return $fields; } // старая схема → текущая
    public function apply(?int $localId, array $fields): int { /* создать или обновить, вернуть ID */ }
    public function delete(int $localId): void { /* удалить (или в корзину) */ }
    public function restore(int $localId): bool { return false; /* вернуть из корзины; false — ядро создаст заново */ }
    public function setFields(): array { return []; /* поля-множества: слияние «добавить»/«убрать» (ADR-015) */ }
    public function dependencies(array $fields): array { return [$fields['ASSIGNED']]; } // GUID, без которых нельзя применить
}
```

Что важно:

- `snapshot()` возвращает всё состояние, которое синхронизируется. Ядро само сравнивает поля с `FIELD_STATE` и ставит метки HLC изменившимся полям. Пополевой LWW работает по ключам этого массива.
- `apply()` получает только поля, выигравшие разрешение конфликтов. Вызов идёт внутри `SyncContext::applying()`: события, которые сработают при записи, не попадут в outbox.
- Если `dependencies()` вернула GUID, которого ещё нет в реестре, конверт получает статус `parked`, и отправитель повторит доставку позже.
- Когда схема полей меняется, поднимите `schemaVersion()`, оставьте предыдущую в `supportedSchemaVersions()` и переводите её поля в `upgrade()`. Метки HLC идут за полем при переименовании.

## 2. Регистрация через событие модуля

Обработчик регистрируется подпиской на событие `dsefremov.tasksync:OnTaskSyncCollectHandlers`, например в установщике своего модуля:

```php
EventManager::getInstance()->registerEventHandler(
    'dsefremov.tasksync', 'OnTaskSyncCollectHandlers', 'my.crmsync', MyEvents::class, 'collect'
);

// MyEvents::collect(\Bitrix\Main\Event $event): void
$event->getParameter('registry')->register(new DealHandler(...));
```

После этого тип появится в `GET capabilities` обоих стендов. Обмениваться им можно, когда тип зарегистрирован на обоих стендах и пир принимает текущую версию схемы (`Capabilities::incompatibilities()`).

## 3. События портала → ChangeRecorder

Обработчики событий своей сущности (OnAfterAdd/Update/Delete) вызывают:

```php
ServiceFactory::get()->recorder->onLocalChange('crm_deal', $id);            // создание/изменение
ServiceFactory::get()->recorder->onLocalChange('crm_deal', $id, 'delete');  // удаление
ServiceFactory::get()->recorder->onLocalChange('crm_deal', $id, 'restore'); // восстановление из корзины (ADR-011)
```

Повторное событие без реальной правки гасится по хешу состояния, а событие во время применения входящего изменения — флагом подавления.

## Образец

Заглушка `Entity\Stub\NoteHandler` (тип `stub_note`, схема v2 с поддержкой v1) использует ровно этот путь. Она включается опцией `enable_stub_handler=Y` и проверяется тестами (`tests/Unit/PairSyncTest.php`) и на стендах (`stands/e2e-stub.sh`).
