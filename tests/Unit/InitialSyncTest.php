<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Tests\Unit;

use Dsefremov\Tasksync\Conflict\SqlConflictLog;
use Dsefremov\Tasksync\Entity\Task\TaskHandler;
use Dsefremov\Tasksync\Entity\User\UserHandler;
use Dsefremov\Tasksync\Initial\InitialSync;
use Dsefremov\Tasksync\Initial\SqlInitialStore;
use Dsefremov\Tasksync\Queue\SqlInbox;
use Dsefremov\Tasksync\Sync\ChangeRecorder;
use Dsefremov\Tasksync\Sync\SyncContext;
use Dsefremov\Tasksync\Tests\Support\FakeInventory;
use Dsefremov\Tasksync\Tests\Support\Pair;
use Dsefremov\Tasksync\Tests\Support\Report;
use Dsefremov\Tasksync\Tests\Support\TestNode;
use PHPUnit\Framework\TestCase;

/**
 * #27: первичная выгрузка на паре, где оба стенда уже с данными. Стенд 2 сопоставляет свои сущности с
 * выгрузкой стенда 1: пары связываются (GUID стенда 1, расхождения — побеждает стенд 1, значения стенда 2
 * — в журнал), неоднозначные ждут решения, остальное расходится в обе стороны без дублей.
 */
final class InitialSyncTest extends TestCase
{
    private Pair $p;
    private InitialSync $a;
    private InitialSync $b;
    /** @var array<string, int> */
    private array $ia = [];
    /** @var array<string, int> */
    private array $ib = [];

    protected function setUp(): void
    {
        $this->p = new Pair();
        $this->a = new InitialSync($this->p->a->node, new FakeInventory($this->p->a), null, $this->p->toB);
        $this->b = new InitialSync($this->p->b->node, new FakeInventory($this->p->b), null, $this->p->toA);
        $this->ia = SyncContext::applying(fn(): array => $this->seedA($this->p->a));
        $this->ib = SyncContext::applying(fn(): array => $this->seedB($this->p->b));
    }

    /** @return array<string, int> */
    private function seedA(TestNode $n): array
    {
        $ivan = $n->users->add('ivan', 'ivan@corp.test');
        $petr = $n->users->add('petr', 'petr@corp.test');
        $shared = $n->users->add('shared', 'shared@corp.test');
        $group = $n->groups->create(['NAME' => 'Инфра', 'DESCRIPTION' => 'A', 'OWNER_ID' => $ivan, 'VISIBLE' => true, 'OPENED' => false]);
        $file = $n->files->upload('spec.txt', 'SPEC');
        $base = ['CREATED_BY' => $ivan, 'RESPONSIBLE_ID' => $ivan, 'GROUP_ID' => $group];
        $t1 = $n->tasks->add($base + ['TITLE' => 'Сервер', 'DESCRIPTION' => 'описание A', 'AUDITORS' => [$petr], 'FILES' => [$file], 'CREATED_DATE' => '2026-11-20T10:00:00+00:00']);
        $t2 = $n->tasks->add($base + ['TITLE' => 'Отчёт', 'CREATED_DATE' => '2026-11-20T10:10:00+00:00']);
        $t4 = $n->tasks->add($base + ['TITLE' => 'Дубль', 'CREATED_DATE' => '2026-11-20T11:00:00+00:00']);
        $t5 = $n->tasks->add($base + ['TITLE' => 'Подзадача', 'PARENT_ID' => $t1, 'CREATED_DATE' => '2026-11-20T10:01:00+00:00']);
        $n->checklists->add($t1, 0, ['TITLE' => 'Заказать', 'IS_COMPLETE' => true, 'IS_IMPORTANT' => false, 'SORT_INDEX' => 1]);
        $n->checklists->add($t1, 0, ['TITLE' => 'Оплатить', 'IS_COMPLETE' => false, 'IS_IMPORTANT' => false, 'SORT_INDEX' => 2]);
        $n->chat->post($t1, $ivan, 'Привет', '2026-11-20T10:05:00+00:00');

        return ['ivan' => $ivan, 'petr' => $petr, 'shared' => $shared, 'group' => $group, 't1' => $t1, 't2' => $t2, 't4' => $t4, 't5' => $t5, 'file' => $file];
    }

