<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Entity;

/**
 * Обработчик синхронизируемой сущности (#19, ARCH.md 3.10). Ядро (очередь, транспорт, inbox,
 * конфликты, реестр GUID) работает только через этот интерфейс и ничего не знает о задачах или чате.
 *
 * Поля снимка — нормализованные значения, пригодные для JSON; ссылки на другие сущности — только GUID,
 * локальные числовые ID наружу не уходят (#13).
 */
interface EntityHandler
{
    /** Тип в контракте, например `task`, `chat_message`; [a-z0-9_]{1,32} */
    public function type(): string;

    /** Текущая версия схемы полей */
    public function schemaVersion(): int;

    /**
     * Версии, которые обработчик принимает: текущая и предыдущая (#14).
     *
     * @return list<int>
     */
    public function supportedSchemaVersions(): array;

    /**
     * Текущее состояние локальной сущности; null — сущности нет (удалена физически).
     *
     * @return array<string, mixed>|null
     */
    public function snapshot(int $localId): ?array;

    /**
     * Привести поля предыдущей версии схемы к текущей.
     *
     * @param array<string, mixed> $fields
     *
     * @return array<string, mixed>
     */
    public function upgrade(int $fromVersion, array $fields): array;

    /**
     * Применить выигравшие поля: создать ($localId === null) или обновить сущность. Вызывается внутри
     * SyncContext::applying — локальные события модуля в это время не пишут outbox (#17).
     *
     * @param array<string, mixed> $fields только поля, которые нужно записать
     *
     * @return int локальный ID
     */
    public function apply(?int $localId, array $fields): int;

    /**
     * Поля-множества (соисполнители, наблюдатели, теги): значение — список, слияние по элементам
     * «добавить»/«убрать», а не LWW всего списка (ARCH.md 3.3, ADR-015).
     *
     * @return list<string>
     */
    public function setFields(): array;

    /** Удалить локальную сущность (для задач — в корзину, ADR-003) */
    public function delete(int $localId): void;

    /**
     * Восстановить локально удалённую сущность штатно (из корзины), ADR-011. false — восстановить
     * нечем (стёрта физически): ядро создаст сущность заново через apply(null, …) и перепривяжет GUID.
     */
    public function restore(int $localId): bool;

    /**
     * GUID сущностей, без которых применение невозможно (родительская задача, автор…).
     *
     * @param array<string, mixed> $fields
     *
     * @return list<string>
     */
    public function dependencies(array $fields): array;
}
