<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Entity;

/**
 * Зависимость сейчас нельзя создать (лимит автосоздания и т.п.), но она может стать доступной без правки
 * конверта: подняли лимит, завели пользователя. Конверт — waiting_dep: отправитель ждёт без расхода
 * попыток, перепроверка раз в час и по deps_epoch пира, дольше 7 дней — dead + gap (ADR-019).
 */
final class DependencyUnavailableException extends PermanentApplyException {}
