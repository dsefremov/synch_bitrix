<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Tests\Unit;

use Dsefremov\Tasksync\Entity\Stub\NoteHandler;
use Dsefremov\Tasksync\Guid\Uuid;
use Dsefremov\Tasksync\Observe\SqlSignalLog;
use Dsefremov\Tasksync\Queue\Backoff;
use Dsefremov\Tasksync\Queue\DeadLetter;
use Dsefremov\Tasksync\Queue\OutboxLimits;
use Dsefremov\Tasksync\Queue\Retention;
use Dsefremov\Tasksync\Queue\SqlDirtyList;
use Dsefremov\Tasksync\Queue\SqlInbox;
use Dsefremov\Tasksync\Queue\SqlOutbox;
use Dsefremov\Tasksync\Sync\Node;
use Dsefremov\Tasksync\Tests\Support\Pair;
use PHPUnit\Framework\TestCase;

/** #28: догонка уровней 0 и 1, порядок применения, запрос недостающей зависимости, dead letter (ARCH 3.4, 3.13.3–3.13.4) */
final class CatchUpTest extends TestCase
{
    public function testLevel0StandDownWithinRetentionCatchesUpAutomatically(): void
    {
        $p = new Pair();
        $p->toB->down = true;
        $ids = [];
        for ($i = 1; $i <= 12; ++$i) {
            $ids[] = $p->a->notes->add('простой ' . $i);
            $p->workerA->runOnce();
            $p->advance(600);
        }
        $p->a->notes->update($ids[0], ['BODY' => 'правка во время простоя']);
        $p->advance(3 * 86400); // трое суток простоя — в пределах 14 суток хранения
        $p->workerA->runOnce();
        self::assertSame([], $p->a->node->dirty->all(), 'в пределах лимитов — только уровень 0');

        $p->toB->down = false;
        $this->catchUp($p);

        foreach ($ids as $i => $id) {
            $idB = $p->b->localIdOf($p->a->guidOf($id));
            self::assertNotNull($idB, 'заметка ' . ($i + 1) . ' доехала');
        }
        self::assertSame('правка во время простоя', $p->b->notes->get((int) $p->b->localIdOf($p->a->guidOf($ids[0]))) ['BODY'] ?? null);
        self::assertSame(['sent' => 13], $p->a->outboxStats());
        self::assertSame($p->a->node->cursors->get('out_seq'), $p->b->node->cursors->get(Node::cursor('applied_seq', 'b24a')));
    }

