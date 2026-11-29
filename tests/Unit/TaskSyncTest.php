<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Tests\Unit;

use Dsefremov\Tasksync\Entity\Group\GroupHandler;
use Dsefremov\Tasksync\Entity\Task\TaskHandler;
use Dsefremov\Tasksync\Entity\User\UserHandler;
use Dsefremov\Tasksync\Tests\Support\Pair;
use Dsefremov\Tasksync\Tests\Support\TestNode;
use PHPUnit\Framework\TestCase;

/** Задачи, пользователи и группы между двумя стендами (#20, #21, #22) */
final class TaskSyncTest extends TestCase
{
    public function testTaskWithUsersMatchedByRulesOrAutocreated(): void
    {
        $p = new Pair();
        $ivanA = $p->a->users->add('ivan', 'ivan@corp.test', 'emp-7');
        $olgaA = $p->a->users->add('olga', 'olga@corp.test', '', active: false);
        $petrA = $p->a->users->add('petr', 'petr@corp.test');
        $p->b->users->add('bot', '', '', system: true);
        $ivanB = $p->b->users->add('i.ivanov', 'ivanov@other.test', 'emp-7'); // совпадение по XML_ID
        $petrB = $p->b->users->add('petr.s', 'PETR@corp.test');                // по email (без учёта регистра)

        $idA = $p->a->tasks->add([
            'TITLE' => 'Сервер', 'DESCRIPTION' => 'заказать', 'PRIORITY' => 2, 'DEADLINE' => '2026-12-01T15:00:00+00:00',
            'CREATED_BY' => 1, 'RESPONSIBLE_ID' => $ivanA, 'AUDITORS' => [$olgaA], 'ACCOMPLICES' => [$petrA],
            'TAGS' => ['infra'], 'UF' => ['UF_PROJECT' => 'X-1', 'UF_SYNC_UID' => 'не переносится'],
        ]);
        $p->sync();

        $guid = $p->a->guidOf($idA, TaskHandler::TYPE);
        $idB = (int) $p->b->localIdOf($guid);
        $task = $p->b->tasks->get($idB);
        self::assertNotNull($task);
        self::assertSame('Сервер', $task['TITLE']);
        self::assertSame('2026-12-01T15:00:00+00:00', $task['DEADLINE']);
        self::assertSame(1, $task['CREATED_BY'], 'admin найден по логину');
        self::assertSame($ivanB, $task['RESPONSIBLE_ID']);
        self::assertSame([$petrB], $task['ACCOMPLICES']);
        $auditors = $task['AUDITORS'];
        self::assertIsArray($auditors);
        $olgaB = $auditors[0] ?? 0;
        self::assertIsInt($olgaB);
        self::assertSame(['LOGIN' => 'olga', 'EMAIL' => 'olga@corp.test', 'XML_ID' => '', 'NAME' => 'Olga', 'LAST_NAME' => '', 'ACTIVE' => false, 'created' => true], $p->b->users->rows[$olgaB], 'создана неактивной, как на источнике');
        self::assertSame(['infra'], $task['TAGS']);
        self::assertSame(['UF_PROJECT' => 'X-1'], $task['UF'], 'UF_SYNC_UID не поле данных');
        // GUID пользователей общие, дублей нет
        foreach ([[1, 1], [$ivanA, $ivanB], [$petrA, $petrB], [$olgaA, $olgaB]] as [$a, $b]) {
            self::assertSame($p->a->guidOf($a, UserHandler::TYPE), $p->b->guidOf($b, UserHandler::TYPE));
        }
        self::assertCount(5, $p->b->users->rows, 'создана только olga');
        // повтор: та же olga во второй задаче и повторная доставка — второго пользователя с её GUID нет
        $p->advance(5);
        $p->a->tasks->add(['TITLE' => 'ещё', 'CREATED_BY' => $olgaA, 'RESPONSIBLE_ID' => $olgaA]);
        $p->sync();
        self::assertCount(5, $p->b->users->rows);
        self::assertSame([], $p->b->outboxStats(), 'применение не породило отправку (нет петли)');
        self::assertSame([], $p->b->node->conflicts->forGuid($p->a->guidOf(1, UserHandler::TYPE)), 'сопоставление — не конфликт полей');
    }

