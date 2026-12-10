<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Sync;

use Dsefremov\Tasksync\Envelope\Envelope;
use Dsefremov\Tasksync\Queue\SqlDirtyList;

/**
 * Уровень 1 восстановления (#28, ARCH.md 3.13.3): по GUID из списка «грязных» (overflow — урезано хранением,
 * requested — запрос получателя) в outbox ставится текущее состояние: удалённые — delete по надгробию,
 * восстановленные — restore, прочие — upsert; снимок берётся при заморозке (3.13.1). Только когда пир на
 * связи (hello за последние 2 минуты) и в outbox есть место до лимита — иначе запись снова ушла бы на уровень 1.
 * dead сюда не входит: повтор — вручную через dead letter.
 */
final class CatchUp
{
    public const PEER_FRESH_SECONDS = 120;
    public const BATCH = 200;

    public function __construct(private readonly Node $node) {}

    /** @return int сколько GUID поставлено в outbox */
    public function run(): int
    {
        $now = $this->node->now();
        if ($this->node->cursors->get(Node::cursor('last_hello_from', $this->node->peerNodeId)) < $now - self::PEER_FRESH_SECONDS) {
            return 0;
        }
        $room = $this->node->limits->maxRows - $this->node->outbox->usage()['rows'];
        if ($room <= 0) {
            return 0;
        }
        $n = 0;
        foreach ($this->node->dirty->all(SqlDirtyList::AUTO, min($room, self::BATCH)) as $d) {
            $this->node->db->transaction(function () use ($d, $now, &$n): void {
                if ($this->enqueueCurrent($d['entity_type'], $d['guid'], $now) !== null) {
                    ++$n;
                }
                $this->node->dirty->remove($d['guid']);
            });
        }
        if ($n > 0) {
            // у пира появятся зависимости — записи, ждущие паузы после parked, повторить сейчас
            $this->node->outbox->wakeRetries();
        }

        return $n;
    }

    /** Поставить в outbox текущее состояние сущности; null — GUID не в реестре */
    public function enqueueCurrent(string $entityType, string $guid, int $now): ?int
    {
        $record = $this->node->registry->findByGuid($this->node->registry->canonical($guid));
        if ($record === null) {
            return null;
        }
        $op = match (true) {
            $record->isDeleted() => Envelope::OP_DELETE,
            $record->hlcRestored !== null => Envelope::OP_RESTORE,
            default => Envelope::OP_UPSERT,
        };

        return $this->node->outbox->enqueue($record->entityType, $record->guid, $op, $now);
    }
}
