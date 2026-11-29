<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Initial;

use Dsefremov\Tasksync\Clock\Hlc;
use Dsefremov\Tasksync\Conflict\FieldVersion;
use Dsefremov\Tasksync\Conflict\SqlConflictLog;
use Dsefremov\Tasksync\Entity\Chat\ChatMessageHandler;
use Dsefremov\Tasksync\Entity\Checklist\ChecklistHandler;
use Dsefremov\Tasksync\Entity\EntityHandler;
use Dsefremov\Tasksync\Entity\File\FileHandler;
use Dsefremov\Tasksync\Entity\GuidAwareHandler;
use Dsefremov\Tasksync\Entity\MatchingHandler;
use Dsefremov\Tasksync\Entity\Task\TaskHandler;
use Dsefremov\Tasksync\Guid\Uuid;
use Dsefremov\Tasksync\State\SyncState;
use Dsefremov\Tasksync\Sync\ChangeRecorder;
use Dsefremov\Tasksync\Sync\Node;
use Dsefremov\Tasksync\Sync\PendingMatchException;
use Dsefremov\Tasksync\Sync\SetMerge;
use Dsefremov\Tasksync\Sync\SyncContext;
use Dsefremov\Tasksync\Transport\PeerClient;

/**
 * Сопоставление стенда 2 с выгрузкой стенда 1 (#27, ARCH 3.12.6, ADR-024).
 *
 * Правила по типам: пользователи и группы — правила обработчика (XML_ID → email → логин; имя группы);
 * файлы — SHA256 + размер (одинаковые взаимозаменяемы — по порядку); задачи — нормализованное название + автор + группа + родитель, дата создания ±60 с;
 * пункты чек-листа — задача + родитель + название, одинаковые — по порядку SORT_INDEX; сообщения чата —
 * задача + автор + хеш текста, дата ±60 с. Пара 1:1 связывается: элемент стенда 2 получает GUID стенда 1
 * (свой GUID, если был, становится псевдонимом — механизм ADR-017). Больше одного кандидата или кандидат
 * у нескольких элементов стенда 1 — неоднозначная пара: без GUID, ждёт решения (cli/initial.php resolve).
 *
 * Расхождения связанной пары: побеждают значения стенда 1 (они придут его выгрузкой), значение стенда 2 —
 * в журнал конфликтов с правилом initial_primary_wins. Элементы множеств, которых нет на стенде 1,
 * убираются сразу (иначе слияние ADR-015 сочло бы их новыми добавлениями стенда 2).
 */
final class Matcher
{
    public const DATE_WINDOW = 60;
    private const PAGE = 200;
    private const PASSES = 8;

    private int $divergent = 0;
    /** @var list<array{guid: string, field: string, primary: mixed, local: mixed}> */
    private array $divergences = [];

    public function __construct(
        private readonly Node $node,
        private readonly LocalInventory $inventory,
        private readonly PeerClient $peer,
        private readonly bool $dryRun = false,
    ) {}

