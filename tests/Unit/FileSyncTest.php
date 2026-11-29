<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Tests\Unit;

use Dsefremov\Tasksync\Entity\Chat\ChatMessageHandler;
use Dsefremov\Tasksync\Entity\File\FileHandler;
use Dsefremov\Tasksync\Entity\Task\TaskHandler;
use Dsefremov\Tasksync\Sync\Endpoint;
use Dsefremov\Tasksync\Tests\Support\FakeTime;
use Dsefremov\Tasksync\Tests\Support\Pair;
use Dsefremov\Tasksync\Tests\Support\TestNode;
use Dsefremov\Tasksync\Transport\CurlPeerClient;
use Dsefremov\Tasksync\Transport\Signer;
use PHPUnit\Framework\TestCase;

/** #25: файлы задач и комментариев (ARCH 3.7) */
final class FileSyncTest extends TestCase
{
    private Pair $p;
    private int $ivanA;
    private int $taskA;
    private int $taskB;

    protected function setUp(): void
    {
        $this->setUpPair(new Pair());
    }

    private function setUpPair(Pair $p): void
    {
        $this->p = $p;
        $this->ivanA = $this->p->a->users->add('ivan', 'ivan@corp.test');
        $this->taskA = $this->p->a->tasks->add(['TITLE' => 'с файлами', 'CREATED_BY' => 1, 'RESPONSIBLE_ID' => $this->ivanA]);
        $this->p->sync();
        $this->taskB = (int) $this->p->b->localIdOf($this->p->a->guidOf($this->taskA, TaskHandler::TYPE));
    }

    /** @return list<int> */
    private function filesB(): array
    {
        $ids = [];
        foreach ((array) $this->p->b->tasks->rows[$this->taskB]['FILES'] as $id) {
            $ids[] = \is_int($id) ? $id : 0;
        }

        return $ids;
    }

    private static function fileGuids(TestNode $n): int
    {
        $row = $n->node->db->fetchOne("SELECT COUNT(*) AS C FROM b_tasksync_guid WHERE ENTITY_TYPE = 'file'");

        return \is_numeric($row['C'] ?? null) ? (int) $row['C'] : -1;
    }

    /** @return array{status: string, attempts: int, next_at: int, error: string|null} */
    private function jobB(string $guid): array
    {
        $job = $this->p->b->node->fileJobs->find($guid);
        self::assertNotNull($job, 'задание скачивания на B');

        return $job;
    }

    /** @return list<string> */
    private function attachedOnB(): array
    {
        $out = [];
        foreach ($this->filesB() as $id) {
            $out[] = $this->p->b->files->rows[$id]['NAME'] . '=' . $this->p->b->files->content($id);
        }
        sort($out);

        return $out;
    }

    public function testAttachmentContentFetchedBySignedLinkAndVerified(): void
    {
        $f = $this->p->a->files->upload('смета.txt', 'итого 100500');
        $this->p->a->tasks->update($this->taskA, ['FILES' => [$f]]);
        $this->p->sync();

        self::assertSame(['смета.txt=итого 100500'], $this->attachedOnB());
        self::assertSame(1, $this->p->toA->downloads, 'содержимое — отдельным подписанным GET, не в конверте');
        self::assertStringNotContainsString(base64_encode('итого 100500'), implode('', $this->p->toB->bodies));
        $fileB = $this->filesB()[0];
        self::assertSame('tasksync', $this->p->b->files->rows[$fileB]['FOLDER'], 'на Диске — в папке модуля');
        self::assertSame($this->p->a->guidOf($f, FileHandler::TYPE), $this->p->b->guidOf($fileB, FileHandler::TYPE));
        $calls = $this->p->toA->calls + $this->p->toB->calls;
        $this->p->sync();
        self::assertSame($calls, $this->p->toA->calls + $this->p->toB->calls, 'эха нет');
    }

