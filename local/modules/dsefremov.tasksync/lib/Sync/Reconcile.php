<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Sync;

use Dsefremov\Tasksync\Observe\SqlSignalLog;
use Dsefremov\Tasksync\Queue\SqlDirtyList;
use Dsefremov\Tasksync\Transport\PeerClient;

/**
 * Сверка по хэшам (#30, ARCH 3.13.6–3.13.7): ночная по расписанию и ручная (CLI, админка), страховка после overflow,
 * gap и dead. Сравнение — те же корзины, что у пересинхронизации (HashCompare); совпавшие корзины обмена элементами
 * не порождают. Найденные расхождения не применяются здесь: GUID, которые должна отправить эта сторона, — в её
 * список «грязных» (reconcile), GUID, которые должен отправить пир, — ему действием request (его «грязные», requested).
 * Дальше обычная догонка (CatchUp) шлёт текущее состояние через outbox с seq: живая отправка не блокируется, порядок
 * и водяные знаки не ломаются. Ложное расхождение из-за события «в пути» безвредно: лишняя отправка идемпотентна (LWW).
 * Запускается с любого стенда (в отличие от пересинхронизации); при resync_required — отказ (сначала пересинхронизация).
 */
final class Reconcile
{
    private const CHUNK_GUIDS = 1000;

    public function __construct(private readonly Node $node, private readonly PeerClient $client) {}

    /**
     * Пора ли ночной сверке: опция «ЧЧ:ММ» (пусто или неверно — расписание выключено); прогон раз в сутки, после
     * указанного времени; пропущенный день (воркер/cron стоял) догоняется при первом запуске.
     */
    public static function due(string $at, int $now, int $lastRun, ?\DateTimeZone $tz = null): bool
    {
        if (!preg_match('/^([01]?\d|2[0-3]):([0-5]\d)$/', trim($at), $m)) {
            return false;
        }
        $tz ??= new \DateTimeZone(date_default_timezone_get());
        $today = (new \DateTimeImmutable('@' . $now))->setTimezone($tz)->setTime((int) $m[1], (int) $m[2]);
        $slot = $today->getTimestamp() <= $now ? $today->getTimestamp() : $today->modify('-1 day')->getTimestamp();

        return $lastRun < $slot && ($lastRun > 0 || $today->getTimestamp() <= $now);
    }

    /**
     * @return array{dry_run: bool, types: array<string, array<string, int>>, totals: array{differ: int, buckets_differ: int}, cut: array{here: int, peer: int}, queued_here: int, requested_peer: int, run_id: int}
     */
    public function run(bool $dryRun = false, string $trigger = 'cli'): array
    {
        if (RestoreEpoch::required($this->node)) {
            throw new \RuntimeException('пара в resync_required: сверка не поможет — нужна полная пересинхронизация (cli/resync.php на стенде 1)');
        }
        $log = new RunLog($this->node->db);
        $runId = $log->start(RunLog::KIND_RECONCILE, $trigger, $dryRun, $this->node->now());
        try {
            $diff = (new HashCompare($this->node, $this->client))->compare();
            $report = $diff['report'];
            $report['dry_run'] = $dryRun;
            $queued = 0;
            $requested = 0;
            if (!$dryRun) {
                $now = $this->node->now();
                $this->node->db->transaction(function () use ($diff, $now, &$queued): void {
                    foreach ($diff['send_here'] as $guid => $type) {
                        $this->node->dirty->add($guid, $type, SqlDirtyList::REASON_RECONCILE, $now);
                        ++$queued;
                    }
                });
                foreach (array_chunk(array_keys($diff['send_peer']), self::CHUNK_GUIDS) as $chunk) {
                    $response = $this->client->call('request', json_encode(['guids' => $chunk], JSON_THROW_ON_ERROR));
                    $json = $response->json();
                    if ($response->status !== 200 || $json === null) {
                        throw new \RuntimeException(sprintf('request: пир ответил %d %s', $response->status, $response->error ?? ''));
                    }
                    $requested += \is_int($json['accepted'] ?? null) ? $json['accepted'] : 0;
                }
                if ($report['totals']['differ'] > 0) {
                    $this->node->signal(SqlSignalLog::RECONCILE_DIFF, sprintf(
                        'сверка с %s: расхождений %d (корзин %d) — здесь в догонку %d, запрошено у пира %d',
                        $this->node->peerNodeId,
                        $report['totals']['differ'],
                        $report['totals']['buckets_differ'],
                        $queued,
                        $requested,
                    ));
                }
            }
            $report += ['queued_here' => $queued, 'requested_peer' => $requested, 'run_id' => $runId];
            $log->finish($runId, $report['totals']['differ'], $report, $this->node->now());

            return $report;
        } catch (\Throwable $e) {
            $log->fail($runId, $e->getMessage(), $this->node->now());

            throw $e;
        }
    }
}