    /** @return array<string, mixed> */
    public function matchType(string $type): array
    {
        $handler = $this->node->handlers->get($type);
        $peerItems = $this->fetch($type);
        $peerGuids = [];
        foreach ($peerItems as $item) {
            $peerGuids[$item['guid']] = true;
        }
        $report = ['peer' => \count($peerItems), 'already' => 0, 'linked' => 0, 'rekeyed' => 0, 'ambiguous' => 0, 'peer_only' => 0, 'local_only' => 0];
        $pairs = [];
        $ambiguous = [];
        $this->divergent = 0;
        $this->divergences = [];
        $pending = [];
        foreach ($peerItems as $item) {
            if ($this->node->registry->findByGuid($item['guid']) !== null) {
                ++$report['already'];
            } else {
                $pending[$item['guid']] = $item;
            }
        }
        $pool = $this->pool($type, $peerGuids);
        $candidates = [];
        for ($pass = 0; $pass < self::PASSES && $pending !== []; ++$pass) {
            $candidates = $this->candidates($type, $handler, $pending, $pool);
            $claims = [];
            foreach ($candidates as $guid => $ids) {
                foreach ($ids as $id) {
                    $claims[$id][] = $guid;
                }
            }
            $progress = false;
            foreach ($candidates as $guid => $ids) {
                $decision = $this->node->initial->candidate($type, $guid);
                $decided = $decision !== null && $decision['status'] === SqlInitialStore::LINK;
                if ($decision !== null && !$decided) {
                    continue; // открыта, отложена или «разные» — не связываем автоматически
                }
                if ($decided) {
                    $chosen = $decision['decision_local_id'] ?? 0;
                    $ids = isset($pool[$chosen]) ? [$chosen] : []; // решение оператора (resolve link)
                }
                if (\count($ids) !== 1 || (!$decided && \count($claims[$ids[0]]) !== 1)) {
                    continue;
                }
                $mode = $this->link($type, $handler, $ids[0], $pending[$guid]);
                if ($mode === 'rekeyed') {
                    ++$report['rekeyed'];
                } else {
                    ++$report['linked'];
                }
                $pairs[] = ['guid' => $guid, 'local_id' => $ids[0], 'mode' => $mode, 'title' => self::title($pending[$guid]['fields'])];
                if ($decided) {
                    $this->node->initial->markResolved($type, $guid, $this->node->now());
                }
                unset($pending[$guid], $pool[$ids[0]], $candidates[$guid]);
                $progress = true;
            }
            if (!$progress) {
                break; // следующий проход нужен, только если связались родители (задачи, пункты)
            }
        }
        foreach ($pending as $guid => $item) {
            $ids = $candidates[$guid] ?? [];
            $decision = $this->node->initial->candidate($type, $guid);
            if ($decision !== null && $decision['status'] === SqlInitialStore::DISTINCT) {
                ++$report['peer_only'];
                continue;
            }
            if ($ids === []) {
                if ($decision === null) {
                    ++$report['peer_only']; // будет создан здесь выгрузкой стенда 1
                    continue;
                }
                $ids = $decision['candidates']; // кандидаты пропали из пула — пара остаётся на решении
            }
            $reason = \count($ids) > 1 ? sprintf('кандидатов: %d', \count($ids)) : 'кандидат подходит нескольким элементам стенда 1';
            $this->node->initial->saveCandidate($type, $guid, $ids, $reason, $this->node->now());
            ++$report['ambiguous'];
            $ambiguous[] = ['guid' => $guid, 'candidates' => $ids, 'reason' => $reason, 'title' => self::title($item['fields'])];
        }
        foreach (array_keys($pool) as $id) {
            if (!$this->node->initial->isPending($type, $id)) {
                ++$report['local_only'];
            }
        }

        return $report + ['divergent' => $this->divergent, 'pairs' => $pairs, 'ambiguous_list' => $ambiguous, 'divergences' => $this->divergences];
    }

    /**
     * Элементы стенда 2, которые ещё могут стать парой: без GUID или со своим GUID, неизвестным стенду 1.
     *
     * @param array<string, true> $peerGuids
     *
     * @return array<int, true>
     */
    private function pool(string $type, array $peerGuids): array
    {
        $pool = [];
        $after = 0;
        while (($ids = $this->inventory->ids($type, $after, 500)) !== []) {
            foreach ($ids as $id) {
                $after = $id;
                $record = $this->node->registry->findByLocal($type, $id);
                if ($record === null || ($record->originNode === $this->node->nodeId && !$record->isDeleted() && !isset($peerGuids[$record->guid]))) {
                    $pool[$id] = true;
                }
            }
        }

        return $pool;
    }

