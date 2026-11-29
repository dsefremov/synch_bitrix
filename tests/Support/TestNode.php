<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Tests\Support;

use Dsefremov\Tasksync\Db\PdoDb;
use Dsefremov\Tasksync\Entity\AutocreateLimit;
use Dsefremov\Tasksync\Entity\Chat\ChatMessageHandler;
use Dsefremov\Tasksync\Entity\Checklist\ChecklistHandler;
use Dsefremov\Tasksync\Entity\Checklist\ChecklistReconciler;
use Dsefremov\Tasksync\Entity\File\FileHandler;
use Dsefremov\Tasksync\Entity\Group\GroupHandler;
use Dsefremov\Tasksync\Entity\HandlerRegistry;
use Dsefremov\Tasksync\Entity\Stub\NoteHandler;
use Dsefremov\Tasksync\Entity\Stub\NoteStore;
use Dsefremov\Tasksync\Entity\Task\TaskHandler;
use Dsefremov\Tasksync\Entity\User\UserHandler;
use Dsefremov\Tasksync\Sync\ChangeRecorder;
use Dsefremov\Tasksync\Sync\Node;
use Dsefremov\Tasksync\Sync\NodeRefs;
use Dsefremov\Tasksync\Sync\Receiver;
use Dsefremov\Tasksync\Sync\SyncContext;
use Dsefremov\Tasksync\Transport\PeerClient;
use Dsefremov\Tasksync\Transport\PeerFileFetcher;

/** Стенд в памяти: своя БД SQLite, заметки-заглушки, обработчик событий «как в портале» */
final class TestNode
{
    public readonly PdoDb $db;
    public readonly NoteStore $notes;
    public readonly Node $node;
    public readonly ChangeRecorder $recorder;
    public readonly Receiver $receiver;
    public readonly FakeUsers $users;
    public readonly FakeGroups $groups;
    public readonly FakeTasks $tasks;
    public readonly AutocreateLimit $userLimit;
    public readonly FakeChecklists $checklists;
    public readonly FakeChat $chat;
    public readonly FakeFiles $files;
    /** клиент к пиру для скачивания файлов (ставит Pair) */
    public ?\Dsefremov\Tasksync\Transport\PeerClient $peerClient = null;
    public readonly ChecklistReconciler $checklistReconciler;
    public readonly FakeReminders $reminders;
    public readonly \Dsefremov\Tasksync\Entity\Reminder\ReminderWatch $reminderWatch;
    public const TECH_USER_ID = 1;

    /** @var list<string> итоги ChangeRecorder на каждое событие */
    public array $events = [];

