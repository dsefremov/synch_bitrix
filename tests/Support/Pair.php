<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Tests\Support;

use Dsefremov\Tasksync\Entity\File\FileHandler;
use Dsefremov\Tasksync\Queue\Backoff;
use Dsefremov\Tasksync\Sync\Worker;
use Dsefremov\Tasksync\Transport\RequestVerifier;
use Dsefremov\Tasksync\Transport\SqlNonceStore;
use Dsefremov\Tasksync\Transport\TransportConfig;

/** Пара стендов: b24a (стенд 1, главный) и b24b, обмен через подписанный LoopbackClient */
final class Pair
{
    /** тестовый ключ пары (не секрет): 64 hex-символа */
    public const SECRET = 'test-only-hmac-key-for-unit-tests-test-only-hmac-key-for-unit-te';

    public readonly FakeTime $timeA;
    public readonly FakeTime $timeB;
    public readonly TestNode $a;
    public readonly TestNode $b;
    public readonly LoopbackClient $toB;
    public readonly LoopbackClient $toA;
    public readonly Worker $workerA;
    public readonly Worker $workerB;

    public function __construct(string $primaryOnB = 'b24a', ?Backoff $backoffA = null, int $userLimitB = 100, int $fileLimitB = FileHandler::DEFAULT_MAX_BYTES)
    {
        $this->timeA = new FakeTime();
        $this->timeB = new FakeTime();
        $this->a = new TestNode('b24a', 'b24b', $this->timeA);
        $this->b = new TestNode('b24b', 'b24a', $this->timeB, $primaryOnB, $userLimitB, $fileLimitB);
        $this->toB = new LoopbackClient($this->b, self::verifier($this->b, 'b24b', 'b24a'), 'k1', self::SECRET, '10.10.10.5');
        $this->toA = new LoopbackClient($this->a, self::verifier($this->a, 'b24a', 'b24b'), 'k1', self::SECRET, '10.10.11.5');
        $this->a->peerClient = $this->toB; // получатель A скачивает файлы у B
        $this->b->peerClient = $this->toA;
        $backoff = new Backoff(random: static fn(): float => 0.5); // без разброса: пауза ровно 30·2^(n−1)
        $this->workerA = new Worker($this->a->node, $this->toB, $backoffA ?? $backoff);
        $this->workerB = new Worker($this->b->node, $this->toA, $backoff);
        // рукопожатие hello (ADR-013) — как при старте воркеров на стендах
        $this->workerA->helloIfDue(true);
        $this->workerB->helloIfDue(true);
    }

    public static function verifier(TestNode $node, string $self, string $peer): RequestVerifier
    {
        return new RequestVerifier(
            new TransportConfig($self, $peer, 'https://peer.test', 'b24a', 'k1', ['k1' => self::SECRET], ['10.10.10.0/24', '10.10.11.0/24']),
            new SqlNonceStore($node->db),
        );
    }

    public function advance(int $seconds): void
    {
        $this->timeA->advanceSeconds($seconds);
        $this->timeB->advanceSeconds($seconds);
    }

    /** Прогнать оба воркера до пустых очередей */
    public function sync(int $rounds = 5): void
    {
        for ($i = 0; $i < $rounds; ++$i) {
            // как cli/worker.php: наблюдение за напоминаниями (ADR-034) — до отправки, в этот же проход
            $this->a->reminderWatch->tick();
            $a = $this->workerA->runOnce();
            $this->b->reminderWatch->tick();
            $b = $this->workerB->runOnce();
            if ($a['sent'] + $a['retry'] + $a['failed'] + $a['files'] + $b['sent'] + $b['retry'] + $b['failed'] + $b['files'] === 0) {
                return;
            }
            $this->advance(1);
        }
    }
}