    public function testGroupMatchedByNameOrCreatedWithOwner(): void
    {
        $p = new Pair();
        $gA = $p->a->groups->create(['NAME' => 'Инфраструктура', 'DESCRIPTION' => '', 'OWNER_ID' => 1, 'VISIBLE' => true, 'OPENED' => false]);
        $hA = $p->a->groups->create(['NAME' => 'Новая', 'DESCRIPTION' => 'описание', 'OWNER_ID' => 1, 'VISIBLE' => false, 'OPENED' => true]);
        $gB = $p->b->groups->create(['NAME' => 'Инфраструктура', 'DESCRIPTION' => 'другое', 'OWNER_ID' => 1, 'VISIBLE' => true, 'OPENED' => true]);
        $t1 = $p->a->tasks->add(['TITLE' => 'в группе', 'CREATED_BY' => 1, 'RESPONSIBLE_ID' => 1, 'GROUP_ID' => $gA]);
        $t2 = $p->a->tasks->add(['TITLE' => 'в новой', 'CREATED_BY' => 1, 'RESPONSIBLE_ID' => 1, 'GROUP_ID' => $hA]);
        $p->sync();

        self::assertSame($gB, $p->b->tasks->get((int) $p->b->localIdOf($p->a->guidOf($t1, TaskHandler::TYPE)))['GROUP_ID'] ?? null);
        $hB = $p->b->tasks->get((int) $p->b->localIdOf($p->a->guidOf($t2, TaskHandler::TYPE)))['GROUP_ID'] ?? null;
        self::assertIsInt($hB);
        self::assertSame(['NAME' => 'Новая', 'DESCRIPTION' => 'описание', 'OWNER_ID' => 1, 'VISIBLE' => false, 'OPENED' => true], $p->b->groups->rows[$hB]);
        self::assertSame('другое', $p->b->groups->rows[$gB]['DESCRIPTION'], 'найденная группа не меняется');
        self::assertSame($p->a->guidOf($gA, GroupHandler::TYPE), $p->b->guidOf($gB, GroupHandler::TYPE));
    }

    public function testEditsBothWaysWithoutLoopAndSameFieldConflict(): void
    {
        $p = new Pair();
        $idA = $p->a->tasks->add(['TITLE' => 'v1', 'DESCRIPTION' => 'd1', 'CREATED_BY' => 1, 'RESPONSIBLE_ID' => 1, 'AUDITORS' => [1]]);
        $p->sync();
        $guid = $p->a->guidOf($idA, TaskHandler::TYPE);
        $idB = (int) $p->b->localIdOf($guid);

        $p->advance(5);
        $p->b->tasks->update($idB, ['DESCRIPTION' => 'd2 с B', 'STATUS' => 3]);
        $p->sync();
        self::assertSame('d2 с B', $p->a->tasks->get($idA)['DESCRIPTION'] ?? null);
        self::assertSame(3, $p->a->tasks->get($idA)['STATUS'] ?? null);
        self::assertSame(['sent' => 2], $p->a->outboxStats(), 'на A ушли только admin (зависимость) и создание задачи');

        $p->advance(5);
        $p->a->tasks->update($idA, ['TITLE' => 'A: заголовок']);
        $p->timeB->advanceSeconds(2);
        $p->b->tasks->update($idB, ['TITLE' => 'B: заголовок позже']);
        $p->sync();
        self::assertSame('B: заголовок позже', $p->a->tasks->get($idA)['TITLE'] ?? null);
        self::assertSame('B: заголовок позже', $p->b->tasks->get($idB)['TITLE'] ?? null);
        $fields = array_column(array_merge($p->a->node->conflicts->forGuid($guid), $p->b->node->conflicts->forGuid($guid)), 'field');
        self::assertContains('TITLE', $fields);
    }

    public function testParentTaskIsResolvedByGuid(): void
    {
        $p = new Pair();
        $parentA = $p->a->tasks->add(['TITLE' => 'родитель', 'CREATED_BY' => 1, 'RESPONSIBLE_ID' => 1]);
        $childA = $p->a->tasks->add(['TITLE' => 'подзадача', 'CREATED_BY' => 1, 'RESPONSIBLE_ID' => 1, 'PARENT_ID' => $parentA]);
        $p->sync();
        $parentB = $p->b->localIdOf($p->a->guidOf($parentA, TaskHandler::TYPE));
        $childB = (int) $p->b->localIdOf($p->a->guidOf($childA, TaskHandler::TYPE));
        self::assertSame($parentB, $p->b->tasks->get($childB)['PARENT_ID'] ?? null);
    }

