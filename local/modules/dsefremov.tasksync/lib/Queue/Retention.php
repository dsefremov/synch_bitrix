<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Queue;

use Dsefremov\Tasksync\Observe\SqlSignalLog;
use Dsefremov\Tasksync\Sync\Node;

/**
 * Срок хранения и лимит outbox (#28, ARCH.md 3.13.3), каждый прогон воркера:
 *  - предупреждение (сигнал outbox_near_limit) при 80 % любого лимита — один раз, пока не опустится ниже;
 *  - сверх срока (14 суток), строк (100 000) или байт payload (500 МБ) самые старые записи переходят на
 *    уровень 1: GUID — в список «грязных» (overflow), запись урезается (payload стёрт, seq закроет gap) или,
 *    если ещё не заморожена, удаляется. Текущее состояние уйдёт дозагрузкой (CatchUp), когда пир вернётся;
 *  - уборка: sent через 3 суток, закрытые dead letter через 30 суток.
 */
final class Retention
{
    public const WARNED = 'outbox_warned';

    public function __construct(private readonly Node $node) {}

    /** @return array{trimmed: int, purged: int, error: string|null} error — урезание прервано сбоем (ничего не потеряно) */
    public function run(): array
    {
        $now = $this->node->now();
        $limits = $this->node->limits;
        $usage = $this->node->outbox->usage();
        $this->warn($usage, $now);

        $trimmed = 0;
        $error = null;
        $overRows = $usage['rows'] - $limits->maxRows;
        $overBytes = $usage['bytes'] - $limits->maxBytes;
        $tooOld = $usage['oldest'] !== null && $usage['oldest'] < $now - $limits->maxAgeSeconds;
        if ($overRows > 0 || $overBytes > 0 || $tooOld) {
            foreach ($this->node->outbox->trimCandidates(max($overRows, 0) + 10_000) as $c) {
                $old = $c['created'] < $now - $limits->maxAgeSeconds;
                if (!$old && $overRows <= 0 && $overBytes <= 0) {
                    break; // кандидаты по возрастанию ID: дальше только свежие, лимиты соблюдены
                }
                // одна транзакция: сначала GUID в «грязные», потом урезание; сбой — откат обоих, payload цел
                try {
                    $done = $this->node->db->transaction(function () use ($c, $now): bool {
                        $entry = $this->node->outbox->get($c['id']);
                        if ($entry === null) {
                            return false;
                        }
                        $this->node->dirty->add($entry->guid, $entry->entityType, SqlDirtyList::REASON_OVERFLOW, $now);
                        $this->node->outbox->trim($c['id'], $now);

                        return true;
                    });
                } catch (\Throwable $e) {
                    // урезание остановлено до следующего прогона; отправка и остальная работа воркера идут
                    $error = sprintf('outbox #%d: урезание отменено (%s)', $c['id'], $e->getMessage());
                    break;
                }
                if (!$done) {
                    continue;
                }
                --$overRows;
                $overBytes -= $c['bytes'];
                ++$trimmed;
            }
            if ($trimmed > 0) {
                $this->node->signal(SqlSignalLog::OUTBOX_OVERFLOW, sprintf(
                    'outbox сверх срока или лимита (%d строк, %d байт; лимит %d строк, %d байт, %d суток): %d записей переведены на уровень 1 — GUID в списке «грязных», состояние уйдёт дозагрузкой',
                    $usage['rows'],
                    $usage['bytes'],
                    $limits->maxRows,
                    $limits->maxBytes,
                    intdiv($limits->maxAgeSeconds, 86400),
                    $trimmed,
                ));
            }
        }

        return ['trimmed' => $trimmed, 'purged' => $this->node->outbox->purge($now), 'error' => $error];
    }

    /** @param array{rows: int, bytes: int, oldest: int|null} $usage */
    private function warn(array $usage, int $now): void
    {
        $l = $this->node->limits;
        $ratio = max(
            $usage['rows'] / max(1, $l->maxRows),
            $usage['bytes'] / max(1, $l->maxBytes),
            $usage['oldest'] === null ? 0.0 : ($now - $usage['oldest']) / max(1, $l->maxAgeSeconds),
        );
        if ($ratio < $l->warnRatio) {
            $this->node->cursors->set(self::WARNED, 0);

            return;
        }
        if ($this->node->cursors->get(self::WARNED) === 0) {
            $this->node->cursors->set(self::WARNED, $now);
            $this->node->signal(SqlSignalLog::OUTBOX_NEAR_LIMIT, sprintf(
                'outbox заполнен на %d %% лимита (%d строк, %d байт, самая старая запись — %d ч назад)',
                (int) floor($ratio * 100),
                $usage['rows'],
                $usage['bytes'],
                $usage['oldest'] === null ? 0 : intdiv($now - $usage['oldest'], 3600),
            ));
        }
    }
}