    public function testSameContentIsNotTransferredAgain(): void
    {
        // на B такой же файл уже есть в папке модуля (получен раньше) — сопоставление по sha256 + размер
        $existingB = $this->p->b->files->upload('копия.txt', 'общий регламент', 'tasksync');
        $f = $this->p->a->files->upload('регламент.txt', 'общий регламент');
        $this->p->a->tasks->update($this->taskA, ['FILES' => [$f]]);
        $this->p->sync();
        self::assertSame(0, $this->p->toA->downloads, 'не качали');
        self::assertSame([$existingB], $this->p->b->tasks->rows[$this->taskB]['FILES']);

        // второй задаче на A — тот же файл: снова не качаем
        $task2 = $this->p->a->tasks->add(['TITLE' => 'вторая', 'CREATED_BY' => 1, 'RESPONSIBLE_ID' => $this->ivanA, 'FILES' => [$f]]);
        $this->p->sync();
        $task2B = (int) $this->p->b->localIdOf($this->p->a->guidOf($task2, TaskHandler::TYPE));
        self::assertSame([$existingB], $this->p->b->tasks->rows[$task2B]['FILES']);
        self::assertSame(0, $this->p->toA->downloads);
        self::assertCount(1, $this->p->b->files->rows, 'дублей на Диске нет');
    }

    public function testOversizedFileSkippedWithErrorTaskSyncsWithoutIt(): void
    {
        $this->setUpPair(new Pair(fileLimitB: 10));
        $big = $this->p->a->files->upload('образ.iso', str_repeat('x', 11));
        $small = $this->p->a->files->upload('ok.txt', 'мал');
        $this->p->a->tasks->update($this->taskA, ['FILES' => [$big, $small], 'TITLE' => 'с большим файлом']);
        $this->p->sync();

        self::assertSame('с большим файлом', $this->p->b->tasks->rows[$this->taskB]['TITLE'], 'задача — без вложения');
        self::assertSame(['ok.txt=мал'], $this->attachedOnB());
        $signals = $this->p->b->node->signalLog->recent(10, FileHandler::SIGNAL_TOO_LARGE);
        self::assertCount(1, $signals);
        self::assertStringContainsString('образ.iso', $signals[0]['message']);
        self::assertStringContainsString('больше лимита', $signals[0]['message']);
        self::assertContains('failed', array_column($this->p->b->node->db->fetchAll("SELECT STATUS FROM b_tasksync_inbox WHERE ENTITY_TYPE = 'file'"), 'STATUS'));

        // правка задачи на B не открепляет у A файл, которого на B нет
        $this->p->advance(5);
        $this->p->b->tasks->update($this->taskB, ['TITLE' => 'правка на B']);
        $this->p->sync();
        self::assertSame('правка на B', $this->p->a->tasks->rows[$this->taskA]['TITLE']);
        self::assertSame([$big, $small], $this->p->a->tasks->rows[$this->taskA]['FILES']);
    }

    public function testCorruptedDownloadIsRetriedAndFileAttachedLater(): void
    {
        $f = $this->p->a->files->upload('акт.pdf', 'PDF-1.7 акт', mime: 'application/pdf');
        $this->p->toA->corruptDownloads = true;
        $this->p->a->tasks->update($this->taskA, ['FILES' => [$f]]);
        $this->p->sync(2);
        self::assertSame([], $this->p->b->files->rows, 'sha256 не сошёлся — файл не сохранён');
        self::assertSame([], $this->p->b->tasks->rows[$this->taskB]['FILES'], 'задача пришла без него');

        $this->p->toA->corruptDownloads = false;
        $this->p->advance(120);
        $this->p->sync();
        self::assertSame(['акт.pdf=PDF-1.7 акт'], $this->attachedOnB(), 'файл доехал позже и прикрепился');
        self::assertSame('application/pdf', $this->p->b->files->get($this->filesB()[0])['MIME'] ?? null);
    }

    public function testDetachSyncsAndKeepsFileOnDisk(): void
    {
        $f = $this->p->a->files->upload('схема.png', 'PNG');
        $this->p->a->tasks->update($this->taskA, ['FILES' => [$f]]);
        $this->p->sync();
        $fileB = $this->filesB()[0];

        $this->p->advance(5);
        $this->p->b->tasks->update($this->taskB, ['FILES' => []]);
        $this->p->sync();
        self::assertSame([], $this->p->a->tasks->rows[$this->taskA]['FILES'], 'открепление дошло');
        self::assertArrayHasKey($f, $this->p->a->files->rows, 'с Диска не удаляется');
        self::assertArrayHasKey($fileB, $this->p->b->files->rows);
    }

