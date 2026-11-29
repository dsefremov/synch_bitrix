<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Entity\Checklist;

use Dsefremov\Tasksync\Entity\EntityHandler;
use Dsefremov\Tasksync\Entity\OwnerDeletedException;
use Dsefremov\Tasksync\Entity\RefResolver;
use Dsefremov\Tasksync\Entity\Task\TaskHandler;
use Dsefremov\Tasksync\State\SqlOwnerStore;

/**
 * Пункты чек-листов (#23, ADR-001). Снимок — задача и родитель по GUID, название, отметка, важность,
 * порядок. Задача и родитель — зависимости. Владелец пункта (задача) — в SqlOwnerStore для сверки удалений.
 * Перенос пункта в другой чек-лист (смена родителя) в v1 не применяется: получатель оставляет прежнего
 * родителя и пишет сигнал checklist_parent_changed (README «Ограничения v1»), молча не расходится.
 */
final class ChecklistHandler implements EntityHandler
{
    public const TYPE = 'checklist_item';
    public const SIGNAL_PARENT_CHANGED = 'checklist_parent_changed';

    /**
     * @param (\Closure(string, string): void)|null $onParentChanged (ключ расхождения, сообщение) → сигнал один раз
     */
    public function __construct(
        private readonly ChecklistGateway $items,
        private readonly RefResolver $refs,
        private readonly SqlOwnerStore $owners,
        private readonly ?\Closure $onParentChanged = null,
    ) {}

    /** GUID родительского пункта (null — корень чек-листа) */
    public function parentGuid(int $localId): ?string
    {
        $item = $this->items->get($localId);

        return $item !== null && $item['PARENT_ID'] > 0 ? $this->refs->guidOf(self::TYPE, $item['PARENT_ID']) : null;
    }

    /** Сообщить о смене родителя, которую v1 не переносит */
    public function reportParentChange(int $localId, ?string $was, ?string $now, string $where): void
    {
        if ($this->onParentChanged === null) {
            return;
        }
        $item = $this->items->get($localId);
        ($this->onParentChanged)($localId . '|' . ($now ?? 'root') . '|' . $where, sprintf(
            'пункт чек-листа #%d «%s» (задача #%d): %s сменился родитель (%s → %s); перенос пунктов между чек-листами в v1 не синхронизируется — стенды расходятся в структуре, перенесите пункт вручную на втором стенде (README «Ограничения v1»)',
            $localId,
            $item['TITLE'] ?? '?',
            $item['TASK_ID'] ?? 0,
            $where,
            $was ?? 'корень',
            $now ?? 'корень',
        ));
    }

    public function type(): string
    {
        return self::TYPE;
    }

    public function schemaVersion(): int
    {
        return 1;
    }

    public function supportedSchemaVersions(): array
    {
        return [1];
    }

    public function snapshot(int $localId): ?array
    {
        $item = $this->items->get($localId);
        if ($item === null) {
            return null;
        }
        $task = $this->refs->guidOf(TaskHandler::TYPE, $item['TASK_ID']);
        if ($task === null) {
            return null; // задача не синхронизируется
        }
        $this->owners->set(self::TYPE, $localId, $item['TASK_ID']);

        return [
            'TASK' => $task,
            'PARENT' => $item['PARENT_ID'] > 0 ? $this->refs->guidOf(self::TYPE, $item['PARENT_ID']) : null,
            'TITLE' => $item['TITLE'],
            'IS_COMPLETE' => $item['IS_COMPLETE'],
            'IS_IMPORTANT' => $item['IS_IMPORTANT'],
            'SORT_INDEX' => $item['SORT_INDEX'],
        ];
    }

    public function upgrade(int $fromVersion, array $fields): array
    {
        return $fields;
    }

    public function apply(?int $localId, array $fields): int
    {
        $data = [];
        foreach (['TITLE' => 'string', 'IS_COMPLETE' => 'bool', 'IS_IMPORTANT' => 'bool', 'SORT_INDEX' => 'int'] as $f => $type) {
            if (\array_key_exists($f, $fields)) {
                $data[$f] = match ($type) {
                    'string' => \is_string($fields[$f]) ? $fields[$f] : '',
                    'bool' => $fields[$f] === true,
                    default => \is_int($fields[$f]) ? $fields[$f] : 0,
                };
            }
        }
        if ($localId !== null && $this->items->get($localId) !== null) {
            if (\array_key_exists('PARENT', $fields)) {
                $incoming = \is_string($fields['PARENT']) ? $fields['PARENT'] : null;
                $current = $this->parentGuid($localId);
                if ($incoming !== $current) {
                    $this->reportParentChange($localId, $current, $incoming, 'на втором стенде');
                }
            }
            if ($data !== []) {
                $this->items->update($localId, $data);
            }

            return $localId;
        }
        $taskId = \is_string($fields['TASK'] ?? null) ? $this->refs->localIdOf($fields['TASK']) : null;
        if ($taskId === null) {
            throw new OwnerDeletedException('пункт чек-листа: задача удалена');
        }
        $parentId = \is_string($fields['PARENT'] ?? null) ? $this->refs->localIdOf($fields['PARENT']) : 0;
        if ($parentId === null) {
            throw new OwnerDeletedException('пункт чек-листа: родительский пункт удалён');
        }
        $id = $this->items->add($taskId, $parentId, [
            'TITLE' => \is_string($data['TITLE'] ?? null) ? $data['TITLE'] : '',
            'IS_COMPLETE' => ($data['IS_COMPLETE'] ?? false) === true,
            'IS_IMPORTANT' => ($data['IS_IMPORTANT'] ?? false) === true,
            'SORT_INDEX' => \is_int($data['SORT_INDEX'] ?? null) ? $data['SORT_INDEX'] : 0,
        ]);
        $this->owners->set(self::TYPE, $id, $taskId);

        return $id;
    }

    public function setFields(): array
    {
        return [];
    }

    public function delete(int $localId): void
    {
        if ($this->items->get($localId) !== null) {
            $this->items->delete($localId);
        }
        $this->owners->remove(self::TYPE, $localId);
    }

    public function restore(int $localId): bool
    {
        return false; // у пунктов нет корзины: возвращаются вместе с задачей
    }

    public function dependencies(array $fields): array
    {
        $deps = [];
        foreach (['TASK', 'PARENT'] as $f) {
            if (\is_string($fields[$f] ?? null)) {
                $deps[] = $fields[$f];
            }
        }

        return $deps;
    }
}
