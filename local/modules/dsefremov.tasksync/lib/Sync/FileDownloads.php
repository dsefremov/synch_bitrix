<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Sync;

use Dsefremov\Tasksync\Entity\DeferredContentHandler;
use Dsefremov\Tasksync\Entity\File\FetchUnavailableException;
use Dsefremov\Tasksync\Entity\File\FileHandler;
use Dsefremov\Tasksync\Entity\PermanentApplyException;
use Dsefremov\Tasksync\Queue\Backoff;
use Dsefremov\Tasksync\Queue\SqlDirtyList;
use Dsefremov\Tasksync\Queue\SqlOutbox;
use Dsefremov\Tasksync\State\SyncState;

/**
 * Очередь скачивания файлов (ADR-022), выполняется воркером получателя после коммита приёма:
 *   1. поток во временный файл по подписанной ссылке, проверка размера и sha256 — вне транзакции БД;
 *   2. короткая транзакция: файл на Диск (новый или новая версия), привязка GUID, поздние ссылки вложений
 *      задач (resolveLateRefs), отпечаток состояния — без эха.
 * Ошибки: пир недоступен (сеть, 5xx, 429) — ждать без расхода попыток, через 7 дней dead (ADR-019);
 * прочие (sha256 не сошёлся, 4xx) — повтор с растущей паузой, после maxAttempts dead (ADR-012).
 * dead — сигнал file_download_dead и GUID в список сверки (уровень 1).
 */
final class FileDownloads
{
    public const SIGNAL_DEAD = 'file_download_dead';

    /** @var list<string> */
    public array $log = [];

    public function __construct(
        private readonly Node $node,
        private readonly Backoff $backoff = new Backoff(),
        private readonly int $batchSize = 5,
    ) {}

    /** @return array{done: int, retry: int, dead: int} */
    public function run(): array
    {
        $stats = ['done' => 0, 'retry' => 0, 'dead' => 0];
        if (!$this->node->handlers->has(FileHandler::TYPE)) {
            return $stats;
        }
        $handler = $this->node->handlers->get(FileHandler::TYPE);
        if (!$handler instanceof DeferredContentHandler) {
            return $stats;
        }
        foreach ($this->node->fileJobs->due($this->node->now(), $this->batchSize) as $job) {
            $stats[$this->runJob($handler, $job)]++;
        }

        return $stats;
    }

    /**
     * @param array{id: int, guid: string, local_id: int|null, fields: array<string, mixed>, attempts: int, created_at: int} $job
     *
     * @return 'done'|'retry'|'dead'
     */
    private function runJob(DeferredContentHandler $handler, array $job): string
    {
        $now = $this->node->now();
        $name = \is_string($job['fields']['NAME'] ?? null) ? $job['fields']['NAME'] : $job['guid'];
        $tmp = null;
        try {
            $tmp = $handler->fetchVerified($job['guid'], $job['fields']); // вне транзакции
            $peak = memory_get_peak_usage(true);
            $this->node->db->transaction(function () use ($handler, $job, $tmp): void {
                SyncContext::applying(function () use ($handler, $job, $tmp): void {
                    $this->attach($handler, $job, $tmp);
                });
            });
            $this->log[] = sprintf('файл «%s» (%s, %d байт) скачан потоком и прикреплён; пик памяти процесса %.1f МБ', $name, $job['guid'], (int) filesize($tmp), $peak / 1048576);

            return 'done';
        } catch (FetchUnavailableException $e) {
            if ($now - $job['created_at'] > SqlOutbox::WAITING_MAX_SECONDS) {
                return $this->dead($job, $name, 'пир недоступен дольше 7 дней: ' . $e->getMessage(), $job['attempts'], $now);
            }
            // попытки не расходуются (ADR-019); пауза растёт с числом прежних ошибок, но не больше часа
            $this->node->fileJobs->retry($job['id'], $job['attempts'], $now + $this->backoff->delaySeconds($job['attempts'] + 1), $e->getMessage(), $now);
            $this->log[] = sprintf('файл «%s»: %s — ждём, попытки не расходуются', $name, $e->getMessage());

            return 'retry';
        } catch (PermanentApplyException $e) {
            $this->node->signal($e->signalCode, $e->getMessage());

            return $this->dead($job, $name, $e->getMessage(), $job['attempts'], $now, signal: false);
        } catch (\Throwable $e) {
            $attempts = $job['attempts'] + 1;
            if ($this->backoff->exhausted($attempts)) {
                return $this->dead($job, $name, $e->getMessage(), $attempts, $now);
            }
            $this->node->fileJobs->retry($job['id'], $attempts, $now + $this->backoff->delaySeconds($attempts), $e->getMessage(), $now);
            $this->log[] = sprintf('файл «%s»: попытка %d — %s', $name, $attempts, $e->getMessage());

            return 'retry';
        } finally {
            if ($tmp !== null) {
                @unlink($tmp);
            }
        }
    }

    /** @param array{id: int, guid: string, local_id: int|null, fields: array<string, mixed>, attempts: int, created_at: int} $job */
    private function attach(DeferredContentHandler $handler, array $job, string $tmp): void
    {
        $guid = $this->node->registry->canonical($job['guid']);
        $record = $this->node->registry->findByGuid($guid);
        $known = $record !== null && $record->localId !== null && !$record->isDeleted() && $handler->snapshot($record->localId) !== null
            ? $record->localId : null;
        if ($job['local_id'] === null && $known !== null && !$handler->contentDiffers($known, $job['fields'])) {
            $localId = $known; // пока качали, GUID уже связан с тем же содержимым
        } else {
            $localId = $handler->attach($job['local_id'] ?? $known, $job['fields'], $tmp);
            if ($record === null) {
                $this->node->registry->bind($guid, FileHandler::TYPE, $localId, $this->node->peerNodeId);
            } elseif ($record->localId !== $localId) {
                $this->node->registry->relink($guid, $localId);
            }
        }
        (new NodeRefs($this->node))->rememberLineage($guid, FileHandler::TYPE, $localId); // ADR-032
        $after = $handler->snapshot($localId);
        if ($after !== null) {
            $state = $this->node->state->get($guid);
            $this->node->state->save($guid, new SyncState($state->localVersion, $state->peerVersionSeen, ChangeRecorder::fingerprint($after)));
        }
        (new Receiver($this->node))->resolveLateRefs($guid);
        $this->node->fileJobs->done($job['id']);
        $this->node->bumpDepsEpoch(); // сообщения, ждущие это вложение у пира, проснутся (этап 4, п. 1)
    }

    /**
     * @param array{id: int, guid: string, local_id: int|null, fields: array<string, mixed>, attempts: int, created_at: int} $job
     *
     * @return 'dead'
     */
    private function dead(array $job, string $name, string $error, int $attempts, int $now, bool $signal = true): string
    {
        $this->node->fileJobs->dead($job['id'], $attempts, $error, $now);
        $this->node->bumpDepsEpoch(); // ждущие сообщения опубликуются без вложения, с пометкой
        $this->node->dirty->add($job['guid'], FileHandler::TYPE, SqlDirtyList::REASON_DEAD, $now);
        if ($signal) {
            $this->node->signal(self::SIGNAL_DEAD, sprintf('файл «%s» (%s) не скачан (%d попыток): %s; задача и сообщения — без него, GUID в списке сверки', $name, $job['guid'], $attempts, $error));
        }
        $this->log[] = sprintf('файл «%s»: dead — %s', $name, $error);

        return 'dead';
    }
}
