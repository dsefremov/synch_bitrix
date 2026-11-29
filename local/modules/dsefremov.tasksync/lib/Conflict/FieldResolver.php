<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Conflict;

use Dsefremov\Tasksync\Clock\Hlc;

/**
 * Правила Den (ARCH.md 3.3, #18): пополевой LWW по HLC; ничья — победа главного стенда (стенд 1);
 * удаление побеждает правку независимо от времени.
 */
final class FieldResolver
{
    public function __construct(private readonly string $primaryNode) {}

    public function resolveField(?FieldVersion $local, FieldVersion $remote): Resolution
    {
        if ($local === null) {
            return Resolution::ApplyRemote;
        }
        if ($local->valueHash === $remote->valueHash) {
            return Resolution::Same;
        }

        return $this->remoteWins($local->hlc, $remote->hlc) ? Resolution::ApplyRemote : Resolution::KeepLocal;
    }

    /** Победа удалённой метки над локальной: позднейшая; при ничьей по времени — главный стенд */
    public function remoteWins(Hlc $local, Hlc $remote): bool
    {
        $cmp = $remote->compareTime($local);
        if ($cmp !== 0) {
            return $cmp > 0;
        }
        if ($remote->node === $local->node) {
            return false; // та же самая правка
        }

        return $remote->node === $this->primaryNode;
    }

    /**
     * Входящая правка против локального удаления, или входящее удаление против локальной правки:
     * удаление побеждает всегда. true — сущность должна остаться (стать) удалённой.
     */
    public function deleteWins(bool $localDeleted, bool $remoteDeleted): bool
    {
        return $localDeleted || $remoteDeleted;
    }
}