    public function testOverflowKeepsGuidsAndLevel1DeliversCurrentStateWithoutLosses(): void
    {
        $p = new Pair();
        $p->toB->down = true;
        $ids = [];
        for ($i = 1; $i <= 8; ++$i) {
            $ids[] = $p->a->notes->add('переполнение ' . $i);
        }
        $p->workerA->runOnce(); // все 8 заморожены (с payload), отправка не прошла
        $p->a->node->limits = new OutboxLimits(maxRows: 5);
        $p->advance(60);
        $p->workerA->runOnce(); // хранение: 3 самые старые — на уровень 1

        $unprocessed = $p->a->node->outbox->countByStatus();
        self::assertSame(5, $unprocessed[SqlOutbox::PENDING] ?? 0, 'в outbox с payload — не больше лимита');
        self::assertSame(3, $unprocessed[SqlOutbox::TRIMMED] ?? 0, 'старые записи не удалены, а урезаны: payload стёрт, seq закроет gap');
        $dirty = $p->a->node->dirty->all();
        self::assertSame([SqlDirtyList::REASON_OVERFLOW], array_values(array_unique(array_column($dirty, 'reason'))));
        self::assertEqualsCanonicalizing([$p->a->guidOf($ids[0]), $p->a->guidOf($ids[1]), $p->a->guidOf($ids[2])], array_column($dirty, 'guid'), 'на уровень 1 — самые старые');
        foreach ($p->a->node->outbox->all() as $e) {
            if ($e->status === SqlOutbox::TRIMMED) {
                self::assertNull($e->payload);
            }
        }
        self::assertCount(1, $p->a->node->signalLog->recent(10, SqlSignalLog::OUTBOX_NEAR_LIMIT), 'предупреждение при 80 %');
        self::assertCount(1, $p->a->node->signalLog->recent(10, SqlSignalLog::OUTBOX_OVERFLOW));

        // урезанная сущность меняется дальше — уйдёт текущее состояние, а не старый снимок
        $p->a->notes->update($ids[0], ['TITLE' => 'переполнение 1 — после урезания']);
        $p->a->notes->delete($ids[1]);
        $p->advance(86400);
        $p->toB->down = false;
        $this->catchUp($p);

        self::assertSame('переполнение 1 — после урезания', $p->b->notes->get((int) $p->b->localIdOf($p->a->guidOf($ids[0])))['TITLE'] ?? null);
        self::assertTrue($p->b->node->registry->findByGuid($p->a->guidOf($ids[1]))?->isDeleted() ?? false, 'удаление ушло по надгробию');
        foreach ([2, 3, 4, 5, 6, 7] as $i) {
            self::assertNotNull($p->b->localIdOf($p->a->guidOf($ids[$i])), 'заметка ' . ($i + 1) . ' доехала');
        }
        self::assertSame([], $p->a->node->dirty->all(), 'список «грязных» отработан автоматически');
        self::assertSame([], $p->b->node->dirty->all(), 'gap у получателя закрыт дозагрузкой той же сущности');
        self::assertSame($p->a->node->cursors->get('out_seq'), $p->b->node->cursors->get(Node::cursor('applied_seq', 'b24a')), 'seq урезанных закрыты gap, водяной знак догнал');
        self::assertArrayNotHasKey(SqlOutbox::DEAD, $p->a->outboxStats());
    }

    public function testTrimAndDirtyAreAtomicFailureLosesNothingAndRetryCompletes(): void
    {
        $p = new Pair();
        $p->toB->down = true;
        $ids = [];
        for ($i = 1; $i <= 8; ++$i) {
            $ids[] = $p->a->notes->add('атомарность ' . $i);
        }
        $p->workerA->runOnce(); // все 8 заморожены (с payload)
        $p->a->node->limits = new OutboxLimits(maxRows: 5);
        $db = $p->a->db;
        $payloads = static fn(): array => array_map(static fn(array $r): array => [$r['STATUS'], $r['PAYLOAD'] !== null], $db->fetchAll('SELECT STATUS, PAYLOAD FROM b_tasksync_outbox ORDER BY ID'));
        $before = $payloads();
        self::assertCount(8, $before);

        // 1) исключение в dirty->add: таблицы «грязных» нет
        $ddl = (string) ($db->fetchOne("SELECT sql FROM sqlite_master WHERE type = 'table' AND name = 'b_tasksync_dirty'")['sql'] ?? '');
        $db->execute('DROP TABLE b_tasksync_dirty');
        $r = (new Retention($p->a->node))->run();
        self::assertSame(0, $r['trimmed']);
        self::assertNotNull($r['error'], 'сбой виден в итоге прогона');
        self::assertSame($before, $payloads(), 'payload не стёрт, trimmed не поставлен');
        $db->execute($ddl);

        // 2) сбой между шагами: «грязный» уже записан, урезание падает — откат обоих
        $db->execute("CREATE TRIGGER fail_trim BEFORE UPDATE ON b_tasksync_outbox WHEN NEW.STATUS = 'trimmed' BEGIN SELECT RAISE(ABORT, 'сбой между шагами'); END");
        $r = (new Retention($p->a->node))->run();
        self::assertSame(0, $r['trimmed']);
        self::assertStringContainsString('сбой между шагами', (string) $r['error']);
        self::assertSame($before, $payloads());
        self::assertSame([], $p->a->node->dirty->all(), '«грязный» откатан вместе с урезанием');
        $db->execute('DROP TRIGGER fail_trim');

        // 3) повторный прогон после сбоя доводит дело
        $r = (new Retention($p->a->node))->run();
        self::assertSame(3, $r['trimmed']);
        self::assertNull($r['error']);
        self::assertSame(3, $p->a->node->outbox->countByStatus()[SqlOutbox::TRIMMED] ?? 0);
        self::assertEqualsCanonicalizing([$p->a->guidOf($ids[0]), $p->a->guidOf($ids[1]), $p->a->guidOf($ids[2])], array_column($p->a->node->dirty->all(), 'guid'));
        self::assertSame(3, \count(array_filter($payloads(), static fn(array $x): bool => !$x[1])), 'payload стёрт ровно у урезанных');
    }

