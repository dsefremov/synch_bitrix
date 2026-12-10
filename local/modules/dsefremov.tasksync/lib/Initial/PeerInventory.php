<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Initial;

use Dsefremov\Tasksync\Entity\Task\TaskHandler;
use Dsefremov\Tasksync\Guid\Uuid;
use Dsefremov\Tasksync\Registry\GuidRecord;
use Dsefremov\Tasksync\Sync\Node;

/**
 * Действие inventory (#27): снимки сущностей стенда с GUID из реестра — по одной странице, курсор по GUID.
 * Локальные ID наружу не уходят; удалённые не входят. Для задач — CREATED_DATE (сопоставление ±60 с).
 */
final class PeerInventory
{
    public const MAX_LIMIT = 500;

    public function __construct(private readonly Node $node) {}

    /**
     * @return array{items: list<array{guid: string, fields: array<string, mixed>, extra: array<string, mixed>}>, next: string|null}
     */
    public function page(string $entityType, string $after, int $limit): array
    {
        if (!$this->node->handlers->has($entityType)) {
            throw new \InvalidArgumentException('неизвестный тип ' . $entityType);
        }
        if ($after !== '' && preg_match('/^[0-9a-f]{32}$/', $after) !== 1) {
            throw new \InvalidArgumentException('after — 32 hex-символа');
        }
        $limit = max(1, min(self::MAX_LIMIT, $limit));
        $rows = $this->node->db->fetchAll(
            'SELECT LOWER(HEX(GUID)) AS H, LOCAL_ID FROM b_tasksync_guid WHERE ENTITY_TYPE = ? AND STATE = ? AND LOCAL_ID IS NOT NULL AND HEX(GUID) > ? ORDER BY GUID LIMIT ' . $limit,
            [$entityType, GuidRecord::STATE_ACTIVE, strtoupper($after)],
        );
        $handler = $this->node->handlers->get($entityType);
        $items = [];
        $last = null;
        foreach ($rows as $r) {
            $last = (string) $r['H'];
            $localId = (int) $r['LOCAL_ID'];
            $fields = $handler->snapshot($localId);
            if ($fields === null) {
                continue;
            }
            $extra = [];
            if ($handler instanceof TaskHandler) {
                $extra['CREATED_DATE'] = $handler->createdDate($localId);
            }
            $items[] = ['guid' => Uuid::fromBinary((string) hex2bin($last)), 'fields' => $fields, 'extra' => $extra];
        }

        return ['items' => $items, 'next' => \count($rows) === $limit ? $last : null];
    }
}
