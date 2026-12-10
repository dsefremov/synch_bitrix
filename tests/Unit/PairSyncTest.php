<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Tests\Unit;

use Dsefremov\Tasksync\Clock\Hlc;
use Dsefremov\Tasksync\Envelope\Envelope;
use Dsefremov\Tasksync\Guid\Uuid;
use Dsefremov\Tasksync\Sync\ChangeRecorder;
use Dsefremov\Tasksync\Sync\Node;
use Dsefremov\Tasksync\Sync\SyncContext;
use Dsefremov\Tasksync\Tests\Support\Json;
use Dsefremov\Tasksync\Tests\Support\Pair;
use PHPUnit\Framework\TestCase;

/** Два стенда в памяти через подписанный транспорт: доставка, эхо, дубли, конфликты, повторы, hello */
final class PairSyncTest extends TestCase
{
    private Pair $p;

    protected function setUp(): void
    {
        $this->p = new Pair();
    }

    public function testCreateOnAArrivesOnBAndEditOnBReturnsToA(): void
    {
        $idA = $this->p->a->notes->add('Купить сервер', 'до пятницы', ['infra']);
        $this->p->sync();

        $guid = $this->p->a->guidOf($idA);
        $idB = $this->p->b->localIdOf($guid);
        self::assertNotNull($idB);
        self::assertSame(['ID' => $idB, 'TITLE' => 'Купить сервер', 'BODY' => 'до пятницы', 'TAGS' => ['infra']], $this->p->b->notes->get($idB));
        self::assertSame('b24a', $this->p->b->node->registry->findByGuid($guid)?->originNode);

        $this->p->advance(5);
        $this->p->b->notes->update($idB, ['BODY' => 'до четверга']);
        $this->p->sync();
        self::assertSame('до четверга', $this->p->a->notes->get($idA)['BODY'] ?? null);
        self::assertSame(['sent' => 1], $this->p->a->outboxStats());
        self::assertSame(['sent' => 1], $this->p->b->outboxStats());
    }

    public function testAppliedChangeDoesNotEchoBack(): void
    {
        $idA = $this->p->a->notes->add('Эхо');
        $this->p->sync();
        // событие «добавлено» на B сработало во время применения — подавлено флагом, outbox B пуст
        self::assertSame([ChangeRecorder::SUPPRESSED], $this->p->b->events);
        self::assertSame([], $this->p->b->outboxStats());

        // второй уровень: событие пришло уже после применения (флаг снят) — гасится по хешу состояния
        $idB = (int) $this->p->b->localIdOf($this->p->a->guidOf($idA));
        self::assertSame(ChangeRecorder::ECHO, $this->p->b->recorder->onLocalChange('stub_note', $idB));
        self::assertSame([], $this->p->b->outboxStats());
        self::assertSame(1, $this->p->toB->calls);
        self::assertSame(0, $this->p->toA->calls, 'обратно на стенд 1 ничего не ушло');
    }

    public function testSuppressionFlagBlocksOutboxWrites(): void
    {
        $result = SyncContext::applying(fn(): int => $this->p->a->notes->add('во время применения'));
        self::assertSame(1, $result);
        self::assertSame([ChangeRecorder::SUPPRESSED], $this->p->a->events);
        self::assertSame([], $this->p->a->outboxStats());
    }

    public function testRedeliveryOfSameEventCreatesNoDuplicate(): void
    {
        $this->p->a->notes->add('Один раз');
        $this->p->sync();
        $body = $this->p->toB->bodies[0];
        // ответ потерялся — отправитель шлёт ту же пачку ещё раз
        $data = Json::decode($body);
        $again = $this->p->b->receiver->receive($data);
        self::assertSame('applied', $again['results'][0]['status']);
        self::assertTrue($again['results'][0]['duplicate']);
        self::assertCount(1, $this->p->b->notes->all());

        // то же состояние под другим event_id: op_key совпадает — пропуск
        $envelope = Json::arrayAt($data, 'envelopes', 0);
        $envelope['event_id'] = Uuid::v4();
        $other = $this->p->b->receiver->receiveOne($envelope);
        self::assertSame('skipped', $other['status']);
        self::assertCount(1, $this->p->b->notes->all());
    }

    public function testSeveralEditsAreCoalescedIntoOneSend(): void
    {
        $id = $this->p->a->notes->add('v1');
        $this->p->a->notes->update($id, ['TITLE' => 'v2']);
        $this->p->a->notes->update($id, ['TITLE' => 'v3', 'BODY' => 'текст']);
        self::assertCount(1, $this->p->a->node->outbox->all());
        $this->p->sync();
        self::assertSame(1, $this->p->toB->calls);
        $sent = Json::decode($this->p->toB->bodies[0]);
        self::assertCount(1, Json::arrayAt($sent, 'envelopes'));
        self::assertSame('v3', Json::at($sent, 'envelopes', 0, 'fields', 'TITLE', 'v'), 'уходит текущее состояние');
        self::assertSame('v3', $this->p->b->notes->all()[0]['TITLE']);
    }