    public function testUnfrozenDeleteIsRolledBackWithDirtyOnFailure(): void
    {
        $p = new Pair();
        $p->toB->down = true;
        for ($i = 1; $i <= 8; ++$i) {
            $p->a->notes->add('без заморозки ' . $i); // seq ещё нет: урезание = DELETE
        }
        $p->a->node->limits = new OutboxLimits(maxRows: 5);
        $db = $p->a->db;
        $db->execute("CREATE TRIGGER fail_delete BEFORE DELETE ON b_tasksync_outbox BEGIN SELECT RAISE(ABORT, 'сбой удаления'); END");
        $r = (new Retention($p->a->node))->run();
        self::assertSame(0, $r['trimmed']);
        self::assertSame(8, (int) ($db->fetchOne('SELECT COUNT(*) AS N FROM b_tasksync_outbox')['N'] ?? 0), 'строки на месте');
        self::assertSame([], $p->a->node->dirty->all());
        $db->execute('DROP TRIGGER fail_delete');
        $r = (new Retention($p->a->node))->run();
        self::assertSame(3, $r['trimmed']);
        self::assertSame(5, (int) ($db->fetchOne('SELECT COUNT(*) AS N FROM b_tasksync_outbox')['N'] ?? 0));
        self::assertCount(3, $p->a->node->dirty->all());
    }

    public function testRetentionByAgeAndHousekeeping(): void
    {
        $p = new Pair();
        $p->a->node->limits = new OutboxLimits(maxAgeSeconds: 14 * 86400);
        $sent = $p->a->notes->add('отправлена');
        $p->sync();
        $p->toB->down = true;
        $old = $p->a->notes->add('старая');
        $p->workerA->runOnce();
        $p->advance(15 * 86400); // старше 14 суток
        $p->workerA->runOnce();

        $dirty = $p->a->node->dirty->all();
        self::assertCount(1, $dirty);
        self::assertSame([SqlDirtyList::REASON_OVERFLOW, $p->a->guidOf($old)], [$dirty[0]['reason'], $dirty[0]['guid']]);
        self::assertArrayNotHasKey(SqlOutbox::SENT, $p->a->outboxStats(), 'подтверждённые удаляются через 3 суток');
        self::assertNotNull($p->a->localIdOf($p->a->guidOf($sent)));
    }

    public function testClaimOrderUsersGroupsTasksChildrenThenDeletes(): void
    {
        $p = new Pair();
        $outbox = $p->a->node->outbox;
        $now = $p->a->node->now();
        $plan = [
            ['chat_message', 'delete'], ['task', 'upsert'], ['checklist_item', 'upsert'], ['task', 'delete'],
            ['group', 'upsert'], ['user', 'delete'], ['chat_message', 'upsert'], ['file', 'upsert'], ['user', 'upsert'], ['group', 'delete'],
        ];
        foreach ($plan as [$type, $op]) {
            $outbox->enqueue($type, Uuid::v4(), $op, $now);
        }
        $claimed = array_map(static fn($e): string => $e->entityType . ':' . $e->op, $outbox->claim($now, 50));

        self::assertSame([
            'user:upsert', 'group:upsert', 'file:upsert', 'task:upsert', 'checklist_item:upsert', 'chat_message:upsert',
            'chat_message:delete', 'task:delete', 'group:delete', 'user:delete',
        ], $claimed);
    }