    /** @return array<string, int> */
    private function seedB(TestNode $n): array
    {
        $ivan = $n->users->add('ivan.b', 'ivan@corp.test'); // тот же человек: email
        $olga = $n->users->add('olga', 'olga@corp.test');
        $shared1 = $n->users->add('shared1', 'shared@corp.test'); // два кандидата по email
        $shared2 = $n->users->add('shared2', 'shared@corp.test');
        $group = $n->groups->create(['NAME' => 'Инфра', 'DESCRIPTION' => 'B', 'OWNER_ID' => $ivan, 'VISIBLE' => true, 'OPENED' => false]);
        $file = $n->files->upload('spec (копия).txt', 'SPEC');
        $base = ['CREATED_BY' => $ivan, 'RESPONSIBLE_ID' => $ivan, 'GROUP_ID' => $group];
        $t1 = $n->tasks->add($base + ['TITLE' => '  сервер ', 'DESCRIPTION' => 'описание B', 'AUDITORS' => [$olga], 'FILES' => [$file], 'CREATED_DATE' => '2026-11-20T10:00:30+00:00']);
        $t3 = $n->tasks->add($base + ['TITLE' => 'Только Б', 'CREATED_DATE' => '2026-11-21T09:00:00+00:00']);
        $d1 = $n->tasks->add($base + ['TITLE' => 'Дубль', 'CREATED_DATE' => '2026-11-20T11:00:10+00:00']);
        $d2 = $n->tasks->add($base + ['TITLE' => 'Дубль', 'CREATED_DATE' => '2026-11-20T11:00:20+00:00']);
        $t5 = $n->tasks->add($base + ['TITLE' => 'подзадача', 'PARENT_ID' => $t1, 'CREATED_DATE' => '2026-11-20T10:01:20+00:00']);
        $n->checklists->add($t1, 0, ['TITLE' => 'заказать', 'IS_COMPLETE' => false, 'IS_IMPORTANT' => false, 'SORT_INDEX' => 1]);
        $n->checklists->add($t1, 0, ['TITLE' => 'Проверить', 'IS_COMPLETE' => false, 'IS_IMPORTANT' => false, 'SORT_INDEX' => 3]);
        $n->chat->post($t1, $ivan, 'привет', '2026-11-20T10:05:20+00:00');
        $n->chat->post($t1, $ivan, 'Только Б сообщение', '2026-11-20T10:06:00+00:00');

        return ['ivan' => $ivan, 'olga' => $olga, 'shared1' => $shared1, 'shared2' => $shared2, 'group' => $group, 't1' => $t1, 't3' => $t3, 'd1' => $d1, 'd2' => $d2, 't5' => $t5, 'file' => $file];
    }

    private static function rows(TestNode $n, string $table, string $where = '1 = 1'): int
    {
        return (int) ($n->db->fetchOne('SELECT COUNT(*) AS C FROM ' . $table . ' WHERE ' . $where)['C'] ?? 0);
    }

    private function guidA(string $type, int $id): string
    {
        return $this->p->a->node->registry->findByLocal($type, $id)->guid ?? self::fail('нет GUID ' . $type . ' #' . $id);
    }

    private function primaryPhase(): void
    {
        $this->a->hold(true);
        $this->b->hold(true);
        $this->a->stamp();
        $this->a->export();
    }

    private function secondaryApply(): void
    {
        $this->b->match();
        $this->b->stamp();
        $this->b->export();
        self::assertTrue($this->b->notifyReady());
        $this->a->baseline();
        $this->b->baseline();
    }