    public function testNewVersionOfContentReplacesFileOnPeer(): void
    {
        $f = $this->p->a->files->upload('план.txt', 'v1');
        $this->p->a->tasks->update($this->taskA, ['FILES' => [$f]]);
        $this->p->sync();
        $this->p->advance(5);
        file_put_contents($this->p->a->files->rows[$f]['PATH'], 'v2 — правка документа');
        $this->p->a->recorder->onLocalChange(FileHandler::TYPE, $f, 'upsert');
        $this->p->sync();
        self::assertSame(['план.txt=v2 — правка документа'], $this->attachedOnB());
    }

    public function testCommentAttachmentArrivesAsChatCopyWithoutDuplicateGuids(): void
    {
        $f = $this->p->a->files->upload('фото.jpg', 'JPEG');
        $msgA = $this->p->a->chat->post($this->taskA, $this->ivanA, 'вот фото', fileIds: [$this->p->a->files->copy($f)]);
        $this->p->sync();
        // файл качается после коммита приёма (ADR-022); сообщение ждёт его в waiting_dep (в im файл к готовому
        // сообщению не добавить) и просыпается, когда задание скачивания закрыто (deps_epoch в hello)
        self::assertNull($this->p->b->localIdOf($this->p->a->guidOf($msgA, ChatMessageHandler::TYPE)), 'сообщение ждёт вложение');
        self::assertSame(1, $this->p->toA->downloads, 'файл уже скачан');
        $this->p->advance(61);
        $this->p->sync();

        $msgB = (int) $this->p->b->localIdOf($this->p->a->guidOf($msgA, ChatMessageHandler::TYPE));
        $copyB = $this->p->b->chat->rows[$msgB]['FILE_IDS'];
        self::assertCount(1, $copyB);
        self::assertSame('chat', $this->p->b->files->rows[$copyB[0]]['FOLDER'], 'в чате — копия в папке чата');
        self::assertSame('JPEG', $this->p->b->files->content($copyB[0]));

        // тот же файл потом прикреплён к задаче: копия и оригинал — один GUID, повторно не качаем
        $this->p->a->tasks->update($this->taskA, ['FILES' => [$f]]);
        $this->p->sync();
        self::assertSame(1, $this->p->toA->downloads);
        self::assertSame(1, self::fileGuids($this->p->a));
        $calls = $this->p->toA->calls + $this->p->toB->calls;
        $this->p->b->chat->update($msgB, 'вот фото (подпись)');
        $this->p->sync();
        self::assertSame('вот фото (подпись)', $this->p->a->chat->rows[$msgA]['MESSAGE']);
        self::assertSame(1, self::fileGuids($this->p->b), 'копия в чате B не стала новым файлом');
        self::assertSame($calls + 1, $this->p->toA->calls + $this->p->toB->calls, 'ушла только правка');
    }

    /** Этап 4, п. 1: сообщение ждёт своё вложение в waiting_dep без расхода попыток и без повтора каждые 30 с */
    public function testChatMessageWaitsForItsDownloadInWaitingDepAndWakesWhenJobCompletes(): void
    {
        $f = $this->p->a->files->upload('схема.png', 'PNG');
        $this->p->toA->downloadStatus = 503; // скачивание пока не идёт
        $copy = $this->p->a->files->copy($f);
        $msgA = $this->p->a->chat->post($this->taskA, $this->ivanA, 'схема', fileIds: [$copy]);
        $this->p->sync();
        $guid = (string) $this->p->a->guidOf($msgA, ChatMessageHandler::TYPE);
        $entry = $this->p->a->node->db->fetchOne("SELECT STATUS, ATTEMPTS, NEXT_ATTEMPT_AT FROM b_tasksync_outbox WHERE ENTITY_TYPE = 'chat_message'");
        self::assertSame('waiting_dep', $entry['STATUS'] ?? null, 'сообщение ждёт файл в waiting_dep');
        self::assertSame(0, (int) ($entry['ATTEMPTS'] ?? -1), 'попытки не расходуются');
        $calls = $this->p->toB->calls;
        for ($i = 0; $i < 10; ++$i) { // 10 минут: без повторов каждые 30 с
            $this->p->advance(60);
            $this->p->workerA->runOnce();
        }
        self::assertLessThanOrEqual($calls + 10, $this->p->toB->calls, 'только hello раз в минуту, сообщение не повторяется');
        self::assertNull($this->p->b->localIdOf($guid));

        $this->p->toA->downloadStatus = null;
        $this->p->advance(31); // пир был недоступен — задание перепроверяется по растущей паузе (до часа)
        $this->p->workerB->runOnce(); // задание скачивания закрыто → deps_epoch B
        self::assertNull($this->p->b->node->fileJobs->find($this->p->a->guidOf($copy, FileHandler::TYPE)), 'файл скачан');
        $this->p->advance(61);
        $this->p->sync();
        $msgB = (int) $this->p->b->localIdOf($guid);
        self::assertGreaterThan(0, $msgB, 'проснулось по deps_epoch (часовая перепроверка ещё не наступила) и доставлено');
        self::assertSame('схема', $this->p->b->chat->rows[$msgB]['MESSAGE']);
        self::assertCount(1, $this->p->b->chat->rows[$msgB]['FILE_IDS'], 'с вложением');
        self::assertSame(0, (int) ($this->p->a->node->db->fetchOne("SELECT ATTEMPTS FROM b_tasksync_outbox WHERE ENTITY_TYPE = 'chat_message'")['ATTEMPTS'] ?? -1));
    }

