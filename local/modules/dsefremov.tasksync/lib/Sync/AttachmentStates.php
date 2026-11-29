<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Sync;

use Dsefremov\Tasksync\Entity\File\FileHandler;
use Dsefremov\Tasksync\Queue\SqlFileJobs;

/**
 * Состояние вложения сообщения на получателе, пока файла нет на Диске (этап 4, п. 1; ADR-019, ADR-022):
 *  - pending — задание скачивания ждёт: сообщение ждёт его в waiting_dep (без попыток), будит закрытие задания;
 *  - missing — задание dead, файл отклонён (больше лимита) или конверт файла не приходил: сообщение публикуется
 *    без вложения, с пометкой в тексте и сигналом.
 */
final class AttachmentStates
{
    public function __construct(private readonly Node $node) {}

    /** @return array{state: 'pending'|'missing', name: string, reason: string} */
    public function __invoke(string $guid): array
    {
        $guid = $this->node->registry->canonical($guid);
        $job = $this->node->fileJobs->find($guid);
        $name = $this->node->fileJobs->name($guid) ?? $guid;
        if ($job !== null && $job['status'] === SqlFileJobs::PENDING) {
            return ['state' => 'pending', 'name' => $name, 'reason' => 'файл ещё качается'];
        }
        if ($job !== null) {
            return ['state' => 'missing', 'name' => $name, 'reason' => 'скачивание не удалось (' . mb_substr((string) $job['error'], 0, 120) . ')'];
        }
        $seen = $this->node->inbox->latestForGuid($guid);
        if ($seen !== null) {
            $title = \is_string($seen['result']['title'] ?? null) ? $seen['result']['title'] : $guid;
            $reason = ($seen['result']['code'] ?? null) === FileHandler::SIGNAL_TOO_LARGE
                ? 'больше лимита размера файла'
                : 'файл не принят (' . mb_substr(\is_string($seen['result']['error'] ?? null) ? $seen['result']['error'] : $seen['status'], 0, 120) . ')';

            return ['state' => 'missing', 'name' => $title, 'reason' => $reason];
        }

        return ['state' => 'missing', 'name' => $guid, 'reason' => 'файл не пришёл со второго стенда'];
    }
}