    public function testDryRunShowsPlanAndChangesNothing(): void
    {
        $this->primaryPhase();
        $tasksBefore = $this->p->b->tasks->rows;

        $plan = $this->b->match(true);

        self::assertTrue(Report::get($plan, 'dry_run'));
        $tasks = Report::arr($plan, 'types', 'task');
        self::assertSame(2, Report::get($tasks, 'linked'), 'Сервер и его подзадача (второй проход — после родителя)');
        self::assertSame(1, Report::get($tasks, 'ambiguous'), 'Дубль: два кандидата в окне ±60 с');
        self::assertSame(1, Report::get($tasks, 'peer_only'), 'Отчёт');
        self::assertSame(1, Report::get($tasks, 'local_only'), 'Только Б');
        self::assertSame([$this->ib['d1'], $this->ib['d2']], Report::get($tasks, 'ambiguous_list', 0, 'candidates'));
        $t1 = $this->guidA(TaskHandler::TYPE, $this->ia['t1']);
        $fields = [];
        foreach (Report::arr($tasks, 'divergences') as $d) {
            self::assertIsArray($d);
            if ($d['guid'] === $t1) {
                $fields[] = (string) (\is_string($d['field']) ? $d['field'] : '');
            }
        }
        sort($fields);
        self::assertSame(['AUDITORS', 'DESCRIPTION', 'TITLE'], $fields, 'расхождения пары в плане; вложение совпало по содержимому');
        self::assertSame(1, Report::get($plan, 'types', 'user', 'ambiguous'), 'shared: два пользователя с тем же email');
        self::assertSame(2, Report::get($plan, 'types', 'user', 'linked'), 'admin (логин), ivan (email) — и ничего лишнего');
        self::assertSame(1, Report::get($plan, 'types', 'file', 'linked'));
        self::assertSame(1, Report::get($plan, 'types', 'checklist_item', 'linked'));
        self::assertSame(1, Report::get($plan, 'types', 'chat_message', 'linked'));

        foreach (['b_tasksync_guid', 'b_tasksync_match_candidate', 'b_tasksync_conflict_log', 'b_tasksync_outbox', 'b_tasksync_initial_run', 'b_tasksync_field_state'] as $table) {
            self::assertSame(0, self::rows($this->p->b, $table), $table . ': пробный прогон ничего не пишет');
        }
        self::assertSame($tasksBefore, $this->p->b->tasks->rows, 'задачи стенда 2 не тронуты');
        self::assertSame(0, $this->p->b->node->cursors->get(InitialSync::MATCHED));
    }

    public function testFullFlowLinksPairsPrimaryWinsNoDuplicatesAndAmbiguousWaits(): void
    {
        $this->primaryPhase();
        $this->secondaryApply();
        self::assertFalse(InitialSync::held($this->p->a->node));
        self::assertFalse(InitialSync::held($this->p->b->node));
        $this->p->sync(15);

        $a = $this->p->a;
        $b = $this->p->b;
        $t1 = $this->guidA(TaskHandler::TYPE, $this->ia['t1']);
        // пара связана: тот же GUID, у стенда 2 — значения стенда 1
        self::assertSame($this->ib['t1'], $b->node->registry->findByGuid($t1)?->localId);
        $bT1 = $b->tasks->rows[$this->ib['t1']];
        self::assertSame('Сервер', $bT1['TITLE']);
        self::assertSame('описание A', $bT1['DESCRIPTION']);
        $petrOnB = $b->node->registry->findByGuid($this->guidA(UserHandler::TYPE, $this->ia['petr']))?->localId;
        self::assertSame([$petrOnB], $bT1['AUDITORS'], 'olga — только на стенде 2, из пары убрана; petr приехал');
        self::assertSame([$this->ib['file']], $bT1['FILES'], 'вложение — тот же файл стенда 2, без второй копии');
        // журнал: значения стенда 2 с правилом первичной выгрузки
        $log = [];
        foreach ($b->node->conflicts->forGuid($t1) as $c) {
            self::assertSame(SqlConflictLog::RULE_INITIAL, $c['rule']);
            $log[$c['field']] = $c['loser_value'];
        }
        ksort($log);
        self::assertSame(['AUDITORS', 'DESCRIPTION', 'TITLE'], array_keys($log));
        self::assertSame('описание B', $log['DESCRIPTION']);
        self::assertSame('  сервер ', $log['TITLE']);
        self::assertSame([], $a->node->conflicts->forGuid($t1), 'стенд 1 не спорит — он источник истины');

        // без дублей: стенд 1 = свои 4 + «Только Б»; стенд 2 = свои 5 + «Отчёт»; «Дубль» стенда 1 ждёт решения
        self::assertCount(5, $a->tasks->rows);
        self::assertCount(6, $b->tasks->rows);
        self::assertSame(['Дубль', 'Отчёт', 'Подзадача', 'Сервер', 'Только Б'], self::titles($a->tasks->rows));
        self::assertSame(['Дубль', 'Дубль', 'Отчёт', 'Подзадача', 'Сервер', 'Только Б'], self::titles($b->tasks->rows));
        $t4 = $this->guidA(TaskHandler::TYPE, $this->ia['t4']);
        self::assertSame(SqlInbox::WAITING_DEP, $b->node->inbox->latestStatusForGuid($t4), 'ждёт решения, без попыток');
        self::assertSame(0, self::rows($b, 'b_tasksync_guid', "ENTITY_TYPE = 'task' AND LOCAL_ID IN (" . $this->ib['d1'] . ',' . $this->ib['d2'] . ')'), 'кандидаты без GUID');
        // пункты и чат: пары связаны, остальное — в обе стороны
        self::assertCount(3, $a->checklists->rows);
        self::assertCount(3, $b->checklists->rows);
        self::assertSame(['Заказать', 'Оплатить', 'Проверить'], self::titles($b->checklists->rows));
        $first = array_values($b->checklists->rows)[0];
        self::assertTrue($first['IS_COMPLETE'], 'отметка стенда 1');
        $chatA = array_values(array_map(static fn(array $m): string => $m['MESSAGE'], $a->chat->rows));
        sort($chatA);
        self::assertSame(['Привет', 'Только Б сообщение'], $chatA);
        self::assertCount(2, $b->chat->rows);
        // пользователи: olga приехала на стенд 1; shared — неоднозначный, ждёт
        self::assertCount(5, $a->users->rows, 'admin, ivan, petr, shared + olga — и только');
        self::assertContains('olga', array_column($a->users->rows, 'LOGIN'));
        self::assertCount(1, $a->files->rows, 'файлы не задвоены');
    }