    public function testPeerDownNothingLostDeliveredAfterRecovery(): void
    {
        $this->p->toB->down = true;
        $id = $this->p->a->notes->add('Пока сеть лежит');
        $r = $this->p->workerA->runOnce();
        self::assertSame(1, $r['retry']);
        self::assertSame([], $this->p->workerA->runOnce() === ['sent' => 0, 'retry' => 0, 'failed' => 0, 'dead' => 0, 'gaps' => 0, 'waiting' => 0, 'paused' => false, 'blocked' => false, 'files' => 0] ? [] : ['не ждёт паузу']);
        $this->p->advance(30);
        self::assertSame(1, $this->p->workerA->runOnce()['retry'], 'вторая попытка через 30 с');
        // правка во время простоя: запись уже заморожена — идёт отдельной записью
        $this->p->a->notes->update($id, ['BODY' => 'дописано']);
        $this->p->toB->down = false;
        $this->p->advance(60);
        $this->p->sync();
        self::assertSame('дописано', $this->p->b->notes->all()[0]['BODY']);
        self::assertSame(['sent' => 2], $this->p->a->outboxStats());
        self::assertSame(2, $this->p->a->node->cursors->get(Node::cursor('peer_acked_seq', 'b24b')));
        self::assertSame(2, $this->p->b->node->cursors->get(Node::cursor('applied_seq', 'b24a')));
    }

    public function testConcurrentEditsLatestHlcWinsLoserLogged(): void
    {
        $idA = $this->p->a->notes->add('Исходно');
        $this->p->sync();
        $guid = $this->p->a->guidOf($idA);
        $idB = (int) $this->p->b->localIdOf($guid);

        $this->p->advance(10);
        $this->p->a->notes->update($idA, ['TITLE' => 'Правка A']);
        $this->p->timeB->advanceSeconds(1); // B правит позже
        $this->p->b->notes->update($idB, ['TITLE' => 'Правка B', 'BODY' => 'только на B']);
        $this->p->sync();

        self::assertSame('Правка B', $this->p->a->notes->get($idA)['TITLE'] ?? null);
        self::assertSame('Правка B', $this->p->b->notes->get($idB)['TITLE'] ?? null);
        self::assertSame('только на B', $this->p->a->notes->get($idA)['BODY'] ?? null, 'разные поля сливаются');
        $logA = $this->p->a->node->conflicts->forGuid($guid);
        $logB = $this->p->b->node->conflicts->forGuid($guid);
        $all = array_merge($logA, $logB);
        self::assertNotEmpty($all);
        foreach ($all as $c) {
            self::assertSame('TITLE', $c['field']);
            self::assertSame('lww', $c['rule']);
            self::assertSame('Правка A', $c['loser_value']);
        }
    }

    public function testTieGoesToStandOne(): void
    {
        $idA = $this->p->a->notes->add('Исходно');
        $this->p->sync();
        $guid = $this->p->a->guidOf($idA);
        $idB = (int) $this->p->b->localIdOf($guid);

        // одинаковое время на обоих стендах, счётчики равны — ничья по HLC
        $this->p->timeA->ms = 1_764_500_000_000;
        $this->p->timeB->ms = 1_764_500_000_000;
        $this->p->a->notes->update($idA, ['TITLE' => 'A']);
        $this->p->b->notes->update($idB, ['TITLE' => 'B']);
        $hA = $this->p->a->node->state->fields($guid)['TITLE']->hlc;
        $hB = $this->p->b->node->state->fields($guid)['TITLE']->hlc;
        self::assertSame(0, $hA->compareTime($hB), 'метки действительно равны');
        $this->p->sync();

        self::assertSame('A', $this->p->a->notes->get($idA)['TITLE'] ?? null);
        self::assertSame('A', $this->p->b->notes->get($idB)['TITLE'] ?? null);
        $rules = array_column(array_merge($this->p->a->node->conflicts->forGuid($guid), $this->p->b->node->conflicts->forGuid($guid)), 'rule');
        self::assertContains('tie_primary', $rules);
    }

    public function testDeleteWinsOverConcurrentEdit(): void
    {
        $idA = $this->p->a->notes->add('Удалить');
        $this->p->sync();
        $guid = $this->p->a->guidOf($idA);
        $idB = (int) $this->p->b->localIdOf($guid);

        $this->p->advance(10);
        $this->p->a->notes->delete($idA);
        $this->p->timeB->advanceSeconds(3); // правка на B даже позже удаления
        $this->p->b->notes->update($idB, ['BODY' => 'поздняя правка']);
        $this->p->sync();

        self::assertNull($this->p->a->notes->get($idA));
        self::assertNull($this->p->b->notes->get($idB));
        self::assertTrue($this->p->a->node->registry->findByGuid($guid)?->isDeleted());
        self::assertTrue($this->p->b->node->registry->findByGuid($guid)?->isDeleted());
        $log = array_merge($this->p->a->node->conflicts->forGuid($guid), $this->p->b->node->conflicts->forGuid($guid));
        self::assertContains('delete_wins', array_column($log, 'rule'));
        self::assertContains('поздняя правка', array_column($log, 'loser_value'));
    }

