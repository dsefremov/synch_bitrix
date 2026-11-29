<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Entity;

/**
 * Реестр обработчиков. Наполняется событием модуля OnTaskSyncCollectHandlers (Bitrix\HandlerCollector):
 * другой модуль подписывается и возвращает свои обработчики, ядро менять не нужно (docs/handlers.md).
 */
final class HandlerRegistry
{
    /** @var array<string, EntityHandler> */
    private array $handlers = [];

    public function register(EntityHandler $handler): void
    {
        $type = $handler->type();
        if (preg_match('/^[a-z0-9_]{1,32}$/', $type) !== 1) {
            throw new \InvalidArgumentException('Недопустимый тип сущности: ' . $type);
        }
        if (isset($this->handlers[$type])) {
            throw new \LogicException('Тип уже зарегистрирован: ' . $type);
        }
        if (!\in_array($handler->schemaVersion(), $handler->supportedSchemaVersions(), true)) {
            throw new \LogicException('Текущая версия схемы должна входить в поддерживаемые: ' . $type);
        }
        $this->handlers[$type] = $handler;
    }

    public function has(string $type): bool
    {
        return isset($this->handlers[$type]);
    }

    public function get(string $type): EntityHandler
    {
        return $this->handlers[$type] ?? throw new UnknownEntityTypeException('Тип не поддерживается: ' . $type);
    }

    /** @return array<string, array{current: int, supported: list<int>}> */
    public function schemaVersions(): array
    {
        $out = [];
        foreach ($this->handlers as $type => $handler) {
            $supported = $handler->supportedSchemaVersions();
            sort($supported);
            $out[$type] = ['current' => $handler->schemaVersion(), 'supported' => $supported];
        }
        ksort($out);

        return $out;
    }
}