    /**
     * @param array<string, array{guid: string, fields: array<string, mixed>, extra: array<string, mixed>}> $pending
     * @param array<int, true> $pool
     *
     * @return array<string, list<int>>
     */
    private function candidates(string $type, EntityHandler $handler, array $pending, array $pool): array
    {
        $out = [];
        if ($handler instanceof MatchingHandler && $type !== FileHandler::TYPE) {
            foreach ($pending as $guid => $item) {
                $out[$guid] = array_values(array_filter($handler->match($item['fields']), static fn(int $id): bool => isset($pool[$id])));
            }

            return $out;
        }
        // ключ сопоставления у элементов стенда 2 — по снимку «только чтение»: ссылки на связанные — GUID стенда 1
        $index = [];
        foreach (array_keys($pool) as $id) {
            $snapshot = SyncContext::readOnlyRefs(fn(): ?array => $handler->snapshot($id));
            if ($snapshot === null) {
                continue;
            }
            $extra = $handler instanceof TaskHandler ? ['CREATED_DATE' => $handler->createdDate($id)] : [];
            $index[self::key($type, $snapshot)][] = ['id' => $id, 'date' => self::date($type, $snapshot, $extra), 'sort' => (int) (\is_numeric($snapshot['SORT_INDEX'] ?? null) ? $snapshot['SORT_INDEX'] : 0)];
        }
        if ($type === ChecklistHandler::TYPE || $type === FileHandler::TYPE) {
            // одинаковые пункты (задача + родитель + название) — по порядку; одинаковые файлы взаимозаменяемы
            $groups = [];
            foreach ($pending as $guid => $item) {
                $groups[self::key($type, $item['fields'])][] = ['guid' => $guid, 'sort' => (int) (\is_numeric($item['fields']['SORT_INDEX'] ?? null) ? $item['fields']['SORT_INDEX'] : 0)];
            }
            foreach ($groups as $key => $items) {
                usort($items, static fn(array $a, array $b): int => [$a['sort'], $a['guid']] <=> [$b['sort'], $b['guid']]);
                $locals = $index[$key] ?? [];
                usort($locals, static fn(array $a, array $b): int => [$a['sort'], $a['id']] <=> [$b['sort'], $b['id']]);
                foreach ($items as $i => $item) {
                    $out[$item['guid']] = isset($locals[$i]) ? [$locals[$i]['id']] : [];
                }
            }

            return $out;
        }
        foreach ($pending as $guid => $item) {
            $date = self::date($type, $item['fields'], $item['extra']);
            $ids = [];
            foreach ($index[self::key($type, $item['fields'])] ?? [] as $local) {
                if ($date === null || $local['date'] === null || abs($date - $local['date']) <= self::DATE_WINDOW) {
                    $ids[] = $local['id'];
                }
            }
            $out[$guid] = $ids;
        }

        return $out;
    }

    /** @param array<string, mixed> $fields */
    private static function key(string $type, array $fields): string
    {
        $parts = match ($type) {
            TaskHandler::TYPE => [self::norm($fields['TITLE'] ?? ''), $fields['CREATED_BY'] ?? '', $fields['GROUP_ID'] ?? '', $fields['PARENT_ID'] ?? ''],
            ChecklistHandler::TYPE => [$fields['TASK'] ?? '', $fields['PARENT'] ?? '', self::norm($fields['TITLE'] ?? '')],
            ChatMessageHandler::TYPE => [$fields['TASK'] ?? '', $fields['AUTHOR'] ?? '', hash('sha256', self::norm($fields['MESSAGE'] ?? ''))],
            FileHandler::TYPE => [$fields['SHA256'] ?? '', $fields['SIZE'] ?? ''],
            default => [json_encode($fields)],
        };

        return implode("\x1f", array_map(static fn(mixed $v): string => \is_scalar($v) ? (string) $v : '', $parts));
    }

    /**
     * @param array<string, mixed> $fields
     * @param array<string, mixed> $extra
     */
    private static function date(string $type, array $fields, array $extra): ?int
    {
        $value = match ($type) {
            TaskHandler::TYPE => $extra['CREATED_DATE'] ?? null,
            ChatMessageHandler::TYPE => $fields['DATE'] ?? null,
            default => null,
        };
        $ts = \is_string($value) && $value !== '' ? strtotime($value) : false;

        return $ts === false ? null : $ts;
    }

