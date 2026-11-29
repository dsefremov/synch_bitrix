<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Entity;

/**
 * Обработчик, который до автосоздания ищет «ту же» сущность на этом стенде по правилам (#20, ARCH 3.12.5):
 * пользователь — XML_ID, email, логин; группа — название. Найденная получает GUID пира.
 */
interface MatchingHandler extends EntityHandler
{
    /**
     * @param array<string, mixed> $fields входящие поля
     *
     * Правила по порядку; результат — кандидаты первого правила, давшего хоть одного (ADR-017).
     * Однозначно — ровно один; 0 — автосоздание; больше одного — ручное разрешение.
     *
     * @return list<int> локальные ID кандидатов
     */
    public function match(array $fields): array;
}