    public function testDeleteGoesToBinIdempotentAndRestoreComesBack(): void
    {
        $p = new Pair();
        $idA = $p->a->tasks->add(['TITLE' => 'в корзину', 'CREATED_BY' => 1, 'RESPONSIBLE_ID' => 1, 'TAGS' => ['x']]);
        $p->sync();
        $guid = $p->a->guidOf($idA, TaskHandler::TYPE);
        $idB = (int) $p->b->localIdOf($guid);

        $p->advance(5);
        $p->a->tasks->delete($idA);
        $p->sync();
        self::assertNull($p->b->tasks->get($idB));
        self::assertArrayHasKey($idB, $p->b->tasks->bin, 'на B — в корзине, а не стёрта');
        self::assertTrue($p->b->node->registry->findByGuid($guid)?->isDeleted());

        $p->advance(5);
        $p->a->tasks->restore($idA);
        $p->sync();
        self::assertSame('в корзину', $p->b->tasks->get($idB)['TITLE'] ?? null, 'восстановлена из корзины B');
        self::assertSame(['x'], $p->b->tasks->get($idB)['TAGS'] ?? null);
        self::assertFalse($p->b->node->registry->findByGuid($guid)?->isDeleted());

        // повторное удаление с обеих сторон: одна запись в корзине, надгробие сохраняется
        $p->advance(5);
        $p->a->tasks->delete($idA);
        $p->b->tasks->delete($idB);
        $p->sync();
        self::assertTrue($p->a->node->registry->findByGuid($guid)?->isDeleted());
        self::assertTrue($p->b->node->registry->findByGuid($guid)?->isDeleted());
        self::assertArrayHasKey($idA, $p->a->tasks->bin);
        self::assertArrayHasKey($idB, $p->b->tasks->bin);
    }

    public function testSecondDeleteAfterRestoreIsNotDroppedAsDuplicate(): void
    {
        $p = new Pair();
        $idA = $p->a->tasks->add(['TITLE' => 'дважды', 'CREATED_BY' => 1, 'RESPONSIBLE_ID' => 1]);
        $p->sync();
        $idB = (int) $p->b->localIdOf($p->a->guidOf($idA, TaskHandler::TYPE));
        foreach ([1, 2] as $round) {
            $p->advance(5);
            $p->a->tasks->delete($idA);
            $p->sync();
            self::assertNull($p->b->tasks->get($idB), "удаление №$round дошло");
            $p->advance(5);
            $p->a->tasks->restore($idA);
            $p->sync();
            self::assertNotNull($p->b->tasks->get($idB), "восстановление №$round дошло");
        }
        // регрессия PR #37: delete → restore → delete — итог на обоих стендах «в корзине»
        $p->advance(5);
        $p->a->tasks->delete($idA);
        $p->sync();
        self::assertNull($p->a->tasks->get($idA));
        self::assertNull($p->b->tasks->get($idB), 'третье удаление дошло');
        self::assertArrayHasKey($idA, $p->a->tasks->bin, 'A: в корзине');
        self::assertArrayHasKey($idB, $p->b->tasks->bin, 'B: в корзине, а не стёрта');
        self::assertTrue((bool) $p->b->node->registry->findByGuid($p->a->guidOf($idA, TaskHandler::TYPE))?->isDeleted());
        self::assertSame([], self::outbox($p->a, 'dead'));
        self::assertSame([], self::outbox($p->a, 'failed'));
    }

    public function testDeleteBeatsConcurrentEdit(): void
    {
        $p = new Pair();
        $idA = $p->a->tasks->add(['TITLE' => 'спорная', 'CREATED_BY' => 1, 'RESPONSIBLE_ID' => 1]);
        $p->sync();
        $guid = $p->a->guidOf($idA, TaskHandler::TYPE);
        $idB = (int) $p->b->localIdOf($guid);

        $p->advance(5);
        $p->a->tasks->delete($idA);
        $p->timeB->advanceSeconds(3);
        $p->b->tasks->update($idB, ['TITLE' => 'правка B позже удаления']);
        $p->sync();

        self::assertNull($p->a->tasks->get($idA));
        self::assertNull($p->b->tasks->get($idB), 'удаление побеждает');
        $logged = array_merge($p->a->node->conflicts->forGuid($guid), $p->b->node->conflicts->forGuid($guid));
        self::assertSame([['TITLE', 'delete_wins']], array_map(static fn(array $c): array => [$c['field'], $c['rule']], $logged), 'в журнале только изменённое поле');
    }

