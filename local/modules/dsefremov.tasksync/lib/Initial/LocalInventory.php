<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Initial;

/**
 * Локальные ID сущностей стенда по типу — для простановки GUID и сопоставления первичной выгрузки (#26, #27).
 * Порядок — по возрастанию ID (чекпоинт LAST_ID); удалённые (корзина) не входят.
 */
interface LocalInventory
{
    /** @return list<int> */
    public function ids(string $entityType, int $afterId, int $limit): array;
}
