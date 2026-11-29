<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Sync;

use Dsefremov\Tasksync\Clock\HlcClock;
use Dsefremov\Tasksync\Clock\TimeSource;
use Dsefremov\Tasksync\Conflict\FieldResolver;
use Dsefremov\Tasksync\Conflict\SqlConflictLog;
use Dsefremov\Tasksync\Db\Db;
use Dsefremov\Tasksync\Entity\HandlerRegistry;
use Dsefremov\Tasksync\Observe\SqlSignalLog;
use Dsefremov\Tasksync\Queue\SqlDirtyList;
use Dsefremov\Tasksync\Queue\SqlInbox;
use Dsefremov\Tasksync\Queue\SqlOutbox;
use Dsefremov\Tasksync\Registry\GuidRegistry;
use Dsefremov\Tasksync\Registry\SqlGuidRegistry;
use Dsefremov\Tasksync\State\SqlCursorStore;
use Dsefremov\Tasksync\State\SqlSetStore;
use Dsefremov\Tasksync\State\SqlStateStore;

/** Связка служб одного стенда; без Битрикс (портал даёт Db и обработчики) */
final class Node
{
    public readonly GuidRegistry $registry;
    public readonly SqlStateStore $state;
    public readonly SqlSetStore $sets;
    public readonly SqlCursorStore $cursors;
    public readonly SqlOutbox $outbox;
    public readonly SqlInbox $inbox;
    public readonly SqlConflictLog $conflicts;
    public readonly FieldResolver $resolver;
    public readonly HlcClock $clock;
    public readonly SqlSignalLog $signalLog;
    public readonly SqlDirtyList $dirty;
    /** @var list<string> сигналы этого процесса (для вывода CLI и журнала портала) */
    public array $signals = [];
    /** @var (callable(string, string): void)|null приёмник сигналов портала (AddMessage2Log) */
    public $signalSink = null;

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
        $this->sets = new SqlSetStore($db);
        $this->cursors = new SqlCursorStore($db);
        $this->outbox = new SqlOutbox($db);
        $this->inbox = new SqlInbox($db);
        $this->conflicts = new SqlConflictLog($db);
        $this->resolver = new FieldResolver($primaryNode);
        $this->signalLog = new SqlSignalLog($db);
        $this->dirty = new SqlDirtyList($db);
        $this->clock = new HlcClock($nodeId, $time, onSkew: function (int $aheadMs): void {
            $this->signal(SqlSignalLog::CLOCK_SKEW, sprintf('часы пира впереди на %+d мс (нужен NTP)', $aheadMs));
        });
    }

    public function now(): int
    {
        return intdiv($this->time->nowMs(), 1000);
    }

    /** Сигнал администратору: таблица b_tasksync_signal + журнал портала (ARCH.md 3.11) */
    public function signal(string $code, string $message): void
    {
        $this->signalLog->write($code, $message, $this->now());
        if ($this->signalSink !== null) {
            ($this->signalSink)($code, $message);
        }
        $this->signals[] = $code . ': ' . $message;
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
