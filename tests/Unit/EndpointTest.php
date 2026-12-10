<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Tests\Unit;

use Dsefremov\Tasksync\Clock\Hlc;
use Dsefremov\Tasksync\Entity\File\FileHandler;
use Dsefremov\Tasksync\Envelope\Envelope;
use Dsefremov\Tasksync\Envelope\EnvelopeException;
use Dsefremov\Tasksync\Guid\Uuid;
use Dsefremov\Tasksync\Observe\SqlSignalLog;
use Dsefremov\Tasksync\Sync\Endpoint;
use Dsefremov\Tasksync\Sync\Node;
use Dsefremov\Tasksync\Tests\Support\FakeTime;
use Dsefremov\Tasksync\Tests\Support\Pair;
use Dsefremov\Tasksync\Tests\Support\TestNode;
use Dsefremov\Tasksync\Transport\CurlPeerClient;
use Dsefremov\Tasksync\Transport\Signer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Проверка подписи в начале действия (ADR-010): одна базовая процедура Endpoint::handle для всех действий,
 * ни одно действие (и новое тоже) не выполняет работу без подписи.
 */
final class EndpointTest extends TestCase
{
    private const API = __DIR__ . '/../../local/modules/dsefremov.tasksync/lib/Bitrix/Controller/Api.php';

    /** @return iterable<string, array{string}> */
    public static function routes(): iterable
    {
        foreach (array_keys(Endpoint::ROUTES) as $action) {
            yield $action => [$action];
        }
    }

    #[DataProvider('routes')]
    public function testEveryActionRejectsUnsignedRequestBeforeDoingWork(string $action): void
    {
        $time = new FakeTime();
        $n = new TestNode('b24b', 'b24a', $time);
        $endpoint = new Endpoint($n->node, Pair::verifier($n, 'b24b', 'b24a'));
        $guid = Uuid::v4();
        $hlc = Hlc::parse('1764400000000-0-b24a');
        $fields = ['TITLE' => ['v' => 'x', 'hlc' => $hlc]];
        $env = new Envelope(Uuid::v4(), Envelope::opKey('stub_note', $guid, 'upsert', 0, $fields), 'b24a', 1, 'stub_note', 2, $guid, 'upsert', 0, 1, $hlc, $fields);
        $body = match ($action) {
            'receive' => (string) json_encode(['envelopes' => [$env->toArray()]]),
            'hello' => (string) json_encode(['node' => 'b24a', 'primary_node' => 'b24a', 'applied_seq' => 5, 'max_seq' => 9, 'restore_epoch' => 1]),
            'inventory' => (string) json_encode(['type' => 'user', 'after' => '', 'limit' => 10]),
            'request' => (string) json_encode(['guids' => [$guid]]),
            'buckets' => (string) json_encode(['types' => ['stub_note']]),
            'items' => (string) json_encode(['type' => 'stub_note', 'buckets' => ['00']]),
            'resync' => (string) json_encode(['phase' => 'status']),
            default => '',
        };
        $now = intdiv($time->ms, 1000);
        $path = CurlPeerClient::PATH . $action;
        if ($action === 'file') {
            $fileGuid = $n->node->registry->registerLocal(FileHandler::TYPE, $n->files->upload('a.txt', 'A'), 'b24b')->guid;
            $path .= '&' . http_build_query(['guid' => $fileGuid, 'exp' => (string) ($now + 60)]);
        }
        $before = $this->state($n);
        $method = Endpoint::ROUTES[$action];

        // без заголовков, с чужим ключом, с подписью другого тела
        $variants = [
            'нет подписи' => [],
            'чужой ключ' => Signer::headers('k1', str_repeat('0', 64), $method, $path, $body, $now),
            'подпись другого тела' => Signer::headers('k1', Pair::SECRET, $method, $path, $body . ' ', $now),
        ];
        foreach ($variants as $label => $headers) {
            $r = $endpoint->handle($action, $method, $path, $headers, $body, '10.10.11.5', true, $now);
            self::assertSame(401, $r['status'], $action . ': ' . $label);
            self::assertSame(['error' => 'Unauthorized'], $r['body'], 'ответ без деталей');
        }
        $r = $endpoint->handle($action, $method, $path, Signer::headers('k1', Pair::SECRET, $method, $path, $body, $now), $body, '10.10.11.5', false, $now);
        self::assertSame(403, $r['status'], 'без HTTPS');
        $r = $endpoint->handle($action, $method, $path, Signer::headers('k1', Pair::SECRET, $method, $path, $body, $now), $body, '192.0.2.1', true, $now);
        self::assertSame(403, $r['status'], 'IP вне списка');
        self::assertSame($before, $this->state($n), $action . ': без подписи ничего не изменилось');

        self::assertCount(1, $n->node->signalLog->recent(10, SqlSignalLog::AUTH_FAILED), 'пять отказов — один сигнал (не чаще раза в 10 минут)');

        $r = $endpoint->handle($action, $method, $path, Signer::headers('k1', Pair::SECRET, $method, $path, $body, $now), $body, '10.10.11.5', true, $now);
        self::assertSame(200, $r['status'], $action . ': с подписью работает');
    }

