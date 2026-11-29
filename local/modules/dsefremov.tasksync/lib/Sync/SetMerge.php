<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Sync;

use Dsefremov\Tasksync\Clock\Hlc;
use Dsefremov\Tasksync\Conflict\SqlConflictLog;
use Dsefremov\Tasksync\Guid\Uuid;
use Dsefremov\Tasksync\State\SqlSetStore;

/**
 * Поля-множества (ARCH.md 3.3, ADR-015): соисполнители, наблюдатели, теги сливаются по операциям
 * «добавить» и «убрать», а не LWW всего списка. У каждого элемента своя метка HLC; убранный элемент
 * хранится как надгробие (PRESENT=0), чтобы параллельное «добавить» другого элемента его не вернуло.
 *
 * В конверте значение поля-множества — список состояний элементов `[{e, p, hlc}]`; обработчик сущности
 * видит обычный список. Простой список (стенд старой версии) читается как «все эти элементы есть»
 * с меткой поля.
 */
final class SetMerge
{
    /**
     * Отметить локальные «добавить»/«убрать» по разнице снимка и сохранённых элементов.
     *
     * @param list<mixed> $current
     */
    public static function stamp(Node $node, string $guid, string $field, array $current): void
    {
        $known = $node->sets->elements($guid, $field);
        $seen = [];
        $hlc = null;
        foreach ($current as $element) {
            $hash = SqlSetStore::hash($element);
            $seen[$hash] = true;
            if (!isset($known[$hash]) || !$known[$hash]['p']) {
                $node->sets->save($guid, $field, $element, true, $hlc ??= $node->clock->now(), $known[$hash]['base'] ?? null);
            }
        }
        foreach ($known as $hash => $state) {
            // ссылка на сущность, которой здесь ещё нет (файл больше лимита, не доехал): локальный снимок её
            // показать не может — это не «убрать», элемент сохраняется (иначе открепили бы файл у пира)
            if ($state['p'] && !isset($seen[$hash]) && !self::unresolved($node, $state['e'])) {
                $node->sets->save($guid, $field, $state['e'], false, $hlc ??= $node->clock->now(), $state['base']);
            }
        }
    }

    private static function unresolved(Node $node, mixed $element): bool
    {
        return \is_string($element) && Uuid::isValid($element) && $node->registry->findByGuid($element) === null;
    }

    /**
     * Состояния элементов для конверта (сортировка по хешу — стабильный op_key)
     *
     * @return list<array{e: mixed, p: bool, hlc: string}>
     */
    public static function states(Node $node, string $guid, string $field): array
    {
        $out = [];
        foreach ($node->sets->elements($guid, $field) as $state) {
            $out[] = ['e' => $state['e'], 'p' => $state['p'], 'hlc' => (string) $state['hlc']];
        }

        return $out;
    }

    /**
     * Слить входящие состояния с локальными. Возвращает итоговый список элементов.
     * Параллельные противоположные операции над одним элементом (правка этого стенда ещё не доставлена) —
     * в журнал конфликтов с правилом set_element; побеждает больший HLC (ничья — primary_node).
     *
     * @param list<mixed>|null $local текущий локальный список (null — сущности нет)
     *
     * @return list<mixed>
     */
    public static function merge(Node $node, string $guid, string $entityType, string $field, mixed $incoming, Hlc $fieldHlc, ?array $local, bool $unsentLocal, int &$conflicts): array
    {
        $known = $node->sets->elements($guid, $field);
        foreach (self::parse($incoming, $fieldHlc, $known) as $hash => $remote) {
            $mine = $known[$hash] ?? null;
            // параллельно: своя правка элемента ещё не доставлена, а пир менял его после известного нам состояния
            $concurrent = $mine !== null && $mine['p'] !== $remote['p'] && $unsentLocal && $mine['hlc']->node === $node->nodeId
                && ($mine['base'] === null || $remote['hlc']->compare($mine['base']) > 0);
            if ($mine !== null && !$node->resolver->remoteWins($mine['hlc'], $remote['hlc'])) {
                if ($concurrent) {
                    $node->conflicts->record($guid, $entityType, $field, SqlConflictLog::RULE_SET_ELEMENT, $mine['hlc'], $remote['hlc'], ['e' => $remote['e'], 'p' => $remote['p']]);
                    ++$conflicts;
                }
                continue;
            }
            if ($concurrent) {
                $node->conflicts->record($guid, $entityType, $field, SqlConflictLog::RULE_SET_ELEMENT, $remote['hlc'], $mine['hlc'], ['e' => $mine['e'], 'p' => $mine['p']]);
                ++$conflicts;
            }
            $node->sets->save($guid, $field, $remote['e'], $remote['p'], $remote['hlc'], $remote['hlc']);
            $known[$hash] = $remote;
        }
        // локальные элементы, которых нет в реестре множеств (сущность до включения слияния), сохраняются
        foreach ($local ?? [] as $element) {
            $hash = SqlSetStore::hash($element);
            if (!isset($known[$hash])) {
                $known[$hash] = ['e' => $element, 'p' => true, 'hlc' => $fieldHlc, 'base' => null];
            }
        }
        $out = [];
        foreach ($known as $state) {
            if ($state['p']) {
                $out[] = $state['e'];
            }
        }

        return self::normalize($out);
    }

    /**
     * Канонический порядок элементов множества (для сравнения и хешей)
     *
     * @return list<mixed>
     */
    public static function normalize(mixed $list): array
    {
        if (!\is_array($list)) {
            return [];
        }
        $out = array_values($list);
        usort($out, static fn(mixed $a, mixed $b): int => strcmp(SqlSetStore::hash($a), SqlSetStore::hash($b)));

        return $out;
    }

    /**
     * @param array<string, array{e: mixed, p: bool, hlc: Hlc, base: ?Hlc}> $known
     *
     * @return array<string, array{e: mixed, p: bool, hlc: Hlc, base: ?Hlc}>
     */
    private static function parse(mixed $incoming, Hlc $fieldHlc, array $known): array
    {
        if (!\is_array($incoming) || $incoming === []) {
            return []; // пустой список состояний — у отправителя элементов нет: ничего не меняет
        }
        $out = [];
        $isStates = array_is_list($incoming) && \is_array($incoming[0]) && \array_key_exists('p', $incoming[0]) && \array_key_exists('hlc', $incoming[0]);
        if ($isStates) {
            foreach ($incoming as $s) {
                if (!\is_array($s) || !\array_key_exists('e', $s) || !\is_bool($s['p'] ?? null) || !\is_string($s['hlc'] ?? null)) {
                    continue;
                }
                $out[SqlSetStore::hash($s['e'])] = ['e' => $s['e'], 'p' => $s['p'], 'hlc' => Hlc::parse($s['hlc']), 'base' => null];
            }

            return $out;
        }
        // простой список: всё перечисленное есть; известные элементы, которых нет в списке, убраны (с меткой поля)
        foreach ($incoming as $element) {
            $out[SqlSetStore::hash($element)] = ['e' => $element, 'p' => true, 'hlc' => $fieldHlc, 'base' => null];
        }
        foreach ($known as $hash => $state) {
            if (!isset($out[$hash])) {
                $out[$hash] = ['e' => $state['e'], 'p' => false, 'hlc' => $fieldHlc, 'base' => null];
            }
        }

        return $out;
    }
}
