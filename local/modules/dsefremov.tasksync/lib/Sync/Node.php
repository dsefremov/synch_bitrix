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
use Dsefremov\Tasksync\Queue\SqlFileJobs;
use Dsefremov\Tasksync\Queue\SqlInbox;
use Dsefremov\Tasksync\Queue\SqlOutbox;
use Dsefremov\Tasksync\Registry\GuidRegistry;
use Dsefremov\Tasksync\Registry\SqlGuidRegistry;
use Dsefremov\Tasksync\State\SqlCursorStore;
use Dsefremov\Tasksync\State\SqlOwnerStore;
use Dsefremov\Tasksync\State\SqlSetStore;
use Dsefremov\Tasksync\State\SqlStateStore;

/** Связка служб одного стенда; без Битрикс (портал даёт Db и обработчики) */
final class Node
{
    public const DEPS_EPOCH = 'deps_epoch';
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
    public readonly SqlFileJobs $fileJobs;
    public readonly SqlOwnerStore $owners;
    /** происхождение файлов Диска (ADR-032): копия при прикреплении получает GUID исходника */
    public readonly \Dsefremov\Tasksync\State\SqlFileLineage $fileLineage;
    public readonly \Dsefremov\Tasksync\Initial\SqlInitialStore $initial;
    /** срок хранения и лимит outbox (#28); портал задаёт из опций модуля */
    public \Dsefremov\Tasksync\Queue\OutboxLimits $limits;
    /** метка эпохи вне БД (#29): портал — файл в upload; null — только обнаружение пиром */
    public ?EpochMarker $epochMarker = null;
    /** через сколько секунд ожидания зависимости получатель запрашивает её у пира (#28; опция dependency_request_minutes) */
    public int $dependencyRequestAfter = DependencyRequests::DEFAULT_AFTER_SECONDS;
    /** @var list<string> сигналы этого процесса (для вывода CLI и журнала портала) */
    public array $signals = [];
    /** @var (callable(string, string): void)|null приёмник сигналов портала (AddMessage2Log) */
    public $signalSink = null;
    /**
     * Применение входящего от имени пользователя (ADR-018): ID автора изменения, если он известен по GUID,
     * иначе null — адаптер берёт технического пользователя (опция tech_user_id). Ядро — без обёртки.
     *
     * @var (\Closure(?int, \Closure(): array<string, mixed>): array<string, mixed>)|null
     */
    public ?\Closure $actAs = null;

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
        $this->owners = new SqlOwnerStore($db);
        $this->fileLineage = new \Dsefremov\Tasksync\State\SqlFileLineage($db);
        $this->initial = new \Dsefremov\Tasksync\Initial\SqlInitialStore($db);
        $this->cursors = new SqlCursorStore($db);
        $this->outbox = new SqlOutbox($db);
        $this->inbox = new SqlInbox($db);
        $this->conflicts = new SqlConflictLog($db);
        $this->resolver = new FieldResolver($primaryNode);
        $this->signalLog = new SqlSignalLog($db);
        $this->dirty = new SqlDirtyList($db);
        $this->fileJobs = new SqlFileJobs($db);
        $this->limits = new \Dsefremov\Tasksync\Queue\OutboxLimits();
        $this->clock = new HlcClock($nodeId, $time, onSkew: function (int $aheadMs): void {
            $this->signal(SqlSignalLog::CLOCK_SKEW, sprintf('часы пира %s на %d мс (нужен NTP)', $aheadMs > 0 ? 'впереди' : 'отстают', abs($aheadMs)));
        });
    }

    public function now(): int
    {
        return intdiv($this->time->nowMs(), 1000);
    }

    /** Здесь может появиться недостающая пиру зависимость: пир перепроверит ожидающие записи (ADR-019) */
    public function bumpDepsEpoch(): void
    {
        $this->cursors->next(self::DEPS_EPOCH);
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

    /**
     * Сигнал один раз на ключ (одно и то же расхождение не повторяется при каждой сверке).
     *
     * @return bool записан ли сигнал сейчас
     */
    public function signalOnce(string $key, string $code, string $message): bool
    {
        $name = 'once:' . substr(hash('sha256', $code . '|' . $key), 0, 32);
        if ($this->cursors->get($name) !== 0) {
            return false;
        }
        $this->cursors->set($name, $this->now());
        $this->signal($code, $message);

        return true;
    }

    /** Имя курсора узла: applied_seq:b24b и т.п. */
    public static function cursor(string $name, string $node): string
    {
        return $name . ':' . $node;
    }
}
