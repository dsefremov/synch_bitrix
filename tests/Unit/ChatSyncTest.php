<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Tests\Unit;

use Dsefremov\Tasksync\Entity\Chat\ChatMessageHandler;
use Dsefremov\Tasksync\Entity\Task\TaskHandler;
use Dsefremov\Tasksync\Entity\User\UserHandler;
use Dsefremov\Tasksync\Tests\Support\Pair;
use PHPUnit\Framework\TestCase;

/** #24: сообщения чата задачи (ADR-006/007) */
final class ChatSyncTest extends TestCase
{
    private Pair $p;
    private int $ivanA;
    private int $taskA;
    private int $taskB;

    protected function setUp(): void
    {
        $this->p = new Pair();
        $this->ivanA = $this->p->a->users->add('ivan', 'ivan@corp.test');
        $this->taskA = $this->p->a->tasks->add(['TITLE' => 'с чатом', 'CREATED_BY' => 1, 'RESPONSIBLE_ID' => $this->ivanA]);
        $this->p->sync();
        $this->taskB = (int) $this->p->b->localIdOf($this->p->a->guidOf($this->taskA, TaskHandler::TYPE));
    }

    public function testMessageKeepsAuthorDateAndGuidMarker(): void
    {
        $msgA = $this->p->a->chat->post($this->taskA, $this->ivanA, 'Сервер заказан', '2026-11-26T07:15:00+00:00');
        $this->p->sync();

        $ivanB = (int) $this->p->b->localIdOf($this->p->a->guidOf($this->ivanA, UserHandler::TYPE));
        self::assertSame([[$ivanB, 'Сервер заказан', '2026-11-26T07:15:00+00:00']], $this->p->b->chat->visible($this->taskB), 'автор — сопоставленный по GUID, дата исходная');
        $guid = $this->p->a->guidOf($msgA, ChatMessageHandler::TYPE);
        $msgB = (int) $this->p->b->localIdOf($guid);
        self::assertSame($guid, $this->p->b->chat->rows[$msgB]['MARKER'], 'PARAMS[TASKSYNC_GUID]');
        self::assertNull($this->p->a->chat->rows[$msgA]['MARKER'], 'у своего сообщения метки нет');
        $calls = $this->p->toA->calls + $this->p->toB->calls;
        $this->p->sync();
        self::assertSame($calls, $this->p->toA->calls + $this->p->toB->calls, 'эха нет');
        self::assertCount(1, $this->p->a->chat->rows);
    }

    public function testSystemMessagesAreNotSynced(): void
    {
        $this->p->a->chat->system($this->taskA, 'Иван изменил крайний срок');
        $this->p->sync();
        self::assertSame([], $this->p->b->chat->rows);
        self::assertNotContains(ChatMessageHandler::TYPE, array_column($this->p->a->node->db->fetchAll('SELECT ENTITY_TYPE FROM b_tasksync_outbox'), 'ENTITY_TYPE'));
    }

    public function testAuthorBecomesParticipantFirstAndChangeGoesBack(): void
    {
        // на A Олег пишет в чат как участник; на B он ещё не участник этой задачи
        $olegA = $this->p->a->users->add('oleg', 'oleg@corp.test');
        $this->p->a->tasks->update($this->taskA, ['AUDITORS' => [$olegA]]);
        $this->p->sync();
        $olegB = (int) $this->p->b->localIdOf($this->p->a->guidOf($olegA, UserHandler::TYPE));
        $this->p->b->tasks->rows[$this->taskB]['AUDITORS'] = []; // расхождение (правка мимо событий)

        $this->p->a->chat->post($this->taskA, $olegA, 'Олег: беру');
        $this->p->sync();
        self::assertContains($olegB, (array) $this->p->b->tasks->rows[$this->taskB]['AUDITORS'], 'сначала наблюдатель');
        self::assertSame([[$olegB, 'Олег: беру', '2026-11-29T10:15:00+00:00']], $this->p->b->chat->visible($this->taskB), 'потом сообщение — без SKIP_USER_CHECK');
        self::assertSame([$olegA], $this->p->a->tasks->rows[$this->taskA]['AUDITORS'], 'изменение участников ушло обратно и сошлось');
        self::assertSame([], $this->p->b->node->signalLog->recent(10, 'outbox_dead'));
    }

    public function testEditAndDeleteBothWays(): void
    {
        $msgA = $this->p->a->chat->post($this->taskA, $this->ivanA, 'черновик');
        $this->p->sync();
        $msgB = (int) $this->p->b->localIdOf($this->p->a->guidOf($msgA, ChatMessageHandler::TYPE));

        $this->p->advance(5);
        $this->p->b->chat->update($msgB, 'исправлено на B');
        $this->p->sync();
        self::assertSame('исправлено на B', $this->p->a->chat->rows[$msgA]['MESSAGE']);
        self::assertSame('2026-11-29T10:15:00+00:00', $this->p->a->chat->rows[$msgA]['DATE'], 'дата не меняется');

        $this->p->advance(5);
        $this->p->a->chat->delete($msgA);
        $this->p->sync();
        self::assertTrue($this->p->b->chat->rows[$msgB]['DELETED'], 'удаление дошло');
        self::assertSame([], $this->p->b->chat->visible($this->taskB));
        self::assertTrue((bool) $this->p->b->node->registry->findByGuid($this->p->a->guidOf($msgA, ChatMessageHandler::TYPE))?->isDeleted());
    }

    public function testRedeliveryAfterCrashFindsMessageByMarker(): void
    {
        $handler = $this->p->b->node->handlers->get(ChatMessageHandler::TYPE);
        self::assertInstanceOf(ChatMessageHandler::class, $handler);
        $fields = ['TASK' => $this->p->a->guidOf($this->taskA, TaskHandler::TYPE), 'AUTHOR' => $this->p->a->guidOf(1, UserHandler::TYPE), 'MESSAGE' => 'один раз', 'DATE' => '2026-11-29T10:15:00+00:00'];
        $guid = '7d0a1c2e-3b4f-4a5b-8c6d-7e8f9a0b1c2d';
        $first = $handler->applyNew($guid, $fields);
        self::assertSame($first, $handler->applyNew($guid, $fields), 'по метке — то же сообщение');
        self::assertCount(1, $this->p->b->chat->rows);
    }
}
