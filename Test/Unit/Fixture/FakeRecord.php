<?php
/**
 * Copyright (c) Angeo (angeo.dev). All rights reserved.
 * See LICENSE for license details.
 */
declare(strict_types=1);

namespace Angeo\McpCheckout\Test\Unit\Fixture;

/**
 * Answers getFooBar() from the key foo_bar. Stands in for quote items,
 * addresses and payments.
 */
class FakeRecord
{
    /**
     * @param array<string, mixed> $data
     */
    public function __construct(private readonly array $data)
    {
    }

    /**
     * @param string $name
     * @param array<int, mixed> $arguments
     * @return mixed
     */
    public function __call(string $name, array $arguments)
    {
        $key = strtolower((string)preg_replace('/(?<!^)[A-Z]/', '_$0', substr($name, 3)));

        return $this->data[$key] ?? null;
    }
}
