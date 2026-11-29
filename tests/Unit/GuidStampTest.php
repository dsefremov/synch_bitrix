<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Tests\Unit;

use Dsefremov\Tasksync\Entity\Task\TaskHandler;
use Dsefremov\Tasksync\Initial\InitialSync;
use Dsefremov\Tasksync\Sync\ChangeRecorder;
use Dsefremov\Tasksync\Sync\SyncContext;
use Dsefremov\Tasksync\Tests\Support\FakeInventory;
use Dsefremov\Tasksync\Tests\Support\FakeTime;
use Dsefremov\Tasksync\Tests\Support\FakeUfProbe;
use Dsefremov\Tasksync\Tests\Support\Report;
use Dsefremov\Tasksync\Tests\Support\TestNode;
use PHPUnit\Framework\TestCase;

/** #26: простановка GUID существующим сущностям стенда 1 — только реестр (ADR-004), пачками, повторяемо */
final class GuidStampTest extends TestCase
{
    /** @return array{0: TestNode, 1: array<string, int>} */
    private function portal(string $nodeId = 'b24a'): array
    {
        $n = new TestNode($nodeId, $nodeId === 'b24a' ? 'b24b' : 'b24a', new FakeTime());
        // данные, существовавшие до установки модуля: без событий
        $ids = SyncContext::applying(static function () use ($n): array {
            $ivan = $n->users->add('ivan', 'ivan@corp.test');
            $n->users->add('bot', '', '', true, true); // системный — не синхронизируется
            $group = $n->groups->create(['NAME' => 'Инфра', 'DESCRIPTION' => '', 'OWNER_ID' => $ivan, 'VISIBLE' => true, 'OPENED' => false]);
            $file = $n->files->upload('spec.txt', 'SPEC');
            $t1 = $n->tasks->add(['TITLE' => 'Сервер', 'CREATED_BY' => $ivan, 'RESPONSIBLE_ID' => $ivan, 'GROUP_ID' => $group, 'FILES' => [$file]]);
            $t2 = $n->tasks->add(['TITLE' => 'Отчёт', 'CREATED_BY' => 1, 'RESPONSIBLE_ID' => $ivan]);
            $n->checklists->add($t1, 0, ['TITLE' => 'Заказать', 'IS_COMPLETE' => false, 'IS_IMPORTANT' => false, 'SORT_INDEX' => 1]);
            $n->chat->post($t1, $ivan, 'Привет');

            return ['ivan' => $ivan, 't1' => $t1, 't2' => $t2];
        });

        return [$n, $ids];
    }

    private static function rows(TestNode $n, string $table): int
    {
        return (int) ($n->db->fetchOne('SELECT COUNT(*) AS C FROM ' . $table)['C'] ?? 0);
    }

