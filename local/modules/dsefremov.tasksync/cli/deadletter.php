<?php

// Dead letter (#28, ARCH 3.4, 3.13.8): записи outbox, исчерпавшие повторы (dead) или отклонённые пиром (failed).
//   php -f cli/deadletter.php -- list [--type=task] [--status=dead|failed|closed] [--json]
//   php -f cli/deadletter.php -- retry --id=N          — повторить: текущее состояние сущности новой записью
//   php -f cli/deadletter.php -- retry-all [--type=..] [--status=dead|failed]
//   php -f cli/deadletter.php -- close --id=N --comment="почему без повтора"
// Тот же API (Dsefremov\Tasksync\Queue\DeadLetter) — для кнопок админки (этап 6). Код возврата 0 — успех, 1 — ошибка.
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit(1);
}
$_SERVER['DOCUMENT_ROOT'] = $_SERVER['DOCUMENT_ROOT'] ?? '';
if ($_SERVER['DOCUMENT_ROOT'] === '') {
    $_SERVER['DOCUMENT_ROOT'] = dirname(__DIR__, 4);
}
define('NO_KEEP_STATISTIC', true);
define('NOT_CHECK_PERMISSIONS', true);
define('BX_NO_ACCELERATOR_RESET', true);
define('BX_CRONTAB', true);
require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/prolog_before.php';

use Bitrix\Main\Loader;
use Dsefremov\Tasksync\Bitrix\Install\PortalMigration;
use Dsefremov\Tasksync\Bitrix\ServiceFactory;
use Dsefremov\Tasksync\Queue\DeadLetter;

Loader::includeModule('dsefremov.tasksync') || exit(1);
$command = '';
$opts = [];
foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--') {
        continue;
    }
    if (preg_match('/^--([a-z-]+)(?:=(.*))?$/s', $arg, $m) === 1) {
        $opts[$m[1]] = $m[2] ?? true;
    } elseif ($command === '') {
        $command = $arg;
    }
}
$opt = static fn(string $name): ?string => isset($opts[$name]) && is_string($opts[$name]) && $opts[$name] !== '' ? $opts[$name] : null;
try {
    PortalMigration::runIfBehind();
    $dl = new DeadLetter(ServiceFactory::get()->node);
    $out = match ($command) {
        'list' => $dl->list($opt('type'), $opt('status')),
        'retry' => ['retried' => (int) $opt('id'), 'new_outbox_id' => $dl->retry((int) ($opt('id') ?? throw new InvalidArgumentException('нужен --id')))],
        'retry-all' => ['retried' => $dl->retryAll($opt('type'), $opt('status'))],
        'close' => (static function () use ($dl, $opt): array {
            $dl->close((int) ($opt('id') ?? throw new InvalidArgumentException('нужен --id')), $opt('comment') ?? throw new InvalidArgumentException('нужен --comment'));

            return ['closed' => (int) $opt('id')];
        })(),
        default => throw new InvalidArgumentException('команда: list | retry --id= | retry-all | close --id= --comment='),
    };
    if (isset($opts['json']) || $command !== 'list') {
        echo json_encode($out, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), "\n";
    } else {
        /** @var list<array{id: int, seq: int|null, entity_type: string, guid: string, op: string, status: string, attempts: int, error: string|null, updated_at: int}> $out */
        foreach ($out as $r) {
            printf("#%d seq=%s %s %s %s %s попыток=%d %s — %s\n", $r['id'], $r['seq'] ?? '-', $r['status'], $r['entity_type'], $r['op'], $r['guid'], $r['attempts'], date('d.m H:i', $r['updated_at']), (string) $r['error']);
        }
        printf("всего: %d\n", count($out));
    }
} catch (Throwable $e) {
    fwrite(STDERR, 'deadletter: ' . $e->getMessage() . "\n");
    exit(1);
}
