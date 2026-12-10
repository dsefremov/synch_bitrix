<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Entity\Stub;

use Dsefremov\Tasksync\Entity\EntityHandler;

/**
 * Образцовый обработчик-заглушка (#19): тип `stub_note`, схема v2 (поле BODY), принимает и v1 (поле TEXT).
 * Включается опцией модуля enable_stub_handler; задачи и чат подключаются так же (docs/handlers.md).
 */
final class NoteHandler implements EntityHandler
{
    public const TYPE = 'stub_note';

    public function __construct(private readonly NoteStore $store) {}

    public function type(): string
    {
        return self::TYPE;
    }

    public function schemaVersion(): int
    {
        return 2;
    }

    public function supportedSchemaVersions(): array
    {
        return [1, 2];
    }

    public function snapshot(int $localId): ?array
    {
        $note = $this->store->get($localId);
        if ($note === null) {
            return null;
        }
        $tags = $note['TAGS'];
        sort($tags);

        return ['TITLE' => $note['TITLE'], 'BODY' => $note['BODY'], 'TAGS' => $tags];
    }

    public function upgrade(int $fromVersion, array $fields): array
    {
        if ($fromVersion === 1 && \array_key_exists('TEXT', $fields)) {
            $fields['BODY'] = $fields['TEXT'];
            unset($fields['TEXT']);
        }

        return $fields;
    }

    public function apply(?int $localId, array $fields): int
    {
        $clean = [];
        if (isset($fields['TITLE']) && \is_string($fields['TITLE'])) {
            $clean['TITLE'] = $fields['TITLE'];
        }
        if (isset($fields['BODY']) && \is_string($fields['BODY'])) {
            $clean['BODY'] = $fields['BODY'];
        }
        if (isset($fields['TAGS']) && \is_array($fields['TAGS'])) {
            $clean['TAGS'] = array_values(array_map(strval(...), array_filter($fields['TAGS'], \is_string(...))));
        }
        if ($localId === null || $this->store->get($localId) === null) {
            return $this->store->add($clean['TITLE'] ?? '', $clean['BODY'] ?? '', $clean['TAGS'] ?? []);
        }
        if ($clean !== []) {
            $this->store->update($localId, $clean);
        }

        return $localId;
    }

    public function delete(int $localId): void
    {
        if ($this->store->get($localId) !== null) {
            $this->store->delete($localId);
        }
    }

    public function setFields(): array
    {
        return ['TAGS'];
    }

    public function restore(int $localId): bool
    {
        return $this->store->restore($localId);
    }

    public function dependencies(array $fields): array
    {
        return [];
    }
}
