<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Tests\Support;

use Dsefremov\Tasksync\Db\PdoDb;
use Dsefremov\Tasksync\Entity\HandlerRegistry;
use Dsefremov\Tasksync\Entity\Stub\NoteHandler;
use Dsefremov\Tasksync\Entity\Stub\NoteStore;
use Dsefremov\Tasksync\Sync\ChangeRecorder;
use Dsefremov\Tasksync\Sync\Node;
use Dsefremov\Tasksync\Sync\Receiver;

/** Стенд в памяти: своя БД SQLite, заметки-заглушки, обработчик событий «как в портале» */
final class TestNode
{
    public readonly PdoDb $db;
    public readonly NoteStore $notes;
    public readonly Node $node;
    public readonly ChangeRecorder $recorder;
    public readonly Receiver $receiver;
    /** @var list<string> итоги ChangeRecorder на каждое событие */
    public array $events = [];

    public function __construct(string $nodeId, string $peerId, public readonly FakeTime $time, string $primary = 'b24a')
    {
        $this->db = SqliteSchema::create();
        $this->notes = new NoteStore($this->db);
        $this->notes->ensureTable();
        $handlers = new HandlerRegistry();
        $handlers->register(new NoteHandler($this->notes));
        $this->node = new Node($this->db, $nodeId, $peerId, $primary, $handlers, $time);
        $this->recorder = new ChangeRecorder($this->node);
        $this->receiver = new Receiver($this->node);
        $this->notes->listen(function (string $op, int $id): void {
            $this->events[] = $this->recorder->onLocalChange(NoteHandler::TYPE, $id, match ($op) {
                'delete' => 'delete',
                'restore' => 'restore',
                default => 'upsert',
            });
        });
    }

    public function guidOf(int $localId): string
    {
        $record = $this->node->registry->findByLocal(NoteHandler::TYPE, $localId);
        if ($record === null) {
            throw new \RuntimeException('нет в реестре');
        }

        return $record->guid;
    }

    public function localIdOf(string $guid): ?int
    {
        return $this->node->registry->findByGuid($guid)?->localId;
    }

    /** @return array<string, int> */
    public function outboxStats(): array
    {
        return $this->node->outbox->countByStatus();
    }
}