    public function testDependencyOverLimitWaitsWithoutAttemptsAndWakesWhenLimitRaised(): void
    {
        $p = new Pair(userLimitB: 1);
        $u1 = $p->a->users->add('new1', 'new1@corp.test');
        $u2 = $p->a->users->add('new2', 'new2@corp.test');
        $idA = $p->a->tasks->add(['TITLE' => 'двое новых', 'CREATED_BY' => 1, 'RESPONSIBLE_ID' => $u1, 'ACCOMPLICES' => [$u2]]);
        $p->sync();
        $other = $p->a->tasks->add(['TITLE' => 'обычная', 'CREATED_BY' => 1, 'RESPONSIBLE_ID' => $u1]);
        $p->sync();

        self::assertCount(2, $p->b->users->rows, 'создан только один (лимит 1)');
        self::assertSame(1, $p->b->userLimit->used());
        $taskGuid = (string) $p->a->guidOf($idA, TaskHandler::TYPE);
        self::assertNull($p->b->localIdOf($taskGuid), 'задача ждёт зависимость');
        self::assertNotNull($p->b->localIdOf((string) $p->a->guidOf($other, TaskHandler::TYPE)), 'остальной поток не заблокирован');
        $signals = array_column($p->b->node->signalLog->recent(10, 'autocreate_limit'), 'message');
        self::assertCount(1, $signals);
        self::assertStringContainsString('new2', (string) $signals[0]);
        $waiting = self::outbox($p->a, 'waiting_dep');
        self::assertSame([[UserHandler::TYPE, 0], [TaskHandler::TYPE, 0]], array_map(static fn(array $r): array => [$r['ENTITY_TYPE'], $r['ATTEMPTS']], $waiting), 'пользователь и задача ждут без расхода попыток');
        self::assertCount(2, $p->a->node->signalLog->recent(10, 'waiting_dep'), 'сигнал — один раз на запись');

        // перепроверка — раз в час, не чаще
        $calls = $p->toB->calls;
        $p->advance(1800);
        $p->sync();
        self::assertSame($calls, $p->toB->calls, 'в течение часа не повторяется');
        $p->advance(1900);
        $p->sync();
        self::assertSame($calls + 1, $p->toB->calls, 'через час — одна перепроверка');
        self::assertCount(2, self::outbox($p->a, 'waiting_dep'));
        self::assertSame(0, self::outbox($p->a, 'waiting_dep')[0]['ATTEMPTS']);
        self::assertCount(2, $p->a->node->signalLog->recent(10, 'waiting_dep'), 'повторных сигналов нет');

        // на B подняли лимит — deps_epoch в hello, A перепроверяет сразу, не дожидаясь часа
        $p->b->userLimit->setLimit(5);
        $p->advance(61);
        $p->sync();
        $idB = $p->b->localIdOf($taskGuid);
        self::assertNotNull($idB, 'задача дошла после подъёма лимита');
        self::assertCount(3, $p->b->users->rows);
        self::assertSame([], self::outbox($p->a, 'waiting_dep'));
        self::assertSame([], self::outbox($p->a, 'dead'));
    }

    public function testWaitingWakesWhenUserAppearsOnReceiver(): void
    {
        $p = new Pair(userLimitB: 0);
        $u1 = $p->a->users->add('new1', 'new1@corp.test');
        $idA = $p->a->tasks->add(['TITLE' => 'ждёт new1', 'CREATED_BY' => 1, 'RESPONSIBLE_ID' => $u1]);
        $p->sync();
        self::assertCount(2, self::outbox($p->a, 'waiting_dep'));

        $u1B = $p->b->users->add('new1', 'new1@corp.test'); // администратор B завёл пользователя
        $p->b->node->bumpDepsEpoch();                         // на портале — обработчик main:OnAfterUserAdd
        $p->advance(61);
        $p->sync();
        $idB = $p->b->localIdOf((string) $p->a->guidOf($idA, TaskHandler::TYPE));
        self::assertNotNull($idB);
        self::assertSame($u1B, $p->b->tasks->get((int) $idB)['RESPONSIBLE_ID'] ?? null, 'сопоставлен с заведённым');
        self::assertSame([], self::outbox($p->a, 'waiting_dep'));
    }