    /** Этап 4, п. 1: задание скачивания dead — сообщение публикуется без вложения с пометкой в тексте и сигналом */
    public function testChatMessagePublishedWithNoteWhenAttachmentDownloadIsDead(): void
    {
        $f = $this->p->a->files->upload('акт.pdf', 'PDF');
        $this->p->toA->downloadStatus = 404;
        $msgA = $this->p->a->chat->post($this->taskA, $this->ivanA, 'акт подписан', fileIds: [$this->p->a->files->copy($f)]);
        $this->p->sync();
        for ($i = 0; $i < 20; ++$i) {
            $this->p->advance(3601);
            $this->p->workerB->runOnce();
            $this->p->workerA->runOnce();
        }
        $this->p->sync();
        $msgB = (int) $this->p->b->localIdOf((string) $this->p->a->guidOf($msgA, ChatMessageHandler::TYPE));
        self::assertGreaterThan(0, $msgB, 'сообщение опубликовано');
        self::assertSame([], $this->p->b->chat->rows[$msgB]['FILE_IDS']);
        self::assertStringStartsWith('акт подписан', $this->p->b->chat->rows[$msgB]['MESSAGE']);
        self::assertStringContainsString('вложение не синхронизировано: акт.pdf, скачивание не удалось', $this->p->b->chat->rows[$msgB]['MESSAGE']);
        $signals = $this->p->b->node->signalLog->recent(10, ChatMessageHandler::SIGNAL_ATTACHMENT_MISSING);
        self::assertCount(1, $signals);
        self::assertStringContainsString('акт.pdf', $signals[0]['message']);
        self::assertSame(0, (int) ($this->p->a->node->db->fetchOne("SELECT ATTEMPTS FROM b_tasksync_outbox WHERE ENTITY_TYPE = 'chat_message'")['ATTEMPTS'] ?? -1), 'ожидание не тратило попытки');
    }

    /** Этап 4, п. 1: файл больше лимита — сообщение сразу без вложения, с пометкой и сигналом */
    public function testChatMessageWithOversizedAttachmentGetsNote(): void
    {
        $this->setUpPair(new Pair(fileLimitB: 10));
        $big = $this->p->a->files->upload('видео.mp4', str_repeat('v', 11));
        $msgA = $this->p->a->chat->post($this->taskA, $this->ivanA, 'запись встречи', fileIds: [$this->p->a->files->copy($big)]);
        $this->p->sync();
        $msgB = (int) $this->p->b->localIdOf((string) $this->p->a->guidOf($msgA, ChatMessageHandler::TYPE));
        self::assertGreaterThan(0, $msgB);
        self::assertSame([], $this->p->b->chat->rows[$msgB]['FILE_IDS']);
        self::assertStringContainsString('вложение не синхронизировано: видео.mp4, больше лимита размера файла', $this->p->b->chat->rows[$msgB]['MESSAGE']);
        self::assertCount(1, $this->p->b->node->signalLog->recent(10, ChatMessageHandler::SIGNAL_ATTACHMENT_MISSING));
    }

