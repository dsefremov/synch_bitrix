<?php

declare(strict_types=1);

namespace Dsefremov\Tasksync\State;

use Dsefremov\Tasksync\Db\Db;

/** Курсоры направления (ARCH.md 3.13.2): out_seq, applied_seq:<узел>, peer_acked_seq:<узел>, restore_epoch */
final class SqlCursorStore
{
    public function __construct(private readonly Db $db) {}

    public function get(string $name, int $default = 0): int
    {
        $row = $this->db->fetchOne('SELECT VALUE FROM b_tasksync_cursor WHERE NAME = ?', [$name]);

        return $row === null ? $default : (int) $row['VALUE'];
    }

    public function set(string $name, int $value): void
    {
        $this->db->transaction(function () use ($name, $value): void {
            if ($this->db->fetchOne('SELECT 1 AS X FROM b_tasksync_cursor WHERE NAME = ?', [$name]) === null) {
                $this->db->execute('INSERT INTO b_tasksync_cursor (NAME, VALUE) VALUES (?, ?)', [$name, $value]);
            } else {
                $this->db->execute('UPDATE b_tasksync_cursor SET VALUE = ? WHERE NAME = ?', [$value, $name]);
            }
        });
    }

    /** @return array<array-key, int> курсоры с именем, начинающимся с $prefix (имя без префикса => значение) */
    public function withPrefix(string $prefix): array
    {
        $out = [];
        foreach ($this->db->fetchAll('SELECT NAME, VALUE FROM b_tasksync_cursor WHERE NAME LIKE ?', [$prefix . '%']) as $row) {
            if (str_starts_with((string) $row['NAME'], $prefix)) {
                $out[substr((string) $row['NAME'], \strlen($prefix))] = (int) $row['VALUE'];
            }
        }

        return $out;
    }

    /** Следующее значение счётчика (вызывать внутри транзакции вызывающего) */
    public function next(string $name): int
    {
        $value = $this->get($name) + 1;
        $this->set($name, $value);

        return $value;
    }

    /** Только вперёд: водяной знак не откатывается */
    public function advance(string $name, int $value): int
    {
        $current = $this->get($name);
        if ($value > $current) {
            $this->set($name, $value);

            return $value;
        }

        return $current;
    }
}
