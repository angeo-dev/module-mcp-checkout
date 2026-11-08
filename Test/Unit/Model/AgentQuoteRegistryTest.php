<?php
/**
 * Copyright (c) Angeo (angeo.dev). All rights reserved.
 * See LICENSE for license details.
 */
declare(strict_types=1);

namespace Angeo\McpCheckout\Test\Unit\Model;

use Angeo\McpCheckout\Model\AgentQuoteRegistry;
use Angeo\McpCheckout\Test\Unit\Fixture\SqliteConnection;
use Magento\Framework\App\ResourceConnection;
use PHPUnit\Framework\TestCase;

class AgentQuoteRegistryTest extends TestCase
{
    private SqliteConnection $connection;
    private AgentQuoteRegistry $registry;

    protected function setUp(): void
    {
        $this->connection = new SqliteConnection();
        $resource = $this->createMock(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($this->connection);
        $resource->method('getTableName')->willReturnArgument(0);
        $this->registry = new AgentQuoteRegistry($resource);
    }

    private function flag(int $quoteId, int $ageDays): void
    {
        $this->connection->insert('angeo_mcp_agent_quote', [
            'quote_id' => $quoteId,
            'store_id' => 1,
            'created_at' => gmdate('Y-m-d H:i:s', time() - $ageDays * 86400),
        ]);
    }

    private function flagExists(int $quoteId): bool
    {
        return (int)$this->connection->pdo
            ->query('SELECT COUNT(*) FROM angeo_mcp_agent_quote WHERE quote_id = ' . $quoteId)
            ->fetchColumn() === 1;
    }

    /**
     * The bypass closed in 3.0.0: a cart kept alive past the retention period
     * must keep its flag, or every guardrail stops applying to it.
     */
    public function testOldCartThatStillExistsKeepsItsFlag(): void
    {
        $this->connection->pdo->exec('INSERT INTO quote (entity_id) VALUES (5)');
        $this->flag(5, 45);

        $this->registry->pruneOlderThan(30);

        $this->assertTrue($this->flagExists(5));
    }

    public function testOldFlagOfADeletedCartIsRemoved(): void
    {
        $this->flag(6, 45);

        $this->registry->pruneOlderThan(30);

        $this->assertFalse($this->flagExists(6));
    }

    public function testRecentFlagIsKeptEvenWithoutACart(): void
    {
        $this->flag(7, 1);

        $this->registry->pruneOlderThan(30);

        $this->assertTrue($this->flagExists(7));
    }

    public function testDirectReadSeesAnOrderPlacedByAnotherRequest(): void
    {
        $this->connection->pdo->exec('INSERT INTO quote (entity_id, is_active) VALUES (5, 1), (6, 0)');

        $this->assertTrue($this->registry->isQuoteActiveInDatabase(5));
        $this->assertFalse($this->registry->isQuoteActiveInDatabase(6));
        $this->assertFalse($this->registry->isQuoteActiveInDatabase(7));
    }

    public function testGuardedOrderStateFollowsBeginAndEnd(): void
    {
        $this->assertFalse($this->registry->isGuardedOrder(5));

        $this->registry->beginGuardedOrder(5);
        $this->assertTrue($this->registry->isGuardedOrder(5));

        $this->registry->endGuardedOrder(5);
        $this->assertFalse($this->registry->isGuardedOrder(5));
    }
}
