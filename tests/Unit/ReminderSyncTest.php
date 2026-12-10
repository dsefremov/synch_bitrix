<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Tests\Unit;

use Dsefremov\Tasksync\Entity\Reminder\ReminderHandler;
use Dsefremov\Tasksync\Entity\Task\TaskHandler;
use Dsefremov\Tasksync\Entity\User\UserHandler;
use Dsefremov\Tasksync\Tests\Support\Pair;
use PHPUnit\Framework\TestCase;

/** Напоминания пользователя в задаче по GUID задачи и пользователя (ADR-034) */
final class ReminderSyncTest extends TestCase
{
    private const AT = ['remindBy' => 'date', 'remindVia' => 'notification', 'recipient' => 'myself', 'nextRemindTs' => 1_900_000_000, 'rrule' => null, 'before' => null];
    private const BEFORE = ['remindBy' => 'deadline', 'remindVia' => 'email', 'recipient' => 'responsible', 'nextRemindTs' => 1_899_996_400, 'rrule' => null, 'before' => 3600];

    public function testCreateChangeDeleteBothWaysWithoutEcho(): void
    {
        $p = new Pair();
        $ivan = $p->a->users->add('ivan', 'ivan@corp.test');
        $t = $p->a->tasks->add(['TITLE' => 'с напоминаниями', 'CREATED_BY' => 1, 'RESPONSIBLE_ID' => $ivan]);
        $p->sync();
        $tB = (int) $p->b->localIdOf($p->a->guidOf($t, TaskHandler::TYPE));
        $ivanB = (int) $p->b->localIdOf($p->a->guidOf($ivan, UserHandler::TYPE));

        // создание на A: событие только у добавления, но набор находит наблюдение
        $p->a->reminders->set($t, $ivan, [self::AT, self::BEFORE]);
        $p->sync();
        self::assertSame($this->norm([self::AT, self::BEFORE]), $p->b->reminders->items($tB, $ivanB), 'по GUID задачи и пользователя');
        self::assertSame(1_900_000_000, $p->b->reminders->items($tB, $ivanB)[0]['nextRemindTs'] ?? $p->b->reminders->items($tB, $ivanB)[1]['nextRemindTs']);
        $sentA = \count($p->a->db->fetchAll("SELECT 1 FROM b_tasksync_outbox WHERE ENTITY_TYPE = 'reminder'"));
        $sentB = \count($p->b->db->fetchAll("SELECT 1 FROM b_tasksync_outbox WHERE ENTITY_TYPE = 'reminder'"));
        self::assertSame([1, 0], [$sentA, $sentB], 'применение на B не вернулось эхом');

        // правка на B (без события): одно напоминание убрано, время другого сменилось
        $p->advance(5);
        $p->b->reminders->set($tB, $ivanB, [['nextRemindTs' => 1_900_003_600] + self::AT]);
        $p->sync();
        self::assertSame($this->norm([['nextRemindTs' => 1_900_003_600] + self::AT]), $p->a->reminders->items($t, $ivan));

        // удаление на A: напоминаний у пары не осталось
        $p->advance(5);
        $p->a->reminders->set($t, $ivan, []);
        $p->sync();
        self::assertSame([], $p->b->reminders->items($tB, $ivanB));
        self::assertSame([], array_diff(array_keys($p->a->outboxStats() + $p->b->outboxStats()), ['sent']), 'без failed/dead');
    }

    public function testDeadlineReminderTimeIsDerivedNotSynced(): void
    {
        $p = new Pair();
        $t = $p->a->tasks->add(['TITLE' => 'срок', 'CREATED_BY' => 1, 'RESPONSIBLE_ID' => 1]);
        $p->a->reminders->set($t, 1, [self::BEFORE]);
        $p->sync();
        $tB = (int) $p->b->localIdOf($p->a->guidOf($t, TaskHandler::TYPE));
        $adminB = (int) $p->b->localIdOf($p->a->guidOf(1, UserHandler::TYPE));
        self::assertSame($this->norm([['nextRemindTs' => null] + self::BEFORE]), $p->b->reminders->items($tB, $adminB), '«за час до срока» — время считает ядро получателя');
        // ядро пересчитало время после смены срока — набор тот же, отправки нет
        $before = \count($p->a->db->fetchAll("SELECT 1 FROM b_tasksync_outbox WHERE ENTITY_TYPE = 'reminder'"));
        $p->a->reminders->set($t, 1, [['nextRemindTs' => 1_999_999_999] + self::BEFORE]);
        $p->sync();
        self::assertSame($before, \count($p->a->db->fetchAll("SELECT 1 FROM b_tasksync_outbox WHERE ENTITY_TYPE = 'reminder'")));
    }

    public function testRemindersOfUnsyncedTaskStayLocalAndClosedTaskIsNotTouched(): void
    {
        $p = new Pair();
        $p->a->reminders->set(999, 1, [self::AT]);
        $p->sync();
        self::assertSame([], $p->a->db->fetchAll("SELECT 1 FROM b_tasksync_outbox WHERE ENTITY_TYPE = 'reminder'"), 'задача вне синхронизации');

        $t = $p->a->tasks->add(['TITLE' => 'закроют', 'CREATED_BY' => 1, 'RESPONSIBLE_ID' => 1]);
        $p->sync();
        $tB = (int) $p->b->localIdOf($p->a->guidOf($t, TaskHandler::TYPE));
        $p->b->reminders->closed[$tB] = true;
        $p->a->reminders->set($t, 1, [self::AT]);
        $p->sync();
        self::assertSame([], $p->b->reminders->rows, 'закрытая задача: ядро не принимает, применение не падает');
        self::assertSame([], array_diff(array_keys($p->b->outboxStats()), ['sent']));
        self::assertNotNull($p->b->node->registry->findByGuid((string) $p->a->node->registry->findByLocal(ReminderHandler::TYPE, 1)?->guid));
    }

    /**
     * @param list<array<string, mixed>> $items
     *
     * @return list<array<string, mixed>>
     */
    private function norm(array $items): array
    {
        return \Dsefremov\Tasksync\Entity\Reminder\ReminderItems::normalize($items);
    }
}
