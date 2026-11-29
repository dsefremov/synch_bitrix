<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Entity;

use Dsefremov\Tasksync\State\SqlCursorStore;

/**
 * Защитный лимит автосоздания (#20, ARCH 3.12.7): по умолчанию 100 пользователей, настройка
 * autocreate_user_limit. Счётчик — в b_tasksync_cursor; превышение — PermanentApplyException
 * (конверт failed, сигнал autocreate_limit: отчёт в журнале).
 */
final class AutocreateLimit
{
    public const SIGNAL = 'autocreate_limit';
    public const DEFAULT_LIMIT = 100;

    public function __construct(
        private readonly SqlCursorStore $cursors,
        private readonly string $kind,
        public readonly int $limit = self::DEFAULT_LIMIT,
    ) {}

    public function used(): int
    {
        return $this->cursors->get('autocreate:' . $this->kind);
    }

    /** Зарезервировать одно автосоздание (в транзакции применения: откат вернёт счётчик) */
    public function consume(string $what): void
    {
        $used = $this->used();
        if ($used >= $this->limit) {
            throw new PermanentApplyException(self::SIGNAL, sprintf(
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