    public function testParkedDependencyIsRequestedFromSenderAfterTenMinutes(): void
    {
        $p = new Pair();
        $u = $p->a->users->add('ts_lost', 'lost@corp.test');
        $taskId = $p->a->tasks->add(['TITLE' => 'зависит от потерянного', 'RESPONSIBLE_ID' => $u]);
        $taskGuid = $p->a->guidOf($taskId, 'task');
        $userGuid = $p->a->guidOf($u, 'user');
        // запись о пользователе на A потерялась (сбой до отправки): у B задача паркуется
        $p->a->db->execute("DELETE FROM b_tasksync_outbox WHERE ENTITY_TYPE = 'user'");
        $p->sync();
        self::assertNull($p->b->localIdOf($taskGuid));
        self::assertSame(SqlInbox::PARKED, $p->b->node->inbox->latestStatusForGuid($taskGuid));

        $p->advance(5 * 60);
        $p->workerB->runOnce();
        self::assertNotContains('request', $p->toA->actions, 'до 10 минут получатель ждёт');

        $p->advance(6 * 60);
        $p->workerB->runOnce();
        self::assertContains('request', $p->toA->actions, 'через 10 минут получатель сам запросил недостающий снимок');
        self::assertCount(1, $p->b->node->signalLog->recent(10, SqlSignalLog::DEPENDENCY_REQUESTED));
        self::assertSame([[$userGuid, SqlDirtyList::REASON_REQUESTED]], array_map(static fn(array $d): array => [$d['guid'], $d['reason']], $p->a->node->dirty->all()));

        $p->advance(60);
        $this->catchUp($p);
        $idB = $p->b->localIdOf($taskGuid);
        self::assertNotNull($idB, 'задача применена после дозагрузки зависимости');
        self::assertSame($p->b->localIdOf($userGuid), $p->b->tasks->get((int) $idB)['RESPONSIBLE_ID'] ?? null);
        self::assertSame(SqlInbox::APPLIED, $p->b->node->inbox->latestStatusForGuid($taskGuid));
    }

    public function testDependencyLaterInSameBatchIsAppliedWithoutWaitingForSenderBackoff(): void
    {
        $p = new Pair();
        $u = $p->a->users->add('ts_late', 'late@corp.test');
        $taskGuid = $p->a->guidOf($p->a->tasks->add(['TITLE' => 'зависимость позже в пачке', 'RESPONSIBLE_ID' => $u]), 'task');
        $p->toB->down = true;
        $p->workerA->runOnce(); // конверты заморожены (SEQ), доставка не удалась
        $p->toB->down = false;
        $rows = $p->a->db->fetchAll('SELECT ENTITY_TYPE, PAYLOAD FROM b_tasksync_outbox WHERE PAYLOAD IS NOT NULL ORDER BY ID');
        // задача — раньше своего исполнителя (как после догонки: снимок пользователя получил бо́льший SEQ)
        usort($rows, static fn(array $x, array $y): int => ($y['ENTITY_TYPE'] === 'task') <=> ($x['ENTITY_TYPE'] === 'task'));
        self::assertSame('task', $rows[0]['ENTITY_TYPE']);
        $body = '{"envelopes":[' . implode(',', array_map(static fn(array $r): string => (string) $r['PAYLOAD'], $rows)) . ']}';
        $data = $p->toB->call('receive', $body)->json();
        $statuses = array_map(static fn(mixed $r): mixed => \is_array($r) ? ($r['status'] ?? null) : null, \is_array($data['results'] ?? null) ? $data['results'] : []);

        self::assertSame(array_fill(0, \count($rows), SqlInbox::APPLIED), $statuses, 'parked повторён в той же пачке, когда пришла зависимость');
        $idB = $p->b->localIdOf($taskGuid);
        self::assertNotNull($idB);
        self::assertSame($p->b->localIdOf($p->a->guidOf($u, 'user')), $p->b->tasks->get((int) $idB)['RESPONSIBLE_ID'] ?? null);
    }

