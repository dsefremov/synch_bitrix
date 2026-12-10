<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Registry;

/** GUID уже связан с другой локальной сущностью, или локальная сущность — с другим GUID */
final class RegistryConflictException extends \RuntimeException {}
