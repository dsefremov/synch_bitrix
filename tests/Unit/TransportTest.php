<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Tests\Unit;

use Dsefremov\Tasksync\Tests\Support\SqliteSchema;
use Dsefremov\Tasksync\Transport\AuthException;
use Dsefremov\Tasksync\Transport\IpAllowList;
use Dsefremov\Tasksync\Transport\RequestVerifier;
use Dsefremov\Tasksync\Transport\Signer;
use Dsefremov\Tasksync\Transport\SqlNonceStore;
use Dsefremov\Tasksync\Transport\TransportConfig;
use PHPUnit\Framework\TestCase;

final class TransportTest extends TestCase
{
    private const OLD = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const NEW = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';
    private const PATH = '/bitrix/services/main/ajax.php?action=dsefremov:tasksync.api.receive';
    private const NOW = 1_764_400_000;

    /** @param array<string, string> $keys */
    private static function verifier(array $keys = ['k1' => self::OLD], bool $requireHttps = true): RequestVerifier
    {
        return new RequestVerifier(
            new TransportConfig('b24b', 'b24a', 'https://b24a.test', 'b24a', (string) array_key_first($keys), $keys, ['10.10.10.0/24', 'fd00::/64'], $requireHttps),
            new SqlNonceStore(SqliteSchema::create()),
        );
    }

    /** @return array<string, string> */
    private static function signed(string $keyId, string $secret, string $body = '{"envelopes":[]}', int $ts = self::NOW, ?string $nonce = null): array
    {
        return Signer::headers($keyId, $secret, 'POST', self::PATH, $body, $ts, $nonce);
    }

    private static function reason(callable $fn): string
    {
        try {
            $fn();
        } catch (AuthException $e) {
            return $e->status . ' ' . $e->reason;
        }

        return 'ok';
    }

    public function testValidRequestPasses(): void
    {
        $v = self::verifier();
        self::assertSame('k1', $v->verify('POST', self::PATH, self::signed('k1', self::OLD), '{"envelopes":[]}', '10.10.10.7', true, self::NOW));
    }

    public function testHeaderNamesAreCaseInsensitive(): void
    {
        $headers = array_change_key_case(self::signed('k1', self::OLD), CASE_LOWER);
        self::assertSame('k1', self::verifier()->verify('POST', self::PATH, $headers, '{"envelopes":[]}', '10.10.10.7', true, self::NOW));
    }

    public function testRejections(): void
    {
        $body = '{"envelopes":[]}';
        $good = self::signed('k1', self::OLD, $body);
        $cases = [
            'без подписи' => fn() => self::verifier()->verify('POST', self::PATH, [], $body, '10.10.10.7', true, self::NOW),
            'плохая подпись' => fn() => self::verifier()->verify('POST', self::PATH, [Signer::H_SIGNATURE => str_repeat('0', 64)] + $good, $body, '10.10.10.7', true, self::NOW),
            'подменено тело' => fn() => self::verifier()->verify('POST', self::PATH, $good, '{"envelopes":[1]}', '10.10.10.7', true, self::NOW),
            'другой путь' => fn() => self::verifier()->verify('POST', self::PATH . 'x', $good, $body, '10.10.10.7', true, self::NOW),
            'старый запрос' => fn() => self::verifier()->verify('POST', self::PATH, self::signed('k1', self::OLD, $body, self::NOW - 301), $body, '10.10.10.7', true, self::NOW),
            'из будущего' => fn() => self::verifier()->verify('POST', self::PATH, self::signed('k1', self::OLD, $body, self::NOW + 301), $body, '10.10.10.7', true, self::NOW),
            'чужой ключ' => fn() => self::verifier()->verify('POST', self::PATH, self::signed('k9', self::OLD, $body), $body, '10.10.10.7', true, self::NOW),
            'чужой IP' => fn() => self::verifier()->verify('POST', self::PATH, $good, $body, '10.10.12.7', true, self::NOW),
            'без HTTPS' => fn() => self::verifier()->verify('POST', self::PATH, $good, $body, '10.10.10.7', false, self::NOW),
        ];
        $got = array_map(self::reason(...), $cases);
        self::assertSame([
            'без подписи' => '401 missing headers',
            'плохая подпись' => '401 bad signature',
            'подменено тело' => '401 bad signature',
            'другой путь' => '401 bad signature',
            'старый запрос' => '401 timestamp outside window',
            'из будущего' => '401 timestamp outside window',
            'чужой ключ' => '401 unknown key id',
            'чужой IP' => '403 ip not allowed: 10.10.12.7',
            'без HTTPS' => '403 not https',
        ], $got);
    }