    public function testChangesApplyAsKnownAuthorOtherwiseAsTechUser(): void
    {
        $p = new Pair();
        $ivanA = $p->a->users->add('ivan', 'ivan@corp.test');
        $idA = $p->a->tasks->add(['TITLE' => 't', 'CREATED_BY' => 1, 'RESPONSIBLE_ID' => $ivanA]);
        $p->sync();
        $idB = (int) $p->b->localIdOf((string) $p->a->guidOf($idA, TaskHandler::TYPE));
        $ivanB = (int) $p->b->localIdOf((string) $p->a->guidOf($ivanA, UserHandler::TYPE));
        self::assertSame(['add', $idB, TestNode::TECH_USER_ID], end($p->b->tasks->changedBy), 'автор неизвестен (CLI) — технический пользователь');

        $p->a->tasks->currentUser = $ivanA; // правит ivan в браузере
        $p->a->tasks->update($idA, ['TITLE' => 't2']);
        $p->a->tasks->delete($idA);
        $p->sync();
        self::assertSame(['delete', $idB, $ivanB], end($p->b->tasks->changedBy), 'от имени автора по GUID');
        self::assertSame($ivanB, $p->b->tasks->binOwner[$idB], 'владелец записи корзины — автор, не «<Без имени>»');
        self::assertNotContains(0, $p->a->tasks->binOwner + $p->b->tasks->binOwner);
    }

    public function testWaitingLongerThanSevenDaysGoesDeadWithGap(): void
    {
        $p = new Pair(userLimitB: 0);
        $u1 = $p->a->users->add('new1', 'new1@corp.test');
        $idA = $p->a->tasks->add(['TITLE' => 'неделя', 'CREATED_BY' => 1, 'RESPONSIBLE_ID' => $u1]);
        $p->sync();
        self::assertCount(2, self::outbox($p->a, 'waiting_dep'));

        for ($h = 0; $h < 7 * 24 + 2; ++$h) {
            $p->advance(3600);
            $p->sync();
        }
        $dead = self::outbox($p->a, 'dead');
        self::assertCount(2, $dead, 'ожидание дольше 7 дней — dead');
        self::assertSame(['sent', 'sent'], array_column($dead, 'GAP_STATE'), 'seq закрыты gap-конвертами (ADR-012)');
        self::assertSame(0, $dead[0]['ATTEMPTS'], 'попытки не расходовались');
        $taskGuid = (string) $p->a->guidOf($idA, TaskHandler::TYPE);
        self::assertContains($taskGuid, array_column($p->b->node->dirty->all(), 'guid'), 'GUID у получателя — на сверку');
        self::assertSame($p->a->node->cursors->get('out_seq'), $p->b->node->cursors->get('applied_seq:b24a'), 'водяной знак пошёл дальше');
    }

    public function testSameAdminOnBothStandsGetsCanonicalGuidAndAlias(): void
    {
        $p = new Pair();
        // admin есть на обоих стендах; оба успели поставить задачи до первой синхронизации
        $tA = $p->a->tasks->add(['TITLE' => 'A', 'CREATED_BY' => 1, 'RESPONSIBLE_ID' => 1]);
        $tB = $p->b->tasks->add(['TITLE' => 'B', 'CREATED_BY' => 1, 'RESPONSIBLE_ID' => 1]);
        $guidB = (string) $p->b->guidOf(1, UserHandler::TYPE); // локальный GUID стенда 2 — до синхронизации
        $p->sync();
        $p->advance(61);
        $p->sync();

        $canonical = (string) $p->a->guidOf(1, UserHandler::TYPE);
        self::assertNotSame($canonical, $guidB);
        self::assertSame($canonical, $p->b->guidOf(1, UserHandler::TYPE), 'на B — канонический GUID стенда 1');
        self::assertSame($canonical, $p->b->node->registry->findByGuid($guidB)?->guid, 'GUID B — псевдоним на B');
        self::assertSame(1, $p->b->node->registry->findByGuid($canonical)?->localId, 'привязка записи не менялась');
        self::assertCount(1, $p->a->users->rows, 'дубль admin не создан');
        self::assertCount(1, $p->b->users->rows, 'дубль admin не создан');
        self::assertSame(1, $p->b->tasks->get((int) $p->b->localIdOf((string) $p->a->guidOf($tA, TaskHandler::TYPE)))['RESPONSIBLE_ID'] ?? null);
        self::assertSame(1, $p->a->tasks->get((int) $p->a->localIdOf((string) $p->b->guidOf($tB, TaskHandler::TYPE)))['RESPONSIBLE_ID'] ?? null);
        self::assertSame([], $p->a->node->signalLog->recent(10, 'guid_collision'));
        self::assertSame([], $p->b->node->signalLog->recent(10, 'guid_collision'));
        $alias = array_merge($p->a->node->signalLog->recent(10, 'guid_alias'), $p->b->node->signalLog->recent(10, 'guid_alias'));
        self::assertNotEmpty($alias, 'сигнал о псевдониме');
        self::assertSame(['info'], array_values(array_unique(array_column($alias, 'level'))), 'уровень info');
        self::assertSame([], self::outbox($p->a, 'dead'));
        self::assertSame([], self::outbox($p->b, 'dead'));
        self::assertSame([], self::outbox($p->a, 'waiting_dep'));
        self::assertSame([], self::outbox($p->b, 'waiting_dep'));
    }