    public function testEveryPhaseRerunIsIdempotent(): void
    {
        $this->primaryPhase();
        $this->secondaryApply();
        $this->p->sync(15);
        $state = fn(TestNode $n): array => [
            self::rows($n, 'b_tasksync_guid'), self::rows($n, 'b_tasksync_outbox'), self::rows($n, 'b_tasksync_match_candidate'),
            self::rows($n, 'b_tasksync_conflict_log'), \count($n->tasks->rows), \count($n->users->rows),
            $n->db->fetchAll('SELECT ENTITY_TYPE, LOCAL_ID, LOWER(HEX(GUID)) AS G FROM b_tasksync_guid ORDER BY ID'),
        ];
        $beforeA = $state($this->p->a);
        $beforeB = $state($this->p->b);

        self::assertSame(0, Report::sum($this->a->stamp(), 'stamped'));
        self::assertSame(0, Report::sum($this->a->export(), ChangeRecorder::RECORDED));
        $again = $this->b->match();
        self::assertSame(0, Report::sum($again, 'linked'), 'повтор не связывает заново');
        self::assertSame(1, Report::get($again, 'types', 'task', 'ambiguous'), 'нерешённая пара остаётся нерешённой');
        self::assertSame(0, Report::sum($this->b->stamp(), 'stamped'));
        self::assertSame(0, Report::sum($this->b->export(), ChangeRecorder::RECORDED));
        self::assertTrue($this->a->baseline()['already']);
        $this->p->sync(5);

        self::assertSame($beforeA, $state($this->p->a), 'стенд 1 без изменений');
        self::assertSame($beforeB, $state($this->p->b), 'стенд 2 без изменений');
    }