    public function testPublicMessageHasNoSignatureDetails(): void
    {
        $e = new AuthException(401, 'bad signature');
        self::assertSame('Unauthorized', $e->getMessage());
        self::assertSame('Forbidden', (new AuthException(403, 'ip'))->getMessage());
    }

    public function testReplayOfSameNonceIsRejected(): void
    {
        $v = self::verifier();
        $headers = self::signed('k1', self::OLD, '{}', self::NOW, 'nonce-0123456789abcdef');
        $v->verify('POST', self::PATH, $headers, '{}', '10.10.10.7', true, self::NOW);
        self::assertSame('401 nonce replay', self::reason(fn() => $v->verify('POST', self::PATH, $headers, '{}', '10.10.10.7', true, self::NOW + 1)));
    }

    public function testKeyRotationAcceptsBothKeys(): void
    {
        // шаг ротации: получатель уже знает новый ключ и ещё принимает старый
        $v = self::verifier(['k2' => self::NEW, 'k1' => self::OLD]);
        self::assertSame('k1', $v->verify('POST', self::PATH, self::signed('k1', self::OLD), '{"envelopes":[]}', '10.10.10.7', true, self::NOW));
        self::assertSame('k2', $v->verify('POST', self::PATH, self::signed('k2', self::NEW), '{"envelopes":[]}', '10.10.10.7', true, self::NOW));
        // старый секрет под новым id не проходит
        self::assertSame('401 bad signature', self::reason(fn() => $v->verify('POST', self::PATH, self::signed('k2', self::OLD), '{"envelopes":[]}', '10.10.10.7', true, self::NOW)));
    }

    public function testIpAllowList(): void
    {
        $list = new IpAllowList(['10.10.10.0/24', '192.168.1.5', 'fd00::/64', '172.16.0.0/12']);
        self::assertTrue($list->allows('10.10.10.255'));
        self::assertFalse($list->allows('10.10.11.1'));
        self::assertTrue($list->allows('192.168.1.5'));
        self::assertFalse($list->allows('192.168.1.6'));
        self::assertTrue($list->allows('fd00::1234'));
        self::assertFalse($list->allows('fd00:0:0:1::1'));
        self::assertTrue($list->allows('172.31.255.1'));
        self::assertFalse($list->allows('172.32.0.1'));
        self::assertFalse($list->allows('not-an-ip'));
        self::assertFalse((new IpAllowList([]))->allows('10.10.10.1'), 'пустой список — запрещено всё');
    }

    public function testConfigFromSettingsAndEnv(): void
    {
        $c = TransportConfig::fromArray([
            'node_id' => 'b24a', 'peer_node_id' => 'b24b', 'peer_url' => 'https://b24b.test/',
            'sign_key_id' => 'k2', 'keys' => ['k1' => self::OLD, 'k2' => self::NEW], 'allowed_ips' => ['10.10.11.0/24'],
        ]);
        self::assertSame('https://b24b.test', $c->peerUrl);
        self::assertSame('b24a', $c->primaryNode, 'по умолчанию главный — этот стенд');
        self::assertSame(self::NEW, $c->signSecret());
        $fromEnv = TransportConfig::fromArray(
            ['node_id' => 'b24b', 'peer_node_id' => 'b24a', 'primary_node' => 'b24a', 'peer_url' => 'https://b24a.test'],
            ['TASKSYNC_KEY_SECRET' => self::OLD, 'TASKSYNC_SIGN_KEY_ID' => 'env1'],
        );
        self::assertSame(['env1' => self::OLD], $fromEnv->keys);
        $this->expectException(\InvalidArgumentException::class);
        TransportConfig::fromArray(['node_id' => 'b24a', 'peer_node_id' => 'b24b', 'keys' => ['k1' => 'short']]);
    }
}
