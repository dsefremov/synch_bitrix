<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Sync;

use Dsefremov\Tasksync\Observe\SqlSignalLog;
use Dsefremov\Tasksync\Transport\PeerClient;

/**
 * Получатель сам запрашивает недостающую зависимость (#28, ARCH.md 3.13.4): событие ждёт (parked) дольше
 * dependency_request_minutes (по умолчанию 10 минут, опция модуля) — GUID зависимостей, которых нет в реестре, уходят пиру действием request. Пир ставит их в свой
 * список «грязных» (requested), и текущее состояние приходит обычным потоком с seq (а не снимком вне потока:
 * водяные знаки и порядок не ломаются). Повтор запроса — не чаще того же интервала.
 */
final class DependencyRequests
{
    /** интервал по умолчанию; на узле — Node::$dependencyRequestAfter (опция dependency_request_minutes) */
    public const DEFAULT_AFTER_SECONDS = 600;

    public function __construct(private readonly Node $node, private readonly PeerClient $client) {}

    /** @return int сколько GUID запрошено */
    public function run(): int
    {
        $now = $this->node->now();
        $after = max(60, $this->node->dependencyRequestAfter);
        $rows = $this->node->inbox->parkedOverdue($now - $after, $now - $after);
        $guids = [];
        foreach ($rows as $row) {
            foreach ($row['waiting_for'] as $guid) {
                if ($this->node->registry->findByGuid($this->node->registry->canonical($guid))?->localId === null) {
                    $guids[$guid] = true;
                }
            }
        }
        if ($guids === []) {
            return 0;
        }
        $list = array_keys($guids);
        $response = $this->client->call('request', json_encode(['guids' => $list], JSON_THROW_ON_ERROR));
        if ($response->status !== 200) {
            return 0;
        }
        $this->node->inbox->markRequested(array_column($rows, 'id'), $now);
        $this->node->signal(SqlSignalLog::DEPENDENCY_REQUESTED, sprintf('событие ждёт зависимость дольше %d мин — запрошено у %s: %s', intdiv($after, 60), $this->node->peerNodeId, implode(', ', $list)));

        return \count($list);
    }

    /**
     * Сторона отправителя: запрошенные GUID — в список «грязных» (requested); неизвестные — в ответе.
     *
     * @param array<mixed> $body {guids: list<string>}
     *
     * @return array{accepted: int, unknown: list<string>}
     */
    public static function accept(Node $node, array $body): array
    {
        $guids = $body['guids'] ?? null;
        if (!\is_array($guids) || \count($guids) > 1000) {
            throw new \InvalidArgumentException('guids: ожидается список до 1000 GUID');
        }
        $accepted = 0;
        $unknown = [];
        $now = $node->now();
        foreach ($guids as $guid) {
            if (!\is_string($guid) || !\Dsefremov\Tasksync\Guid\Uuid::isValid($guid)) {
                throw new \InvalidArgumentException('guids: неверный GUID');
            }
            $record = $node->registry->findByGuid($node->registry->canonical($guid));
            if ($record === null) {
                $unknown[] = $guid;
                continue;
            }
            $node->dirty->add($record->guid, $record->entityType, \Dsefremov\Tasksync\Queue\SqlDirtyList::REASON_REQUESTED, $now);
            ++$accepted;
        }

        return ['accepted' => $accepted, 'unknown' => $unknown];
    }
}
