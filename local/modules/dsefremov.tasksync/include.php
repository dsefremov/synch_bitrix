<?php

declare(strict_types=1);

use Bitrix\Main\Loader;

// PSR-4 (имена файлов в исходном регистре): тот же маппинг, что в composer.json для тестов.
Loader::registerNamespace('Dsefremov\\Tasksync', __DIR__ . '/lib');