    private static function norm(mixed $value): string
    {
        $s = \is_scalar($value) ? (string) $value : '';

        return mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $s)));
    }

    /** @param array<string, mixed> $fields */
    private static function title(array $fields): string
    {
        foreach (['TITLE', 'NAME', 'LOGIN', 'MESSAGE'] as $f) {
            if (\is_string($fields[$f] ?? null) && $fields[$f] !== '') {
                return mb_substr($fields[$f], 0, 80);
            }
        }

        return '';
    }

    /**
     * @param array{guid: string, fields: array<string, mixed>, extra: array<string, mixed>} $item
     */
    private function link(string $type, EntityHandler $handler, int $localId, array $item): string
    {
        return $this->node->db->transaction(function () use ($type, $handler, $localId, $item): string {
            $guid = $item['guid'];
            $record = $this->node->registry->findByLocal($type, $localId);
            if ($record === null) {
                $this->node->registry->bind($guid, $type, $localId, $this->node->peerNodeId);
                $mode = 'bound';
            } else {
                $this->node->registry->rekey($record->guid, $guid); // свой GUID стенда 2 — псевдоним (ADR-017)
                $mode = 'rekeyed';
            }
            $local = SyncContext::readOnlyRefs(fn(): ?array => $handler->snapshot($localId)) ?? [];
            $setFields = $handler->setFields();
            $nowMs = $this->node->now() * 1000;
            $patch = [];
            foreach ($item['fields'] as $field => $peerValue) {
                $set = \in_array($field, $setFields, true);
                $mine = $local[$field] ?? null;
                $same = $set ? SetMerge::normalize($peerValue) === SetMerge::normalize($mine) : $peerValue === $mine;
                if ($same) {
                    continue;
                }
                ++$this->divergent;
                if (\count($this->divergences) < 200) {
                    $this->divergences[] = ['guid' => $guid, 'field' => $field, 'primary' => $peerValue, 'local' => $mine];
                }
                if (\in_array($type, [TaskHandler::TYPE, ChecklistHandler::TYPE, ChatMessageHandler::TYPE], true)) {
                    // пользователи, группы, файлы после сопоставления не меняются (ADR-016) — расхождение только в отчёте
                    $this->node->conflicts->record($guid, $type, $field, SqlConflictLog::RULE_INITIAL, new Hlc($nowMs, 0, $this->node->peerNodeId), new Hlc($nowMs, 0, $this->node->nodeId), $mine);
                }
                if ($set) {
                    $keep = array_flip(array_map(static fn(mixed $e): string => (string) json_encode($e), SetMerge::normalize($peerValue)));
                    $patch[$field] = array_values(array_filter(SetMerge::normalize($mine), static fn(mixed $e): bool => isset($keep[(string) json_encode($e)])));
                }
            }
            if ($patch !== [] && !$this->dryRun) {
                SyncContext::applying(fn(): int => $handler instanceof GuidAwareHandler ? $handler->applyExisting($guid, $localId, $patch) : $handler->apply($localId, $patch));
            }
            // базовая версия = текущее значение стенда 2 с нулевой меткой: любая правка стенда 1 новее
            try {
                $after = $handler->snapshot($localId);
            } catch (PendingMatchException) {
                $after = null; // ссылается на нерешённую пару: отпечаток запишет первое изменение после решения
            }
            $zero = new Hlc(0, 0, $this->node->nodeId);
            foreach ($after ?? [] as $field => $value) {
                if (\in_array($field, $setFields, true)) {
                    $value = SetMerge::normalize($value);
                    foreach ($value as $element) {
                        $this->node->sets->save($guid, $field, $element, true, $zero, null);
                    }
                }
                $this->node->state->saveField($guid, $field, new FieldVersion(FieldVersion::hash($value), $zero));
            }
            $this->node->state->save($guid, new SyncState(0, 0, $after === null ? null : ChangeRecorder::fingerprint($after)));

            return $mode;
        });
    }

    /**
     * Все элементы типа со стенда 1 (действие inventory, страницы по GUID)
     *
     * @return list<array{guid: string, fields: array<string, mixed>, extra: array<string, mixed>}>
     */
    private function fetch(string $type): array
    {
        $out = [];
        $after = '';
        do {
            $response = $this->peer->call('inventory', (string) json_encode(['type' => $type, 'after' => $after, 'limit' => self::PAGE]));
            $body = json_decode($response->body, true);
            if ($response->status !== 200 || !\is_array($body) || !\is_array($body['items'] ?? null)) {
                throw new \RuntimeException(sprintf('inventory %s: ответ пира %d %s', $type, $response->status, $response->error ?? ''));
            }
            foreach ($body['items'] as $item) {
                if (\is_array($item) && \is_string($item['guid'] ?? null) && Uuid::isValid($item['guid']) && \is_array($item['fields'] ?? null)) {
                    /** @var array<string, mixed> $fields */
                    $fields = $item['fields'];
                    /** @var array<string, mixed> $extra */
                    $extra = \is_array($item['extra'] ?? null) ? $item['extra'] : [];
                    $out[] = ['guid' => $item['guid'], 'fields' => $fields, 'extra' => $extra];
                }
            }
            $after = \is_string($body['next'] ?? null) ? $body['next'] : '';
        } while ($after !== '');

        return $out;
    }
}
