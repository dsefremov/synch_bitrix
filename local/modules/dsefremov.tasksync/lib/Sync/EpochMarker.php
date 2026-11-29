<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Sync;

/**
 * Метка эпохи вне БД (на портале — файл в upload): эпоха и out_seq на момент последнего прогона. БД,
 * восстановленная из бэкапа, «моложе» метки — так стенд сам видит откат (ARCH 3.13.2). Секретов нет.
 */
interface EpochMarker
{
    /** @return array{epoch: int, out_seq: int}|null */
    public function read(): ?array;

    /** @param array{epoch: int, out_seq: int} $data */
    public function write(array $data): void;

    /** Стереть метку: удаление модуля и сброс тестового стенда — новая установка не должна выглядеть восстановлением */
    public function clear(): void;
}