    /** Ревью этапа 3, п. 12: конверт без содержимого, скачивание — отдельной очередью после коммита приёма */
    public function testEnvelopeAppliedWithoutFileDownloadRunsAfterCommit(): void
    {
        $f = $this->p->a->files->upload('отчёт.xlsx', 'XLSX отчёт');
        $this->p->a->tasks->update($this->taskA, ['FILES' => [$f], 'TITLE' => 'с отчётом']);
        $this->p->workerA->runOnce(); // A → B: конверты файла и задачи, приём на B в транзакции

        $guid = (string) $this->p->a->guidOf($f, FileHandler::TYPE);
        self::assertSame(0, $this->p->toA->downloads, 'в транзакции приёма не качали');
        self::assertSame('с отчётом', $this->p->b->tasks->rows[$this->taskB]['TITLE'], 'задача применена без файла');
        self::assertSame([], $this->p->b->tasks->rows[$this->taskB]['FILES']);
        $inbox = $this->p->b->node->db->fetchOne("SELECT STATUS, RESULT FROM b_tasksync_inbox WHERE ENTITY_TYPE = 'file'");
        self::assertSame('applied', $inbox['STATUS'] ?? null);
        self::assertStringContainsString('download_queued', (string) ($inbox['RESULT'] ?? ''));
        self::assertSame('pending', $this->jobB($guid)['status']);
        self::assertNull($this->p->b->node->registry->findByGuid($guid), 'GUID свяжется, когда файл будет на Диске');

        $inTransaction = null;
        $db = $this->p->b->node->db;
        self::assertInstanceOf(\Dsefremov\Tasksync\Db\PdoDb::class, $db);
        $this->p->toA->onDownload = static function () use ($db, &$inTransaction): void {
            $inTransaction = $db->pdo()->inTransaction();
        };
        $this->p->workerB->runOnce(); // воркер B: очередь скачивания
        self::assertFalse($inTransaction, 'скачивание — вне транзакции БД');
        self::assertSame(['отчёт.xlsx=XLSX отчёт'], $this->attachedOnB(), 'после скачивания — вложение задачи');
        self::assertNull($this->p->b->node->fileJobs->find($guid), 'задание закрыто');
        $calls = $this->p->toA->calls + $this->p->toB->calls;
        $this->p->sync();
        self::assertSame($calls, $this->p->toA->calls + $this->p->toB->calls, 'вложение после скачивания не вызвало эха');
    }

    /** Пир недоступен (сеть, 5xx): попытки не расходуются, через 7 дней — dead + сверка (ADR-019) */
    public function testPeerUnavailableWaitsWithoutConsumingAttemptsThenDeadAfterSevenDays(): void
    {
        $f = $this->p->a->files->upload('макет.fig', 'FIG');
        $this->p->a->tasks->update($this->taskA, ['FILES' => [$f]]);
        $this->p->toA->downloadStatus = 503;
        $this->p->sync();
        $guid = (string) $this->p->a->guidOf($f, FileHandler::TYPE);
        for ($i = 0; $i < 30; ++$i) {
            $this->p->advance(3601);
            $this->p->workerB->runOnce();
        }
        $job = $this->jobB($guid);
        self::assertSame('pending', $job['status']);
        self::assertSame(0, $job['attempts'], 'попытки не расходуются');
        self::assertStringContainsString('пир недоступен', (string) $job['error']);

        $this->p->advance(7 * 86400);
        $this->p->workerB->runOnce();
        self::assertSame('dead', $this->jobB($guid)['status']);
        self::assertCount(1, $this->p->b->node->signalLog->recent(10, 'file_download_dead'));
        self::assertContains($guid, array_column($this->p->b->node->dirty->all(), 'guid'), 'GUID в списке сверки');
        self::assertSame([], $this->p->b->tasks->rows[$this->taskB]['FILES']);
    }

    /** Отказ пира (4xx) или битое содержимое: повтор с растущей паузой, после maxAttempts — dead (ADR-012) */
    public function testDownloadErrorsConsumeAttemptsThenDead(): void
    {
        $f = $this->p->a->files->upload('скан.pdf', 'PDF скан');
        $this->p->a->tasks->update($this->taskA, ['FILES' => [$f]]);
        $this->p->toA->corruptDownloads = true;
        $this->p->sync();
        $guid = (string) $this->p->a->guidOf($f, FileHandler::TYPE);
        self::assertSame(1, $this->jobB($guid)['attempts']);
        $next = $this->jobB($guid)['next_at'];
        $this->p->workerB->runOnce();
        self::assertSame(1, $this->jobB($guid)['attempts'], 'до паузы не повторяет');
        self::assertGreaterThan(25, $next - $this->p->b->node->now(), 'пауза 30 с · 2^(n−1) (sync уже сдвинул часы на секунду-другую)');
        self::assertLessThanOrEqual(30, $next - $this->p->b->node->now());
        $this->p->toA->corruptDownloads = false;
        $this->p->toA->downloadStatus = 404;
        for ($i = 0; $i < 20; ++$i) {
            $this->p->advance(3601);
            $this->p->workerB->runOnce();
        }
        $job = $this->jobB($guid);
        self::assertSame('dead', $job['status']);
        self::assertSame(15, $job['attempts']);
        self::assertStringContainsString('HTTP 404', (string) $job['error']);
        self::assertCount(1, $this->p->b->node->signalLog->recent(10, 'file_download_dead'));
        self::assertSame([], $this->p->b->files->rows, 'на Диск ничего не попало');
    }