    public function testDependencyRequestTimeoutIsConfigurable(): void
    {
        $p = new Pair();
        $p->b->node->dependencyRequestAfter = 2 * 60; // опция dependency_request_minutes = 2
        $u = $p->a->users->add('ts_short', 'short@corp.test');
        $taskGuid = $p->a->guidOf($p->a->tasks->add(['TITLE' => 'короткий таймаут', 'RESPONSIBLE_ID' => $u]), 'task');
        $p->a->db->execute("DELETE FROM b_tasksync_outbox WHERE ENTITY_TYPE = 'user'");
        $p->sync();
        self::assertSame(SqlInbox::PARKED, $p->b->node->inbox->latestStatusForGuid($taskGuid));

        $p->advance(90);
        $p->workerB->runOnce();
        self::assertNotContains('request', $p->toA->actions, 'до 2 минут ждёт');
        $p->advance(40);
        $p->workerB->runOnce();
        self::assertContains('request', $p->toA->actions, 'через 2 минуты (а не 10) запросил');
        self::assertStringContainsString('дольше 2 мин', $p->b->node->signalLog->recent(1, SqlSignalLog::DEPENDENCY_REQUESTED)[0]['message'] ?? '');
        $p->toA->actions = [];
        $p->advance(60);
        $p->workerB->runOnce();
        self::assertNotContains('request', $p->toA->actions, 'повтор не чаще того же интервала');
        $p->advance(61);
        $this->catchUp($p);
        self::assertNotNull($p->b->localIdOf($taskGuid));
    }

    public function testDeadLetterListRetryAllAndClose(): void
    {
        $p = new Pair(backoffA: new Backoff(maxAttempts: 1, random: static fn(): float => 0.5));
        $p->toB->down = true;
        $one = $p->a->notes->add('dead 1');
        $two = $p->a->notes->add('dead 2');
        $three = $p->a->notes->add('dead 3');
        $p->workerA->runOnce();
        $dl = new DeadLetter($p->a->node);
        $rows = $dl->list();
        self::assertCount(3, $rows);
        self::assertSame(['dead'], array_values(array_unique(array_column($rows, 'status'))));
        self::assertStringContainsString('Connection refused', (string) $rows[0]['error']);
        self::assertSame($p->a->guidOf($one), $rows[0]['guid']);

        $p->toB->down = false;
        $p->advance(60);
        $p->sync(); // gap закрывают seq, записи остаются dead
        self::assertNull($p->b->localIdOf($p->a->guidOf($one)));

        $newId = $dl->retry($rows[0]['id']);
        self::assertGreaterThan($rows[0]['id'], $newId);
        $dl->close($rows[2]['id'], 'не нужна: заметка удалена вручную на B');
        self::assertSame(1, $dl->retryAll(NoteHandler::TYPE), 'по фильтру — только оставшаяся dead');
        self::assertSame([], $dl->list(), 'dead letter пуст: повторены или закрыты');
        $closed = $dl->list(status: SqlOutbox::CLOSED);
        self::assertCount(3, $closed);
        self::assertStringContainsString('не нужна', implode(' ', array_column($closed, 'error')));

        $p->sync();
        self::assertNotNull($p->b->localIdOf($p->a->guidOf($one)), 'повтор доставил текущее состояние');
        self::assertNotNull($p->b->localIdOf($p->a->guidOf($two)));
        self::assertNull($p->b->localIdOf($p->a->guidOf($three)), 'закрытая без повтора не отправляется');
        self::assertSame([$p->a->guidOf($three)], array_column($p->a->node->dirty->all(), 'guid'), 'закрытая остаётся в списке сверки');

        // закрытые хранятся 30 суток
        $p->advance(31 * 86400);
        $p->workerA->runOnce();
        self::assertSame([], $dl->list(status: SqlOutbox::CLOSED));
    }

    /** Догонка после возврата пира: hello раз в минуту, повторы по паузам */
    private function catchUp(Pair $p): void
    {
        for ($i = 0; $i < 12; ++$i) {
            $p->advance(3600);
            $p->sync();
        }
    }
}
