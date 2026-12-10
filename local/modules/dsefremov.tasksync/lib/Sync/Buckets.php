<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Sync;

use Dsefremov\Tasksync\Entity\Group\GroupHandler;
use Dsefremov\Tasksync\Entity\User\UserHandler;
use Dsefremov\Tasksync\Guid\Uuid;
use Dsefremov\Tasksync\Registry\GuidRecord;

/**
 * 256 корзин хэшей (#29, ARCH.md 3.13.6): корзина — первый байт GUID; сводный хэш корзины — сумма
 * hash64(guid ‖ state_hash) по модулю 2^64 и число элементов. Равенство корзин у пары — множества GUID и их
 * синхронизируемое состояние совпали; отличающиеся корзины сравниваются поэлементно списками (guid, state_hash).
 * Считается по запросу (Resync, действия buckets и bucket_items) с нуля — заодно ловит ошибку накопления.
 *
 * state_hash: удалён — «deleted»; пользователи и группы — «present» (после сопоставления они не перезаписываются,
 * ADR-016, а смена ФИО/email в v1 не синхронизируется — ТЗ); прочие — sha256 канонического снимка (множества
 * отсортированы) в режиме «ссылки только для чтения» (ничего не регистрируется); сущности уже нет — «missing».
 */
final class Buckets
{
    public const DELETED = 'deleted';
    public const PRESENT = 'present';
    public const MISSING = 'missing';
    private const PRESENCE_ONLY = [UserHandler::TYPE, GroupHandler::TYPE];

    public function __construct(private readonly Node $node) {}

    /** @return array<string, array{s: string, n: int}> корзина (2 hex) → сумма (16 hex) и число */
    public function digest(string $entityType): array
    {
        $out = [];
        foreach ($this->records($entityType, null) as $guid => $h) {
            $b = substr(str_replace('-', '', $guid), 0, 2);
            $out[$b] ??= ['s' => '0000000000000000', 'n' => 0];
            $out[$b]['s'] = self::add64($out[$b]['s'], substr(hash('sha256', $guid . '|' . $h), 0, 16));
            ++$out[$b]['n'];
        }
        ksort($out);

        return $out;
    }

    /**
     * @param list<string> $buckets
     *
     * @return array<string, string> guid → state_hash
     */
    public function items(string $entityType, array $buckets): array
    {
        return $this->records($entityType, $buckets);
    }

    /**
     * @param list<string>|null $buckets
     *
     * @return array<string, string>
     */
    private function records(string $entityType, ?array $buckets): array
    {
        if (!$this->node->handlers->has($entityType)) {
            throw new \InvalidArgumentException('неизвестный тип ' . $entityType);
        }
        $where = 'ENTITY_TYPE = ?';
        $params = [$entityType];
        if ($buckets !== null) {
            $buckets = array_values(array_filter($buckets, static fn(string $b): bool => preg_match('/^[0-9a-f]{2}$/', $b) === 1));
            if ($buckets === []) {
                return [];
            }
            $where .= ' AND SUBSTR(LOWER(HEX(GUID)), 1, 2) IN (' . implode(', ', array_fill(0, \count($buckets), '?')) . ')';
            array_push($params, ...$buckets);
        }
        $handler = $this->node->handlers->get($entityType);
        $out = [];
        foreach ($this->node->db->fetchAll('SELECT LOWER(HEX(GUID)) AS H, LOCAL_ID, STATE FROM b_tasksync_guid WHERE ' . $where . ' ORDER BY GUID', $params) as $r) {
            $guid = Uuid::fromBinary((string) hex2bin((string) $r['H']));
            if ($r['STATE'] === GuidRecord::STATE_DELETED) {
                $out[$guid] = self::DELETED;
                continue;
            }
            if (\in_array($entityType, self::PRESENCE_ONLY, true)) {
                $out[$guid] = self::PRESENT;
                continue;
            }
            $localId = $r['LOCAL_ID'] === null ? null : (int) $r['LOCAL_ID'];
            $snapshot = $localId === null ? null : SyncContext::readOnlyRefs(static fn(): ?array => $handler->snapshot($localId));
            $out[$guid] = $snapshot === null ? self::MISSING : hash('sha256', json_encode(self::canonical($snapshot, $handler->setFields()), JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR));
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $snapshot
     * @param list<string>         $setFields
     *
     * @return array<string, mixed>
     */
    private static function canonical(array $snapshot, array $setFields): array
    {
        ksort($snapshot);
        foreach ($setFields as $f) {
            if (\is_array($snapshot[$f] ?? null)) {
                $list = array_map(static fn($v): string => \is_string($v) ? $v : json_encode($v, JSON_THROW_ON_ERROR), $snapshot[$f]);
                sort($list);
                $snapshot[$f] = $list;
            }
        }

        return $snapshot;
    }

    /** Сложение 64-битных чисел (16 hex) по модулю 2^64 — без переполнения int PHP */
    public static function add64(string $a, string $b): string
    {
        $lo = (int) hexdec(substr($a, 8)) + (int) hexdec(substr($b, 8));
        $hi = ((int) hexdec(substr($a, 0, 8)) + (int) hexdec(substr($b, 0, 8)) + ($lo >> 32)) & 0xFFFFFFFF;

        return sprintf('%08x%08x', $hi, $lo & 0xFFFFFFFF);
    }
}