    public function testFileLinkRequiresSignatureAndExpires(): void
    {
        $time = new FakeTime();
        $n = new TestNode('b24a', 'b24b', $time);
        $f = $n->files->upload('a.txt', 'A');
        $guid = $n->node->registry->registerLocal(FileHandler::TYPE, $f, 'b24a')->guid;
        $endpoint = new Endpoint($n->node, Pair::verifier($n, 'b24a', 'b24b'));
        $now = intdiv($time->ms, 1000);
        $path = static fn(int $exp): string => CurlPeerClient::PATH . 'file&' . http_build_query(['guid' => $guid, 'exp' => (string) $exp]);

        self::assertSame(401, $endpoint->handle('file', 'GET', $path($now + 60), [], '', '10.10.10.5', true, $now)['status'], 'без подписи');
        $signed = static fn(string $p): array => Signer::headers('k1', Pair::SECRET, 'GET', $p, '', $now);
        self::assertSame(403, $endpoint->handle('file', 'GET', $path($now - 1), $signed($path($now - 1)), '', '10.10.10.5', true, $now)['status'], 'просрочена');
        self::assertSame(403, $endpoint->handle('file', 'GET', $path($now + 86400), $signed($path($now + 86400)), '', '10.10.10.5', true, $now)['status'], 'не короткоживущая');
        $ok = $endpoint->handle('file', 'GET', $path($now + 60), $signed($path($now + 60)), '', '10.10.10.5', true, $now);
        self::assertSame(200, $ok['status']);
        self::assertSame('A', file_get_contents((string) ($ok['file'] ?? '')));
        $other = CurlPeerClient::PATH . 'file&' . http_build_query(['guid' => '7d0a1c2e-3b4f-4a5b-8c6d-7e8f9a0b1c2d', 'exp' => (string) ($now + 60)]);
        self::assertSame(404, $endpoint->handle('file', 'GET', $other, $signed($other), '', '10.10.10.5', true, $now)['status']);
    }
    /** @return list<int> */
    private function taskFiles(TestNode $n, int $taskId): array
    {
        $ids = [];
        foreach ((array) $n->tasks->rows[$taskId]['FILES'] as $id) {
            $ids[] = \is_int($id) ? $id : 0;
        }

        return $ids;
    }

