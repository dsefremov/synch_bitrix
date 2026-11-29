<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Entity;

/**
 * Сущность, содержимое которой качается отдельно от конверта (файл, ADR-022). Конверт применяется без
 * содержимого: получатель только ставит задание в очередь (SqlFileJobs). Воркер после коммита качает
 * содержимое потоком во временный файл (fetchVerified, вне транзакции БД), затем в короткой транзакции
 * прикрепляет (attach) и связывает GUID.
 */
interface DeferredContentHandler extends EntityHandler
{
    /**
     * Проверки до постановки в очередь (лимит размера).
     *
     * @param array<string, mixed> $fields
     *
     * @throws PermanentApplyException повтор не поможет — конверт failed, сигнал
     */
    public function admit(string $guid, array $fields): void;

    /**
     * Содержимое локальной сущности не то, что во входящих полях, — нужна загрузка новой версии.
     *
     * @param array<string, mixed> $fields
     */
    public function contentDiffers(int $localId, array $fields): bool;

    /**
     * Скачать содержимое во временный файл и проверить размер и sha256. Вызывается вне транзакции.
     *
     * @param array<string, mixed> $fields
     *
     * @return string путь к проверенному временному файлу (удаляет вызывающий)
     *
     * @throws \Dsefremov\Tasksync\Entity\File\FetchUnavailableException пир недоступен — ждать без расхода попыток
     * @throws \RuntimeException прочие ошибки — повтор с расходом попытки
     */
    public function fetchVerified(string $guid, array $fields): string;

    /**
     * Записать проверенное содержимое: новая сущность ($localId = null) или новая версия существующей.
     *
     * @param array<string, mixed> $fields
     *
     * @return int локальный ID
     */
    public function attach(?int $localId, array $fields, string $verifiedPath): int;
}
