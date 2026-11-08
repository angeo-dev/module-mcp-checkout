<?php
/**
 * Copyright (c) Angeo (angeo.dev). All rights reserved.
 * See LICENSE for license details.
 */
declare(strict_types=1);

namespace Angeo\McpCheckout\Test\Unit\Fixture;

/**
 * The part of Magento's database adapter that this module uses, on in-memory
 * SQLite. The rate limiter and the registry then run their real queries.
 * onInsert runs right after an insert, which lets a test interleave a second
 * request exactly where two real requests would overlap.
 */
class SqliteConnection
{
    public \PDO $pdo;

    /** @var (callable(): void)|null */
    public $onInsert = null;

    public function __construct()
    {
        $this->pdo = new \PDO('sqlite::memory:');
        $this->pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $this->pdo->exec(
            'CREATE TABLE angeo_mcp_order_log (entity_id INTEGER PRIMARY KEY AUTOINCREMENT, remote_ip TEXT, '
            . 'store_id INTEGER, order_id INTEGER, quote_id INTEGER, created_at TEXT)'
        );
        $this->pdo->exec(
            'CREATE TABLE angeo_mcp_agent_quote (quote_id INTEGER PRIMARY KEY, store_id INTEGER, created_at TEXT)'
        );
        $this->pdo->exec('CREATE TABLE quote (entity_id INTEGER PRIMARY KEY, is_active INTEGER DEFAULT 1)');
    }

    public function select(): SqliteSelect
    {
        return new SqliteSelect($this);
    }

    /**
     * @param array<string, mixed> $bind
     */
    public function insert(string $table, array $bind): int
    {
        $this->pdo->prepare(sprintf(
            'INSERT INTO %s (%s) VALUES (%s)',
            $table,
            implode(', ', array_keys($bind)),
            implode(', ', array_fill(0, count($bind), '?'))
        ))->execute(array_values($bind));

        if ($this->onInsert !== null) {
            $callback = $this->onInsert;
            $this->onInsert = null;
            $lastId = $this->pdo->lastInsertId();
            $callback();

            return (int)$lastId;
        }

        return 1;
    }

    public function lastInsertId(string $table): string
    {
        return (string)$this->pdo->query(sprintf('SELECT MAX(entity_id) FROM %s', $table))->fetchColumn();
    }

    /**
     * @return mixed
     */
    public function fetchOne(SqliteSelect $select)
    {
        return $this->pdo->query($select->toSql())->fetchColumn();
    }

    /**
     * @return array<int, mixed>
     */
    public function fetchCol(SqliteSelect $select): array
    {
        return $this->pdo->query($select->toSql())->fetchAll(\PDO::FETCH_COLUMN);
    }

    /**
     * @param array<string, mixed> $bind
     * @param array<string, mixed> $where
     */
    public function update(string $table, array $bind, array $where): void
    {
        $set = [];
        foreach ($bind as $column => $value) {
            $set[] = $column . ' = ' . $this->quote($value);
        }
        $this->pdo->exec(sprintf('UPDATE %s SET %s WHERE %s', $table, implode(', ', $set), $this->conditions($where)));
    }

    /**
     * @param array<string, mixed> $where
     */
    public function delete(string $table, array $where): void
    {
        $this->pdo->exec(sprintf('DELETE FROM %s WHERE %s', $table, $this->conditions($where)));
    }

    /**
     * @param mixed $value
     */
    public function quote($value): string
    {
        if (is_array($value)) {
            return implode(', ', array_map([$this, 'quote'], $value));
        }

        return is_int($value) ? (string)$value : (string)$this->pdo->quote((string)$value);
    }

    /**
     * @param array<string, mixed> $where
     */
    private function conditions(array $where): string
    {
        $parts = [];
        foreach ($where as $condition => $value) {
            $parts[] = str_replace('?', $this->quote($value), $condition);
        }

        return implode(' AND ', $parts);
    }
}