    public function __construct(string $nodeId, string $peerId, public readonly FakeTime $time, string $primary = 'b24a', int $userLimit = AutocreateLimit::DEFAULT_LIMIT, int $fileLimit = FileHandler::DEFAULT_MAX_BYTES)
    {
        $this->db = SqliteSchema::create();
        $this->notes = new NoteStore($this->db);
        $this->notes->ensureTable();
        $handlers = new HandlerRegistry();
        $handlers->register(new NoteHandler($this->notes));
        $this->node = new Node($this->db, $nodeId, $peerId, $primary, $handlers, $time);
        $this->recorder = new ChangeRecorder($this->node);
        $this->receiver = new Receiver($this->node);
        // задачи, пользователи и группы (#20–#22): обработчики регистрируются после узла — им нужен реестр
        $this->users = new FakeUsers();
        $this->users->add('admin', 'admin@' . $nodeId . '.test');
        $this->groups = new FakeGroups();
        $this->tasks = new FakeTasks();
        $refs = new NodeRefs($this->node);
        $this->userLimit = new AutocreateLimit($this->node->cursors, 'user', $userLimit, $this->node->bumpDepsEpoch(...));
        $handlers->register(new UserHandler($this->users, $this->userLimit));
        $handlers->register(new GroupHandler($this->groups, $refs));
        $handlers->register(new TaskHandler($this->tasks, $refs));
        $this->checklists = new FakeChecklists();
        $handlers->register(new ChecklistHandler($this->checklists, $refs, $this->node->owners, function (string $key, string $message): void {
            $this->node->signalOnce($key, ChecklistHandler::SIGNAL_PARENT_CHANGED, $message);
        }));
        $this->files = new FakeFiles();
        $handlers->register(new FileHandler($this->files, new PeerFileFetcher(
            fn(): PeerClient => $this->peerClient ?? throw new \RuntimeException('нет клиента пира'),
            fn(): int => intdiv($this->time->ms, 1000),
        ), $fileLimit));
        $this->reminders = new FakeReminders();
        $reminderSets = new \Dsefremov\Tasksync\State\SqlReminderSets($this->db);
        $handlers->register(new \Dsefremov\Tasksync\Entity\Reminder\ReminderHandler($this->reminders, $reminderSets, $refs));
        $this->chat = new FakeChat($this->tasks, $this->files);
        $handlers->register(new ChatMessageHandler($this->chat, $this->tasks, $refs, $this->node->owners, (new \Dsefremov\Tasksync\Sync\AttachmentStates($this->node))(...), $this->node->signal(...)));
        // как im:OnAfterMessagesAdd/Update/Delete: только чат задачи, системные — мимо
        $this->chat->listen(function (string $op, int $id, array $m): void {
            /** @var array{AUTHOR_ID: int, SYSTEM: bool} $m */
            if (!$m['SYSTEM'] && $m['AUTHOR_ID'] > 0) {
                $this->events[] = $this->recorder->onLocalChange(ChatMessageHandler::TYPE, $id, $op === 'delete' ? 'delete' : 'upsert', $m['AUTHOR_ID']);
            }
        });
        $this->checklistReconciler = new ChecklistReconciler($this->node, $this->recorder, $this->checklists, $this->node->owners);
        $this->reminderWatch = new \Dsefremov\Tasksync\Entity\Reminder\ReminderWatch($this->node, $this->recorder, $this->reminders, $reminderSets);
        // как на портале: событие пункта — быстрый путь, активность задачи — сверка (ловит удаления)
        $this->checklists->listen(
            function (string $op, int $id): void {
                $this->events[] = $this->recorder->onLocalChange(ChecklistHandler::TYPE, $id, 'upsert', $this->tasks->currentUser);
            },
            function (int $taskId): void {
                if (!SyncContext::isApplying()) {
                    $this->checklistReconciler->reconcile($taskId, $this->tasks->currentUser);
                }
            },
        );
        // как socialnetwork OnSocNetGroupUpdate / OnSocNetUserToGroup*: только группы, известные модулю (ADR-033)
        $this->groups->listen(function (int $id): void {
            if (!SyncContext::isApplying() && $this->node->registry->findByLocal(GroupHandler::TYPE, $id) !== null) {
                $this->events[] = $this->recorder->onLocalChange(GroupHandler::TYPE, $id, 'upsert', $this->tasks->currentUser);
            }
        });
        $this->tasks->listen(function (string $op, int $id): void {
            $this->events[] = $this->recorder->onLocalChange(TaskHandler::TYPE, $id, match ($op) {
                'delete' => 'delete',
                'restore' => 'restore',
                default => 'upsert',
            }, $this->tasks->currentUser);
        });
        // как ActingUser на портале: автор изменения, иначе технический пользователь (ADR-018)
        $this->node->actAs = function (?int $userId, \Closure $apply): array {
            /** @var \Closure(): array<string, mixed> $apply */
            $previous = $this->tasks->currentUser;
            $this->tasks->currentUser = $userId ?? self::TECH_USER_ID;
            try {
                return $apply();
            } finally {
                $this->tasks->currentUser = $previous;
            }
        };
        $this->notes->listen(function (string $op, int $id): void {
            $this->events[] = $this->recorder->onLocalChange(NoteHandler::TYPE, $id, match ($op) {
                'delete' => 'delete',
                'restore' => 'restore',
                default => 'upsert',
            });
        });
    }

    public function guidOf(int $localId, string $type = NoteHandler::TYPE): string
    {
        $record = $this->node->registry->findByLocal($type, $localId);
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