    /**
     * ADR-032 (e2e-entities #25 шаг 10): Диск 26.1800 при прикреплении уже прикреплённого файла к другой задаче
     * делает копию (новый ID файла), а «Загруженные файлы» исходника потом стирает. Копия — по происхождению на
     * Диске — получает GUID исходника; открепление, повторное прикрепление доходят в обе стороны, исходник во
     * второй задаче не трогается.
     */
    public function testDiskCopyOnAttachKeepsSourceGuidAndDetachReachesBothWays(): void
    {
        $f = $this->p->a->files->upload('смета.txt', 'итого 100500 руб.');
        $this->p->a->tasks->update($this->taskA, ['FILES' => [$f]]);
        $this->p->sync();
        $fileB = $this->filesB()[0];
        $task2 = $this->p->a->tasks->add(['TITLE' => 'вторая', 'CREATED_BY' => 1, 'RESPONSIBLE_ID' => $this->ivanA]);
        $this->p->sync();
        $task2B = (int) $this->p->b->localIdOf($this->p->a->guidOf($task2, TaskHandler::TYPE));

        // прикрепление ко второй задаче на A: Диск делает копию
        $copy = $this->p->a->files->copy($f, 'user');
        $this->p->a->tasks->update($task2, ['FILES' => [$copy]]);
        $this->p->sync();
        self::assertSame([$fileB], $this->taskFiles($this->p->b, $task2B), 'на B вторая задача — тот же файл');
        // первую задачу переприкрепили копией копии, исходник ядро стёрло
        $this->p->advance(5);
        // (копия копии в «Загруженных», её копия в чате задачи с именем «смета (1).txt»; к задаче — копия из чата)
        $copy2 = $this->p->a->files->copy($copy, 'user');
        $chatCopy = $this->p->a->files->copy($copy2);
        $this->p->a->files->rename($chatCopy, 'смета (1).txt');
        $this->p->a->tasks->update($this->taskA, ['FILES' => [$chatCopy]]);
        $this->p->a->files->delete($f);
        $this->p->sync();
        self::assertSame(['смета.txt=итого 100500 руб.'], $this->attachedOnB(), 'GUID перешёл на копию с прежним именем — у B без переименования');
        self::assertSame(1, self::fileGuids($this->p->a), 'на A один GUID у исходника и копий');
        self::assertSame(1, self::fileGuids($this->p->b));
        self::assertSame([$fileB], $this->filesB(), 'первая задача на B — тот же файл');
        self::assertSame(1, $this->p->toA->downloads, 'содержимое качали один раз');

        // прикрепление на A → открепление на B
        $this->p->advance(5);
        $this->p->b->tasks->update($task2B, ['FILES' => []]);
        $this->p->sync();
        self::assertSame([], $this->taskFiles($this->p->a, $task2), 'открепление копии с B дошло до A');
        self::assertSame([$chatCopy], $this->taskFiles($this->p->a, $this->taskA), 'первая задача на A не тронута');

        // прикрепление на B → открепление на A
        $this->p->advance(5);
        $this->p->b->tasks->update($task2B, ['FILES' => [$fileB]]);
        $this->p->sync();
        self::assertCount(1, $this->taskFiles($this->p->a, $task2), 'повторное прикрепление с B дошло до A');
        self::assertSame($this->p->a->files->content($copy2), $this->p->a->files->content($this->taskFiles($this->p->a, $task2)[0]));
        self::assertSame(1, self::fileGuids($this->p->a));
        $this->p->advance(5);
        $this->p->a->tasks->update($task2, ['FILES' => []]);
        $this->p->sync();
        self::assertSame([], $this->taskFiles($this->p->b, $task2B), 'открепление на A дошло до B');
        self::assertSame([$fileB], $this->filesB(), 'первая задача на B не тронута');
        self::assertSame(1, self::fileGuids($this->p->a));
        self::assertSame(1, self::fileGuids($this->p->b));
        self::assertSame([], $this->p->a->node->db->fetchAll("SELECT ID FROM b_tasksync_outbox WHERE STATUS IN ('failed', 'dead')"));
    }

    /** ADR-032: признак копии — происхождение на Диске, а не имя или содержимое (исходник успели изменить); не копия — свой GUID */
    public function testDiskCopyFoundByLineageNotByNameOrContent(): void
    {
        $f = $this->p->a->files->upload('план.txt', 'v1');
        $this->p->a->tasks->update($this->taskA, ['FILES' => [$f]]);
        $this->p->sync();
        $copy = $this->p->a->files->copy($f, 'user');
        $this->p->a->files->rename($copy, 'другое имя.txt');
        $tmp = (string) tempnam(sys_get_temp_dir(), 'ts');
        file_put_contents($tmp, 'v2 — исходник правили после копии');
        $this->p->a->files->replaceContent($f, $tmp);
        unlink($tmp);
        $this->p->a->recorder->onLocalChange(FileHandler::TYPE, $f, 'upsert');
        $this->p->sync();

        $task2 = $this->p->a->tasks->add(['TITLE' => 'вторая', 'CREATED_BY' => 1, 'RESPONSIBLE_ID' => $this->ivanA, 'FILES' => [$copy]]);
        $this->p->sync();
        self::assertSame(1, self::fileGuids($this->p->a), 'копия — GUID исходника');
        $task2B = (int) $this->p->b->localIdOf($this->p->a->guidOf($task2, TaskHandler::TYPE));
        self::assertSame($this->filesB(), $this->taskFiles($this->p->b, $task2B));

        // отдельно загруженный файл (не копия) — своя линия, свой GUID
        $other = $this->p->a->files->upload('план.txt', 'отдельный файл');
        $this->p->a->tasks->update($task2, ['FILES' => [$copy, $other]]);
        $this->p->sync();
        self::assertSame(2, self::fileGuids($this->p->a));
    }
}
