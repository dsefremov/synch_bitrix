<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Entity;

/**
 * Дочерняя сущность (пункт чек-листа, сообщение, файл) пришла к удалённой здесь задаче или родителю:
 * удаление побеждает — конверт skipped, правка — в журнал конфликтов (delete_wins).
 */
final class OwnerDeletedException extends \RuntimeException {}
