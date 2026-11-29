<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Entity;

/**
 * Сущность, тождественная по содержимому (файл: sha256 + размер, ARCH 3.12): копия уже известного модулю
 * файла (вложение в чат копирует файл в папку чата) получает GUID оригинала, а не новый — без дублей.
 */
interface ContentAddressedHandler extends EntityHandler
{
    /** @return list<int> другие локальные сущности с тем же содержимым */
    public function sameContent(int $localId): array;
}
