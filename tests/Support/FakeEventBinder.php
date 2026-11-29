<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Tests\Support;

use Dsefremov\Tasksync\Install\EventBinder;

final class FakeEventBinder implements EventBinder
{
    /** @var list<array{0: string, 1: string, 2: string, 3: string}> */
    public array $handlers = [];

    public int $writes = 0;

    public function registered(): array
    {
        return $this->handlers;
    }

    public function register(string $module, string $event, string $class, string $method): void
    {
        ++$this->writes;
        $this->handlers[] = [$module, $event, $class, $method];
    }

    public function unregister(string $module, string $event, string $class, string $method): void
    {
        ++$this->writes;
        $this->handlers = array_values(array_filter($this->handlers, static fn(array $h): bool => $h !== [$module, $event, $class, $method]));
    }
}