    public function testOlderPeerSchemaVersionIsAccepted(): void
    {
        // пир на предыдущей версии схемы заглушки (v1, поле TEXT вместо BODY)
        $guid = Uuid::v4();
        $hlc = new Hlc($this->p->timeB->ms, 0, 'b24a');
        $fields = ['TITLE' => ['v' => 'Со старого стенда', 'hlc' => $hlc], 'TEXT' => ['v' => 'тело v1', 'hlc' => $hlc], 'TAGS' => ['v' => [], 'hlc' => $hlc]];
        $e = new Envelope(Uuid::v4(), Envelope::opKey('stub_note', $guid, 'upsert', 0, $fields), 'b24a', 1, 'stub_note', 1, $guid, 'upsert', 0, 1, $hlc, $fields);
        $r = $this->p->b->receiver->receiveOne(Json::wire($e->toArray()));
        self::assertSame('applied', $r['status']);
        self::assertSame('тело v1', $this->p->b->notes->all()[0]['BODY']);

        $v3 = ['schema_version_3' => true] + $e->toArray();
        $v3['entity_schema_version'] = 3;
        $v3['event_id'] = Uuid::v4();
        $r3 = $this->p->b->receiver->receiveOne(Json::wire($v3));
        self::assertSame('failed', $r3['status']);
        self::assertStringContainsString('entity_schema_version 3', \is_string($r3['error'] ?? null) ? $r3['error'] : '');
        self::assertStringContainsString('schema_version_3', implode("\n", $this->p->b->receiver->log), 'неизвестное поле в журнале');
    }

    public function testFutureEventIsRejected(): void
    {
        $guid = Uuid::v4();
        $hlc = new Hlc($this->p->timeB->ms + 11 * 60_000, 0, 'b24a');
        $fields = ['TITLE' => ['v' => 'из будущего', 'hlc' => $hlc]];
        $e = new Envelope(Uuid::v4(), Envelope::opKey('stub_note', $guid, 'upsert', 0, $fields), 'b24a', 1, 'stub_note', 2, $guid, 'upsert', 0, 1, $hlc, $fields);
        $r = $this->p->b->receiver->receiveOne(Json::wire($e->toArray()));
        self::assertSame('failed', $r['status']);
        self::assertSame([], $this->p->b->notes->all());
        self::assertSame(1, $this->p->b->node->cursors->get(Node::cursor('applied_seq', 'b24a')), 'отказ — итоговый, водяной знак идёт дальше');
    }

    public function testHelloBothWaysAndSkewSignal(): void
    {
        $this->p->a->notes->add('для seq');
        $this->p->sync();
        $this->p->timeB->ms += 7000; // часы B спешат на 7 с
        self::assertTrue($this->p->workerA->helloIfDue(true));
        self::assertTrue($this->p->workerB->helloIfDue(true));
        self::assertSame(1, $this->p->a->node->cursors->get(Node::cursor('peer_acked_seq', 'b24b')));
        self::assertSame(1, $this->p->b->node->cursors->get(Node::cursor('peer_max_seq', 'b24a')));
        self::assertSame(0, $this->p->a->node->cursors->get(Node::cursor('peer_max_seq', 'b24b')));
        self::assertSame(['clock_skew: часы пира впереди на 7000 мс (нужен NTP)'], array_values(array_unique(array_filter($this->p->a->node->signals, static fn(string $s): bool => str_starts_with($s, 'clock_skew')))));
        self::assertSame(['clock_skew: часы пира отстают на 7000 мс (нужен NTP)'], array_values(array_unique(array_filter($this->p->b->node->signals, static fn(string $s): bool => str_starts_with($s, 'clock_skew')))), 'знак верный, число по модулю');
        self::assertFalse($this->p->workerA->helloIfDue(), 'не чаще раза в минуту');
    }

    public function testBadSignaturePausesSending(): void
    {
        $this->p->toB->tamper = '{"envelopes":[]}';
        $this->p->a->notes->add('x');
        $r = $this->p->workerA->runOnce();
        self::assertTrue($r['paused']);
        self::assertSame([], $this->p->b->notes->all());
        self::assertTrue($this->p->workerA->runOnce()['paused'], 'пауза держится');
        $this->p->toB->tamper = null;
        $this->p->advance(301);
        $this->p->sync();
        self::assertCount(1, $this->p->b->notes->all());
    }

    public function testNewEntityAfterDeleteGetsNewGuidAndSyncs(): void
    {
        $first = $this->p->a->notes->add('первая');
        $this->p->sync();
        $this->p->a->notes->delete($first);
        $this->p->sync();
        $second = $this->p->a->notes->add('вторая');
        self::assertNotSame($first, $second, 'локальный ID не переиспользуется');
        $this->p->sync();
        self::assertNotSame($this->p->a->guidOf($first), $this->p->a->guidOf($second));
        self::assertSame(['вторая'], array_column($this->p->b->notes->all(), 'TITLE'));
    }
}
