<?php
/**
 * Copyright (c) Angeo (angeo.dev). All rights reserved.
 * See LICENSE for license details.
 */
declare(strict_types=1);

namespace Angeo\McpCheckout\Test\Unit\Fixture;

/**
 * The part of Magento's select builder that this module uses.
 */
class SqliteSelect
{
    /** @var string */
    private string $sql = '';

    /** @var string[] */
    private array $wheres = [];

    /** @var string */
    private string $tail = '';

    public function __construct(private readonly SqliteConnection $connection)
    {
    }

    /**
     * @param string|array<string, string> $table
     * @param string|string[] $columns
     */
    public function from($table, $columns): self
    {
        $alias = is_array($table) ? (string)array_key_first($table) : '';
        $name = is_array($table) ? (string)reset($table) : $table;
        $selected = is_array($columns)
            ? implode(', ', array_map(static fn (string $column): string => $alias . '.' . $column, $columns))
            : $columns;
        $this->sql = trim(sprintf('SELECT %s FROM %s %s', $selected, $name, $alias));

        return $this;
    }

    /**
     * @param array<string, string> $table
     * @param string $condition
     * @param string[] $columns
     */
    public function joinLeft(array $table, string $condition, array $columns): self
    {
        $this->sql .= sprintf(' LEFT JOIN %s %s ON %s', reset($table), array_key_first($table), $condition);

        return $this;
    }

    /**
     * @param string $condition
     * @param mixed $value
     */
    public function where(string $condition, $value = null): self
    {
        $this->wheres[] = $value === null ? $condition : str_replace('?', $this->connection->quote($value), $condition);

        return $this;
    }

    public function order(string $order): self
    {
        $this->tail .= ' ORDER BY ' . $order;

        return $this;
    }

    public function limit(int $count): self
    {
        $this->tail .= ' LIMIT ' . $count;

        return $this;
    }

    public function toSql(): string
    {
        return $this->sql . ($this->wheres === [] ? '' : ' WHERE ' . implode(' AND ', $this->wheres)) . $this->tail;
    }
}
