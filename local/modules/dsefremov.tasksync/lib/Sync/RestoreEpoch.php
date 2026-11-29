<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Sync;

use Dsefremov\Tasksync\Observe\SqlSignalLog;

/**
 * restore_epoch (#29, ARCH.md 3.13.2): случайное число при установке и заново при восстановлении стенда из
 * бэкапа или снимка. Как откат обнаруживается:
 *  - сам стенд: счётчики БД (эпоха, out_seq) «моложе» метки вне БД (EpochMarker) — восстановлена БД;
 *  - пир по hello: max_seq стенда меньше уже применённого от него или его applied_seq меньше подтверждённого
 *    раньше — стенд в прошлом целиком (снимок ВМ, метка тоже откатилась);
 *  - вручную: cli/resync.php epoch --reset.
 * Смена эпохи пира делает его старые подтверждения недействительными (peer_acked_seq := его applied_seq) и
 * переводит пару в resync_required: живой поток стоит, hello идёт, пока администратор не применит полную
 * пересинхронизацию (Resync) после dry-run.
 */
final class RestoreEpoch
{
    public const CURSOR = 'restore_epoch';
    /** 1 — пара ждёт полной пересинхронизации (уровень 2) */
    public const REQUIRED = 'resync_required';

    public static function ensure(Node $node): int
    {
        $epoch = $node->cursors->get(self::CURSOR);
        if ($epoch === 0) {
            $epoch = self::random();
            $node->cursors->set(self::CURSOR, $epoch);
        }

        return $epoch;
    }

    public static function random(): int
    {
        return random_int(1, 2 ** 53 - 1); // целое без потерь в JSON
    }

    /** Новая эпоха (восстановление из бэкапа обнаружено или ручной сброс) */
    public static function reset(Node $node, string $reason): int
    {
        $old = $node->cursors->get(self::CURSOR);
        $epoch = self::random();
        $node->cursors->set(self::CURSOR, $epoch);
        $node->signal(SqlSignalLog::RESTORE_EPOCH, sprintf('restore_epoch %s сменился: %d → %d (%s)', $node->nodeId, $old, $epoch, $reason));
        self::markRequired($node, $reason);
        if ($node->epochMarker !== null) {
            $node->epochMarker->write(['epoch' => $epoch, 'out_seq' => $node->cursors->get('out_seq')]);
        }

        return $epoch;
    }

    public static function markRequired(Node $node, string $reason): void
    {
        if ($node->cursors->get(self::REQUIRED) !== 0) {
            return;
        }
        $node->cursors->set(self::REQUIRED, $node->now());
        $node->signal(SqlSignalLog::RESYNC_REQUIRED, sprintf('пара %s↔%s: нужна полная пересинхронизация (%s); живой поток остановлен, запуск — администратором на стенде 1 после dry-run (cli/resync.php)', $node->nodeId, $node->peerNodeId, $reason));
    }

    public static function required(Node $node): bool
    {
        return $node->cursors->get(self::REQUIRED) !== 0;
    }

    public static function clear(Node $node): void
    {
        $node->cursors->set(self::REQUIRED, 0);
    }

    /** Сверка с меткой вне БД: БД «моложе» метки — восстановлена из бэкапа, новая эпоха. Метка обновляется. */
    public static function checkLocal(Node $node): void
    {
        $marker = $node->epochMarker;
        if ($marker === null) {
            return;
        }
        // эпохи в БД не было — таблицы модуля пусты (установка, сброс): новый старт, метка переписывается.
        // Восстановленная из бэкапа БД 0.4.0+ несёт свою эпоху.
        $fresh = $node->cursors->get(self::CURSOR) === 0;
        $epoch = self::ensure($node);
        $outSeq = $node->cursors->get('out_seq');
        $seen = $marker->read();
        if (!$fresh && $seen !== null && ($seen['epoch'] !== $epoch || $seen['out_seq'] > $outSeq)) {
            $node->signal(SqlSignalLog::RESTORE_DETECTED, sprintf('БД %s восстановлена из бэкапа: эпоха %d, out_seq %d, а по метке вне БД — эпоха %d, out_seq %d; изменения после бэкапа на этом стенде утеряны', $node->nodeId, $epoch, $outSeq, $seen['epoch'], $seen['out_seq']));
            self::reset($node, 'восстановление БД из бэкапа');

            return;
        }
        if ($fresh || $seen === null || $seen['epoch'] !== $epoch || $seen['out_seq'] !== $outSeq) {
            $marker->write(['epoch' => $epoch, 'out_seq' => $outSeq]);
        }
    }
}
