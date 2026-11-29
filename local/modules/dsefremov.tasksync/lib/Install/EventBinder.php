<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Install;

/** Подписки модуля на события портала (b_module_to_module); тесты — FakeEventBinder */
interface EventBinder
{
    /** @return list<array{0: string, 1: string, 2: string, 3: string}> [модуль, событие, класс, метод] */
    public function registered(): array;

    public function register(string $module, string $event, string $class, string $method): void;

    public function unregister(string $module, string $event, string $class, string $method): void;
}