    public function testUnknownActionAndWrongMethod(): void
    {
        $n = new TestNode('b24b', 'b24a', new FakeTime());
        $endpoint = new Endpoint($n->node, Pair::verifier($n, 'b24b', 'b24a'));
        self::assertSame(404, $endpoint->handle('delete_all', 'POST', '/x', [], '', '10.10.11.5', true, 0)['status']);
        self::assertSame(405, $endpoint->handle('receive', 'GET', '/x', [], '', '10.10.11.5', true, 0)['status']);
    }

    /**
     * Контроллер D7 не содержит своей логики: набор *Action = Endpoint::ROUTES, тело каждого —
     * ровно `return $this->dispatch('<имя>');`, configureActions строится из ROUTES. Новое действие без
     * записи в ROUTES или с собственным кодом этот тест не пропустит.
     */
    public function testControllerActionsOnlyDispatchThroughEndpoint(): void
    {
        $source = (string) file_get_contents(self::API);
        $tokens = \PhpToken::tokenize($source);
        $actions = [];
        $publicMethods = [];
        $count = \count($tokens);
        for ($i = 0; $i < $count; ++$i) {
            if (!$tokens[$i]->is(T_FUNCTION)) {
                continue;
            }
            $j = $i + 1;
            while ($tokens[$j]->is(T_WHITESPACE)) {
                ++$j;
            }
            $name = $tokens[$j]->text;
            $k = $i - 1;
            $modifiers = [];
            while ($k > 0 && ($tokens[$k]->is([T_WHITESPACE, T_PUBLIC, T_PROTECTED, T_PRIVATE, T_STATIC, T_FINAL, T_DOC_COMMENT]))) {
                $modifiers[] = $tokens[$k]->id;
                --$k;
            }
            if (\in_array(T_PUBLIC, $modifiers, true)) {
                $publicMethods[] = $name;
            }
            if (!str_ends_with($name, 'Action')) {
                continue;
            }
            // тело метода
            while ($tokens[$j]->text !== '{') {
                ++$j;
            }
            $depth = 0;
            $body = '';
            for (; $j < $count; ++$j) {
                $t = $tokens[$j]->text;
                $depth += $t === '{' ? 1 : ($t === '}' ? -1 : 0);
                if (!$tokens[$j]->is([T_WHITESPACE, T_COMMENT])) {
                    $body .= $t;
                }
                if ($depth === 0) {
                    break;
                }
            }
            $action = substr($name, 0, -\strlen('Action'));
            $actions[] = $action;
            self::assertSame("{return\$this->dispatch('" . $action . "');}", $body, $name . ' должен только вызывать dispatch');
        }
        sort($actions);
        $routes = array_keys(Endpoint::ROUTES);
        sort($routes);
        self::assertSame($routes, $actions, 'действия контроллера = Endpoint::ROUTES');
        sort($publicMethods);
        self::assertSame(['bucketsAction', 'capabilitiesAction', 'configureActions', 'fileAction', 'helloAction', 'inventoryAction', 'itemsAction', 'readyAction', 'receiveAction', 'requestAction', 'resyncAction'], $publicMethods);
        self::assertStringContainsString('Endpoint::ROUTES);', $source, 'configureActions из ROUTES');
        self::assertStringNotContainsString('->verify(', $source, 'своей проверки подписи в контроллере нет');

        $public = array_map(static fn(\ReflectionMethod $m): string => $m->getName(), (new \ReflectionClass(Endpoint::class))->getMethods(\ReflectionMethod::IS_PUBLIC));
        sort($public);
        self::assertSame(['__construct', 'handle'], $public, 'у Endpoint одна публичная точка входа');
    }