    public function testResolvingAmbiguousPairLinksItAndWakesWaitingEnvelope(): void
    {
        $this->primaryPhase();
        $this->secondaryApply();
        $this->p->sync(15);
        $t4 = $this->guidA(TaskHandler::TYPE, $this->ia['t4']);
        // пока пара не решена, правки кандидатов не уходят
        $this->p->b->tasks->update($this->ib['d1'], ['DESCRIPTION' => 'правка до решения']);
        self::assertSame(ChangeRecorder::PENDING_MATCH, end($this->p->b->events));
        self::assertSame(0, self::rows($this->p->b, 'b_tasksync_outbox', "ENTITY_TYPE = 'task' AND STATUS = 'pending'"));

        $report = $this->b->resolve(TaskHandler::TYPE, $t4, SqlInitialStore::LINK, $this->ib['d1']);
        self::assertSame(1, Report::get($report, 'match', 'types', 'task', 'linked'));
        self::assertSame(SqlInitialStore::RESOLVED, $this->p->b->node->initial->candidate(TaskHandler::TYPE, $t4)['status'] ?? null);
        // второй «Дубль» стенда 2 больше не кандидат — получает свой GUID и уходит на стенд 1
        $this->b->stamp();
        $this->b->export();
        $this->p->advance(61); // hello с deps_epoch будит ждавший конверт стенда 1
        $this->p->sync(15);

        self::assertSame($this->ib['d1'], $this->p->b->node->registry->findByGuid($t4)?->localId);
        self::assertSame('', $this->p->b->tasks->rows[$this->ib['d1']]['DESCRIPTION'], 'побеждает стенд 1');
        self::assertCount(6, $this->p->a->tasks->rows, '+ второй «Дубль» стенда 2');
        self::assertCount(6, $this->p->b->tasks->rows, 'без копии «Дубля» стенда 1');
        self::assertSame(SqlInbox::APPLIED, $this->p->b->node->inbox->latestStatusForGuid($t4));
    }

    public function testAllDistinctResolvesEveryOpenPairAtOnce(): void
    {
        $this->primaryPhase();
        $this->secondaryApply();
        $this->p->sync(15);
        $t4 = $this->guidA(TaskHandler::TYPE, $this->ia['t4']);
        self::assertSame(SqlInitialStore::OPEN, $this->p->b->node->initial->candidate(TaskHandler::TYPE, $t4)['status'] ?? null);

        self::assertSame(0, $this->b->resolveAllDistinct('group')['decided'], 'фильтр по типу');
        $open = \count($this->p->b->node->initial->candidates(SqlInitialStore::OPEN));
        $report = $this->b->resolveAllDistinct();
        self::assertSame($open, $report['decided'], 'все открытые');
        self::assertSame([], $this->p->b->node->initial->candidates(SqlInitialStore::OPEN));
        $this->b->stamp();
        $this->b->export();
        $this->p->advance(61);
        $this->p->sync(15);
        self::assertCount(7, $this->p->a->tasks->rows, 'оба «Дубля» стенда 2 — отдельные задачи');
        self::assertCount(7, $this->p->b->tasks->rows, '+ «Дубль» стенда 1 — отдельной задачей');
    }

    public function testLocalGuidOfSecondaryBecomesAliasOfPrimaryGuid(): void
    {
        // модуль на стенде 2 уже успел выдать задаче свой GUID (ADR-017: он уступает GUID стенда 1)
        $own = $this->p->b->node->registry->registerLocal(TaskHandler::TYPE, $this->ib['t1'], 'b24b')->guid;
        $this->primaryPhase();

        $report = $this->b->match();

        self::assertSame(1, Report::get($report, 'types', 'task', 'rekeyed'));
        $t1 = $this->guidA(TaskHandler::TYPE, $this->ia['t1']);
        self::assertSame($t1, $this->p->b->node->registry->findByLocal(TaskHandler::TYPE, $this->ib['t1'])?->guid);
        self::assertSame($t1, $this->p->b->node->registry->canonical($own), 'прежний GUID — псевдоним');
    }

    public function testMatchRefusesOnPrimaryAndBaselineWaitsForPeer(): void
    {
        $this->primaryPhase();
        try {
            $this->a->match(true);
            self::fail('match на стенде 1');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('стенде 2', $e->getMessage());
        }
        $this->expectException(\RuntimeException::class);
        $this->a->baseline();
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     *
     * @return list<string>
     */
    private static function titles(array $rows): array
    {
        $out = array_values(array_map(static fn(array $r): string => \is_string($r['TITLE'] ?? null) ? $r['TITLE'] : '', $rows));
        sort($out);

        return $out;
    }
}
