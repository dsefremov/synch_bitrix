<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Queue;

use Dsefremov\Tasksync\Sync\CatchUp;
use Dsefremov\Tasksync\Sync\Node;

/**
 * Dead letter (ARCH.md 3.4, 3.13.8): записи outbox, исчерпавшие повторы (dead) или отклонённые получателем
 * (failed). Данные и API для админки (кнопки — этап 6): список с причиной, «повторить», «повторить всё по
 * фильтру», «закрыть без повтора» с комментарием. Повтор — новая запись с текущим состоянием сущности
 * (новый event_id; op_key защищает от повторного применения уже применённого, ARCH 3.5), исходная — closed.
 */
final class DeadLetter
{
    public const STATUSES = [SqlOutbox::DEAD, SqlOutbox::FAILED];

    public function __construct(private readonly Node $node) {}

    /**
     * @param string|null $status dead|failed|closed; null — dead и failed
     *
     * @return list<array{id: int, seq: int|null, entity_type: string, guid: string, op: string, status: string, attempts: int, error: string|null, updated_at: int}>
     */
    public function list(?string $entityType = null, ?string $status = null, int $limit = 500): array
    {
        return $this->node->outbox->byStatus($status === null ? self::STATUSES : [$status], $entityType, $limit);
    }

    /** @return int ID новой записи outbox */
    public function retry(int $id): int
    {
        return $this->node->db->transaction(function () use ($id): int {
            $row = $this->node->outbox->row($id);
            if ($row === null || !\in_array($row['status'], self::STATUSES, true)) {
                throw new \InvalidArgumentException(sprintf('outbox #%d не в dead letter', $id));
            }
            $now = $this->node->now();
            $this->node->outbox->close($id, 'повторено вручную', $now);
            $this->node->dirty->remove($row['guid']);
            $newId = (new CatchUp($this->node))->enqueueCurrent($row['entity_type'], $row['guid'], $now);

            return $newId ?? throw new \RuntimeException(sprintf('сущность %s %s не найдена в реестре', $row['entity_type'], $row['guid']));
        });
    }

    /** @return int сколько повторено */
    public function retryAll(?string $entityType = null, ?string $status = null): int
    {
        $n = 0;
        foreach ($this->list($entityType, $status, 100_000) as $row) {
            $this->retry($row['id']);
            ++$n;
        }

        return $n;
    }

    /** Закрыть без повтора: GUID остаётся в списке сверки, запись хранится 30 суток */
    public function close(int $id, string $comment): void
    {
        $row = $this->node->outbox->row($id);
        if ($row === null || !\in_array($row['status'], self::STATUSES, true)) {
            throw new \InvalidArgumentException(sprintf('outbox #%d не в dead letter', $id));
        }
        $this->node->outbox->close($id, 'закрыто без повтора: ' . $comment, $this->node->now());
    }
}
