<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Sync;

use Dsefremov\Tasksync\Clock\HlcClock;
use Dsefremov\Tasksync\Clock\TimeSource;
use Dsefremov\Tasksync\Conflict\FieldResolver;
use Dsefremov\Tasksync\Conflict\SqlConflictLog;
use Dsefremov\Tasksync\Db\Db;
use Dsefremov\Tasksync\Entity\HandlerRegistry;
use Dsefremov\Tasksync\Queue\SqlInbox;
use Dsefremov\Tasksync\Queue\SqlOutbox;
use Dsefremov\Tasksync\Registry\GuidRegistry;
use Dsefremov\Tasksync\Registry\SqlGuidRegistry;
use Dsefremov\Tasksync\State\SqlCursorStore;
use Dsefremov\Tasksync\State\SqlStateStore;

/** Связка служб одного стенда; без Битрикс (портал даёт Db и обработчики) */
final class Node
{
    public readonly GuidRegistry $registry;
    public readonly SqlStateStore $state;
    public readonly SqlCursorStore $cursors;
    public readonly SqlOutbox $outbox;
    public readonly SqlInbox $inbox;
    public readonly SqlConflictLog $conflicts;
    public readonly FieldResolver $resolver;
    public readonly HlcClock $clock;
    /** @var list<string> сигналы для админки (расхождение часов и т.п.), этап 2 — только журнал */
    public array $signals = [];

    public function __construct(
        public readonly Db $db,
        public readonly string $nodeId,
        public readonly string $peerNodeId,
        public readonly string $primaryNode,
        public readonly HandlerRegistry $handlers,
        public readonly TimeSource $time,
    ) {
        $this->registry = new SqlGuidRegistry($db);
        $this->state = new SqlStateStore($db);
        $this->cursors = new SqlCursorStore($db);
        $this->outbox = new SqlOutbox($db);
        $this->inbox = new SqlInbox($db);
        $this->conflicts = new SqlConflictLog($db);
        $this->resolver = new FieldResolver($primaryNode);
        $this->clock = new HlcClock($nodeId, $time, onSkew: function (int $aheadMs): void {
            $this->signal(sprintf('clock_skew %+d ms', $aheadMs));
        });
    }

    public function now(): int
    {
        return intdiv($this->time->nowMs(), 1000);
    }

    public function signal(string $message): void
    {
        $this->signals[] = $message;
        if (\count($this->signals) > 100) {
            array_shift($this->signals);
        }
    }

    /** Имя курсора узла: applied_seq:b24b и т.п. */
    public static function cursor(string $name, string $node): string
    {
        return $name . ':' . $node;
    }
}