    /** @return array<string, string> тип:ID → GUID */
    private static function guids(TestNode $n): array
    {
        $out = [];
        foreach ($n->db->fetchAll('SELECT ENTITY_TYPE, LOCAL_ID, LOWER(HEX(GUID)) AS G FROM b_tasksync_guid ORDER BY ID') as $r) {
            $out[$r['ENTITY_TYPE'] . ':' . $r['LOCAL_ID']] = (string) $r['G'];
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $report
     *
     * @return list<string>
     */
    private static function codes(array $report): array
    {
        $out = [];
        foreach (Report::arr($report, 'anomalies') as $a) {
            self::assertIsArray($a);
            $out[] = (string) (\is_string($a['code'] ?? null) ? $a['code'] : '');
        }

        return $out;
    }

    public function testDryRunReportsFullPlanAndWritesNothing(): void
    {
        [$n] = $this->portal();
        $sync = new InitialSync($n->node, new FakeInventory($n));

        $report = $sync->stamp(true);

        self::assertTrue(Report::get($report, 'dry_run'));
        self::assertSame(2, Report::get($report, 'types', 'user', 'will_stamp'), 'admin и ivan; бот — пропущен');
        self::assertSame(1, Report::get($report, 'types', 'user', 'skipped'));
        self::assertSame(1, Report::get($report, 'types', 'group', 'will_stamp'));
        self::assertSame(1, Report::get($report, 'types', 'file', 'will_stamp'));
        self::assertSame(2, Report::get($report, 'types', 'task', 'will_stamp'));
        self::assertSame(1, Report::get($report, 'types', 'checklist_item', 'will_stamp'));
        self::assertSame(1, Report::get($report, 'types', 'chat_message', 'will_stamp'));
        foreach (['b_tasksync_guid', 'b_tasksync_stamp_progress', 'b_tasksync_initial_run', 'b_tasksync_outbox', 'b_tasksync_owner'] as $table) {
            self::assertSame(0, self::rows($n, $table), $table . ': пробный прогон ничего не пишет');
        }
    }

    public function testStampRegistersOnceRerunKeepsGuidsAndCreatesNoDuplicates(): void
    {
        [$n] = $this->portal();
        $sync = new InitialSync($n->node, new FakeInventory($n));

        $first = $sync->stamp();
        self::assertSame(2, Report::get($first, 'types', 'task', 'stamped'));
        self::assertSame(8, self::rows($n, 'b_tasksync_guid'), '2 пользователя, группа, файл, 2 задачи, пункт, сообщение');
        self::assertSame(0, self::rows($n, 'b_tasksync_outbox'), 'простановка не отправляет — это делает export');
        $guids = self::guids($n);

        $second = $sync->stamp();
        self::assertSame(0, Report::get($second, 'types', 'task', 'stamped'));
        self::assertSame(2, Report::get($second, 'types', 'task', 'already'));
        self::assertSame($guids, self::guids($n), 'повтор не меняет GUID');
        self::assertSame(2, self::rows($n, 'b_tasksync_initial_run'), 'отчёт каждого запуска сохранён');
        self::assertSame(1, (int) ($n->db->fetchOne("SELECT COUNT(*) AS C FROM b_tasksync_stamp_progress WHERE PHASE = 'stamp' AND ENTITY_TYPE = 'task' AND DONE = 1")['C'] ?? 0));
    }

    public function testLimitInterruptsAndResumeContinuesFromCheckpoint(): void
    {
        [$n] = $this->portal();
        $sync = new InitialSync($n->node, new FakeInventory($n));

        $part = $sync->stamp(false, null, 3, false, 2);
        self::assertTrue($part['interrupted'] ?? false);
        self::assertSame(3, self::rows($n, 'b_tasksync_guid'));
        self::assertSame(['last_id' => 1, 'done' => false], $n->node->initial->progress(InitialSync::PHASE_STAMP, 'group'), 'чекпоинт: группа 1 проставлена, конец перечня ещё не виден');

        $rest = $sync->stamp();
        self::assertSame(8, self::rows($n, 'b_tasksync_guid'), 'продолжение с чекпоинта — без дублей');
        self::assertSame(0, Report::get($rest, 'types', 'user', 'stamped'), 'пользователи уже проставлены');
        self::assertSame(1, Report::get($rest, 'types', 'file', 'stamped'));
        self::assertSame(['seen' => 0, 'already' => 0, 'stamped' => 0, 'will_stamp' => 0, 'skipped' => 0, 'pending_match' => 0, 'same_content' => 0], Report::get($rest, 'types', 'group'), 'группы — с чекпоинта, после ID 1');
    }

    public function testAnomaliesAreReported(): void
    {
        [$n, $ids] = $this->portal();
        SyncContext::applying(static fn(): int => $n->tasks->add(['TITLE' => '  ', 'CREATED_BY' => 1, 'RESPONSIBLE_ID' => 1]));
        $n->node->registry->registerLocal(TaskHandler::TYPE, 999, 'b24a'); // запись реестра без задачи
        $uf = new FakeUfProbe(['task' => [$ids['t1'] => 'AAAA', $ids['t2'] => 'aaaa']]);
        $sync = new InitialSync($n->node, new FakeInventory($n), $uf);

        $report = $sync->stamp(true);

        $codes = self::codes($report);
        self::assertContains('empty_title', $codes);
        self::assertContains('registry_orphan', $codes);
        self::assertContains('uf_field_present', $codes);
        self::assertContains('uf_duplicate', $codes);
        self::assertNotContains('uf_differs', $codes, 'в пробном прогоне GUID ещё нет — сравнивать не с чем');

        $sync->stamp();
        $codes = self::codes($sync->stamp());
        self::assertContains('uf_differs', $codes, 'UF_SYNC_UID не совпадает с реестром');
        self::assertSame(0, \count(array_filter($n->tasks->rows, static fn(array $t): bool => \is_array($t['UF'] ?? null) && isset($t['UF']['UF_SYNC_UID']))), 'UF_SYNC_UID не пишется (ADR-004)');
    }

    public function testMessagesOfDeletedTasksAndFileCopiesGetNoOwnGuid(): void
    {
        [$n, $ids] = $this->portal();
        SyncContext::applying(static function () use ($n, $ids): void {
            // чат задачи остаётся после её удаления (портал), его сообщения не синхронизируются
            $gone = $n->tasks->add(['TITLE' => 'Удалённая', 'CREATED_BY' => 1, 'RESPONSIBLE_ID' => 1]);
            $n->chat->post($gone, 1, 'в чате удалённой задачи');
            $n->tasks->delete($gone);
            // «прикрепить с Диска» в чат: копия файла задачи — тот же GUID (NodeRefs), не своя запись
            $n->chat->add($ids['t1'], $ids['ivan'], 'смета', '2026-11-29T10:20:00+00:00', 'marker', [500]);
        });
        $sync = new InitialSync($n->node, new FakeInventory($n));

        $report = $sync->stamp();

        self::assertSame(1, Report::get($report, 'types', 'chat_message', 'skipped'), 'сообщение удалённой задачи');
        self::assertSame(2, Report::get($report, 'types', 'chat_message', 'stamped'));
        self::assertSame(1, Report::get($report, 'types', 'file', 'stamped'));
        self::assertSame(1, Report::get($report, 'types', 'file', 'same_content'), 'копия файла в чате');
        self::assertSame([], array_values(array_filter(self::codes($report), static fn(string $c): bool => $c === 'registry_orphan')), 'без сирот в реестре');
    }

    public function testSecondaryStandRefusesToStampBeforeMatch(): void
    {
        [$n] = $this->portal('b24b');
        $sync = new InitialSync($n->node, new FakeInventory($n));

        self::assertSame(2, Report::get($sync->stamp(true), 'types', 'task', 'will_stamp'), 'пробный прогон можно');
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('сначала сопоставление');
        $sync->stamp();
    }

    public function testExportEnqueuesEachStampedEntityOnceAndRerunIsEcho(): void
    {
        [$n] = $this->portal();
        $sync = new InitialSync($n->node, new FakeInventory($n));
        $sync->hold(true);
        $sync->stamp();

        $first = $sync->export();
        self::assertSame([ChangeRecorder::RECORDED => 2], Report::get($first, 'types', 'task'));
        self::assertSame(8, self::rows($n, 'b_tasksync_outbox'));

        $second = $sync->export();
        self::assertSame(['already' => 2], Report::get($second, 'types', 'task'), 'повтор ничего не записывает');
        self::assertSame(8, self::rows($n, 'b_tasksync_outbox'), 'без новых записей outbox');
        self::assertTrue(InitialSync::held($n->node), 'пауза до baseline');
    }
}
