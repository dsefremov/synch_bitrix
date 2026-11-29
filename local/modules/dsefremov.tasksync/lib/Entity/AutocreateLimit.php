<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Entity;

use Dsefremov\Tasksync\State\SqlCursorStore;

/**
 * Защитный лимит автосоздания (#20, ARCH 3.12.7): по умолчанию 100 пользователей, настройка
 * autocreate_user_limit. Счётчик — в b_tasksync_cursor; превышение — DependencyUnavailableException
 * (конверт waiting_dep без расхода попыток, сигнал autocreate_limit, ADR-019). Подняли лимит — onRaise
 * (узел поднимает deps_epoch, пир перепроверяет ожидающие записи сразу).
 */
final class AutocreateLimit
{
    public const SIGNAL = 'autocreate_limit';
    public const DEFAULT_LIMIT = 100;

    public int $limit;

    /** @param (\Closure(): void)|null $onRaise */
    public function __construct(
        private readonly SqlCursorStore $cursors,
        private readonly string $kind,
        int $limit = self::DEFAULT_LIMIT,
        private readonly ?\Closure $onRaise = null,
    ) {
        $this->limit = $limit;
        $this->observe();
    }

    /** Настройка изменилась (в тестах; на стенде — новое значение опции при следующем запуске) */
    public function setLimit(int $limit): void
    {
        $this->limit = $limit;
        $this->observe();
    }

    private function observe(): void
    {
        $seenKey = 'autocreate_limit_seen:' . $this->kind;
        $seen = $this->cursors->get($seenKey, -1);
        if ($seen !== $this->limit) {
            $this->cursors->set($seenKey, $this->limit);
            if ($seen >= 0 && $this->limit > $seen && $this->onRaise !== null) {
                ($this->onRaise)();
            }
        }
    }

    public function used(): int
    {
        return $this->cursors->get('autocreate:' . $this->kind);
    }

    /** Зарезервировать одно автосоздание (в транзакции применения: откат вернёт счётчик) */
    public function consume(string $what): void
    {
        $used = $this->used();
        if ($used >= $this->limit) {
            throw new DependencyUnavailableException(self::SIGNAL, sprintf(
                'лимит автосоздания (%s) исчерпан: %d из %d; не создан: %s. Сопоставьте вручную или поднимите лимит',
                $this->kind,
                $used,
                $this->limit,
                $what,
            ));
        }
        $this->cursors->set('autocreate:' . $this->kind, $used + 1);
    }
}
