<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\Entity\Stub;

use Dsefremov\Tasksync\Db\Db;
use Dsefremov\Tasksync\State\SqlCursorStore;

/**
 * Хранилище образцовой сущности «заметка» (таблица b_tasksync_stub_note). Имитирует сущность портала:
 * после каждой записи вызывает слушателей, как штатное событие Битрикс (OnAfterAdd/Update/Delete).
 * Нужна для тестов ядра и проверки на стендах без задач (#19); в установщик не входит.
 */
final class NoteStore
{
    /** @var list<callable(string, int): void> */
    private array $listeners = [];

    private readonly SqlCursorStore $cursors;

    public function __construct(private readonly Db $db)
    {
        $this->cursors = new SqlCursorStore($db);
    }

    public function ensureTable(): void
    {
        $this->db->execute('CREATE TABLE IF NOT EXISTS b_tasksync_stub_note (ID BIGINT NOT NULL PRIMARY KEY, TITLE VARCHAR(255) NOT NULL, BODY TEXT NULL, TAGS TEXT NULL)');
    }

    /** @param callable(string, int): void $listener ('add'|'update'|'delete', id) */
    public function listen(callable $listener): void
    {
        $this->listeners[] = $listener;
    }

    /** @param list<string> $tags */
    public function add(string $title, string $body = '', array $tags = []): int
    {
        $id = $this->db->transaction(function () use ($title, $body, $tags): int {
            // ID не переиспользуются после удаления (как AUTO_INCREMENT у сущностей портала)
            $row = $this->db->fetchOne('SELECT MAX(ID) AS M FROM b_tasksync_stub_note');
            $id = max((int) ($row['M'] ?? 0), $this->cursors->get('stub_note_last_id')) + 1;
            $this->cursors->set('stub_note_last_id', $id);
            $this->db->execute(
                'INSERT INTO b_tasksync_stub_note (ID, TITLE, BODY, TAGS) VALUES (?, ?, ?, ?)',
                [$id, $title, $body, json_encode($tags, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)],
            );

            return $id;
        });
        $this->fire('add', $id);

        return $id;
    }

    /** @param array{TITLE?: string, BODY?: string, TAGS?: list<string>} $fields */
    public function update(int $id, array $fields): void
    {
        foreach ($fields as $name => $value) {
            $this->db->execute(
                'UPDATE b_tasksync_stub_note SET ' . $name . ' = ? WHERE ID = ?',
                [\is_array($value) ? json_encode($value, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) : $value, $id],
            );
        }
        $this->fire('update', $id);
    }

    public function delete(int $id): void
    {
        $this->db->execute('DELETE FROM b_tasksync_stub_note WHERE ID = ?', [$id]);
        $this->fire('delete', $id);
    }

    /** @return array{ID: int, TITLE: string, BODY: string, TAGS: list<string>}|null */
    public function get(int $id): ?array
    {
        $row = $this->db->fetchOne('SELECT ID, TITLE, BODY, TAGS FROM b_tasksync_stub_note WHERE ID = ?', [$id]);
        if ($row === null) {
            return null;
        }
        $tags = json_decode((string) ($row['TAGS'] ?? '[]'), true);

        return [
            'ID' => (int) $row['ID'],
            'TITLE' => (string) $row['TITLE'],
            'BODY' => (string) ($row['BODY'] ?? ''),
            'TAGS' => \is_array($tags) ? array_values(array_map(strval(...), array_filter($tags, \is_string(...)))) : [],
        ];
    }

    /** @return list<array{ID: int, TITLE: string, BODY: string, TAGS: list<string>}> */
    public function all(): array
    {
        $out = [];
        foreach ($this->db->fetchAll('SELECT ID FROM b_tasksync_stub_note ORDER BY ID') as $row) {
            $note = $this->get((int) $row['ID']);
            if ($note !== null) {
                $out[] = $note;
            }
        }

        return $out;
    }

    private function fire(string $op, int $id): void
    {
        foreach ($this->listeners as $listener) {
            $listener($op, $id);
        }
    }
}
