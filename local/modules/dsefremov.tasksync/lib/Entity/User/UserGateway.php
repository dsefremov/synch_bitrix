<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Entity\User;

/**
 * Слой адаптера к пользователям портала (риск R1: API Битрикс не размазывается по ядру).
 * Запись: LOGIN, EMAIL, XML_ID, NAME, LAST_NAME (string), ACTIVE (bool).
 */
interface UserGateway
{
    /**
     * Обычный пользователь портала; null — нет или системный (бот, анонимный покупатель…)
     *
     * @return array{LOGIN: string, EMAIL: string, XML_ID: string, NAME: string, LAST_NAME: string, ACTIVE: bool}|null
     */
    public function get(int $id): ?array;

    /** @return list<int> все кандидаты (ADR-017: однозначно — только один) */
    public function findByXmlId(string $xmlId): array;

    /** @return list<int> */
    public function findByEmail(string $email): array;

    /** @return list<int> */
    public function findByLogin(string $login): array;

    /**
     * Создать без письма, со случайным паролем и указанной активностью
     *
     * @param array{LOGIN: string, EMAIL: string, XML_ID: string, NAME: string, LAST_NAME: string, ACTIVE: bool} $user
     */
    public function create(array $user): int;
}