    public function testAliasOnPrimaryWhenSecondStandSendsFirst(): void
    {
        $p = new Pair();
        $p->a->tasks->add(['TITLE' => 'A', 'CREATED_BY' => 1, 'RESPONSIBLE_ID' => 1]);
        $tB = $p->b->tasks->add(['TITLE' => 'B', 'CREATED_BY' => 1, 'RESPONSIBLE_ID' => 1]);
        $guidB = (string) $p->b->guidOf(1, UserHandler::TYPE);
        $p->workerB->runOnce(); // B успел отправить своего admin раньше, чем узнал канонический GUID
        $p->sync();
        $p->advance(61);
        $p->sync();

        $canonical = (string) $p->a->guidOf(1, UserHandler::TYPE);
        self::assertSame($canonical, $p->a->node->registry->findByGuid($guidB)?->guid, 'GUID B — псевдоним на A');
        self::assertSame($canonical, $p->b->guidOf(1, UserHandler::TYPE), 'B перешёл на канонический GUID');
        self::assertSame(1, $p->a->tasks->get((int) $p->a->localIdOf((string) $p->b->guidOf($tB, TaskHandler::TYPE)))['RESPONSIBLE_ID'] ?? null);
        self::assertCount(1, $p->a->users->rows);
        self::assertCount(1, $p->b->users->rows);
        self::assertSame([], $p->a->node->signalLog->recent(10, 'guid_collision'));
        self::assertSame([], $p->b->node->signalLog->recent(10, 'guid_collision'));
    }

    public function testAmbiguousMatchNeedsManualResolution(): void
    {
        $p = new Pair();
        $u = $p->a->users->add('anna', 'anna@corp.test');
        $p->b->users->add('anna.1', 'anna@corp.test');
        $p->b->users->add('anna.2', 'ANNA@corp.test');
        $idA = $p->a->tasks->add(['TITLE' => 'кому?', 'CREATED_BY' => 1, 'RESPONSIBLE_ID' => $u]);
        $p->sync();

        self::assertCount(1, $p->b->node->signalLog->recent(10, 'match_ambiguous'));
        self::assertStringContainsString('2 кандидатов', $p->b->node->signalLog->recent(10, 'match_ambiguous')[0]['message']);
        self::assertCount(3, $p->b->users->rows, 'никого не создали и не выбрали наугад');
        self::assertNull($p->b->localIdOf((string) $p->a->guidOf($idA, TaskHandler::TYPE)));
        self::assertSame([TaskHandler::TYPE], array_column(self::outbox($p->a, 'waiting_dep'), 'ENTITY_TYPE'), 'задача ждёт ручного разрешения без расхода попыток');
        self::assertSame([UserHandler::TYPE], array_column(self::outbox($p->a, 'failed'), 'ENTITY_TYPE'));
    }

    /** @return list<array{ENTITY_TYPE: string, ATTEMPTS: int, GAP_STATE: string|null}> */
    private static function outbox(TestNode $node, string $status): array
    {
        $out = [];
        foreach ($node->node->db->fetchAll('SELECT ENTITY_TYPE, ATTEMPTS, GAP_STATE FROM b_tasksync_outbox WHERE STATUS = ? ORDER BY ID', [$status]) as $row) {
            $out[] = [
                'ENTITY_TYPE' => (string) $row['ENTITY_TYPE'],
                'ATTEMPTS' => is_numeric($row['ATTEMPTS']) ? (int) $row['ATTEMPTS'] : -1,
                'GAP_STATE' => $row['GAP_STATE'] === null ? null : (string) $row['GAP_STATE'],
            ];
        }

        return $out;
    }
}
