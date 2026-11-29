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
        // файл качается после коммита приёма (ADR-022); сообщение ждёт его повтором доставки — в im файл
        // к готовому сообщению не добавить
        self::assertNull($this->p->b->localIdOf($this->p->a->guidOf($msgA, ChatMessageHandler::TYPE)), 'сообщение ждёт вложение');
        self::assertSame(1, $this->p->toA->downloads, 'файл уже скачан');
        $this->p->advance(30);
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
}