    public function testEnvelopeRejectsMalformedRestoreAndGap(): void
    {
        $guid = Uuid::v4();
        $hlc = Hlc::parse('1764400000000-0-b24a');
        $fields = ['TITLE' => ['v' => 'x', 'hlc' => $hlc]];
        $restore = new Envelope(Uuid::v4(), Envelope::opKey('stub_note', $guid, 'restore', 0, $fields, []), 'b24a', 1, 'stub_note', 2, $guid, 'restore', 0, 1, $hlc, $fields);
        try {
            Envelope::fromArray(self::roundTrip($restore));
            self::fail('restore без ref.deleted_hlc');
        } catch (EnvelopeException $e) {
            self::assertStringStartsWith('ref.deleted_hlc', $e->getMessage());
        }
        $ref = ['event_id' => 'not-a-uuid'];
        $gap = new Envelope(Uuid::v4(), Envelope::opKey('stub_note', $guid, 'gap', 0, [], $ref), 'b24a', 1, 'stub_note', 1, $guid, 'gap', 0, 1, $hlc, [], [], [], $ref);
        try {
            Envelope::fromArray(self::roundTrip($gap));
            self::fail('gap без event_id');
        } catch (EnvelopeException $e) {
            self::assertStringStartsWith('ref.event_id', $e->getMessage());
        }
        $okRef = ['event_id' => Uuid::v4(), 'reason' => 'dead'];
        $gap = new Envelope(Uuid::v4(), Envelope::opKey('stub_note', $guid, 'gap', 0, [], $okRef), 'b24a', 1, 'stub_note', 1, $guid, 'gap', 0, 1, $hlc, [], [], [], $okRef);
        self::assertSame($okRef, Envelope::fromArray(self::roundTrip($gap))->ref);
        // ref входит в op_key: подмена ссылки ломает ключ
        $tampered = self::roundTrip($gap);
        \assert(\is_array($tampered['ref']));
        $tampered['ref']['event_id'] = Uuid::v4();
        $this->expectException(EnvelopeException::class);
        Envelope::fromArray($tampered);
    }

    /** @return array<mixed> */
    private static function roundTrip(Envelope $e): array
    {
        $data = json_decode((string) json_encode($e->toArray()), true);
        self::assertIsArray($data);

        return $data;
    }

    /** @return array<string, mixed> */
    private function state(TestNode $n): array
    {
        return [
            'inbox' => $n->db->fetchAll('SELECT EVENT_ID FROM b_tasksync_inbox'),
            'guid' => $n->db->fetchAll('SELECT ID FROM b_tasksync_guid'),
            'notes' => $n->notes->all(),
            // отказ подписи пишет только троттлинговый алерт auth_failed (ARCH 3.13.8) — остальное не меняется
            'cursors' => $n->db->fetchAll("SELECT NAME, VALUE FROM b_tasksync_cursor WHERE NAME <> 'auth_failed_signalled' ORDER BY NAME"),
            'signals' => $n->db->fetchAll("SELECT ID FROM b_tasksync_signal WHERE CODE <> 'auth_failed'"),
            'acked' => $n->node->cursors->get(Node::cursor('peer_acked_seq', 'b24a')),
        ];
    }
}
