<?php
/**
 * Copyright (c) Angeo (angeo.dev). All rights reserved.
 * See LICENSE for license details.
 */
declare(strict_types=1);

namespace Angeo\McpCheckout\Model;

use Magento\Framework\App\ResourceConnection;

/**
 * Records which quotes were created by an AI agent through the MCP tools.
 *
 * WHY THIS EXISTS (1.1.0): the masked cart_id handed to an agent is also a valid
 * credential for Magento's own anonymous guest-cart REST endpoints
 * (POST /V1/guest-carts/{id}/items, PUT /V1/guest-carts/{id}/order, ...). Before
 * 1.1.0 every guardrail lived in the MCP tool layer, so anything holding a
 * cart_id could sidestep all of them with one plain HTTP call.
 *
 * Flagging the quote at create_cart lets the guardrail plugin recognise an agent
 * cart at the CartManagementInterface::placeOrder() choke point, whichever entry point
 * reached it, and apply the same limits there.
 */
class AgentQuoteRegistry
{
    public const TABLE = 'angeo_mcp_agent_quote';

    /** @var array<int, bool> Per-request memo; placeOrder is called once but plugins may stack. */
    private array $memo = [];

    /** @var array<int, bool> Quotes that are inside the guardrail plugin in this request. */
    private array $guardedOrders = [];

    public function __construct(
        private readonly ResourceConnection $resource
    ) {
    }

    public function mark(int $quoteId, int $storeId): void
    {
        if ($quoteId <= 0) {
            return;
        }

        $connection = $this->resource->getConnection();
        $connection->insertOnDuplicate(
            $this->resource->getTableName(self::TABLE),
            [
                'quote_id' => $quoteId,
                'store_id' => $storeId,
                'created_at' => gmdate('Y-m-d H:i:s'),
            ],
            ['store_id']
        );

        $this->memo[$quoteId] = true;
    }

    public function isAgentQuote(int $quoteId): bool
    {
        if ($quoteId <= 0) {
            return false;
        }
        if (isset($this->memo[$quoteId])) {
            return $this->memo[$quoteId];
        }

        $connection = $this->resource->getConnection();
        $found = (int)$connection->fetchOne(
            $connection->select()
                ->from($this->resource->getTableName(self::TABLE), 'COUNT(*)')
                ->where('quote_id = ?', $quoteId)
        );

        return $this->memo[$quoteId] = $found > 0;
    }

    /**
     * Housekeeping for the cleanup cron. Removes a flag only when its quote no
     * longer exists.
     *
     * SECURITY (3.0.0). Until 2.1.3 this deleted by age alone. Magento expires
     * quotes by updated_at, so anyone holding a cart_id could keep a cart alive
     * past the retention period by touching it. Once the flag was gone the cart
     * no longer counted as an agent cart and every guardrail stopped applying.
     */
    public function pruneOlderThan(int $days): void
    {
        $connection = $this->resource->getConnection();
        $table = $this->resource->getTableName(self::TABLE);

        $quoteIds = $connection->fetchCol(
            $connection->select()
                ->from(['flag' => $table], ['quote_id'])
                ->joinLeft(
                    ['quote' => $this->resource->getTableName('quote')],
                    'flag.quote_id = quote.entity_id',
                    []
                )
                ->where('flag.created_at < ?', gmdate('Y-m-d H:i:s', time() - $days * 86400))
                ->where('quote.entity_id IS NULL')
        );

        foreach (array_chunk($quoteIds, 1000) as $chunk) {
            $connection->delete($table, ['quote_id IN (?)' => $chunk]);
        }
    }

    /**
     * Reads is_active directly. The quote repository caches per request, so an
     * order placed by another request after this one loaded the cart is not
     * visible through it.
     */
    public function isQuoteActiveInDatabase(int $quoteId): bool
    {
        $connection = $this->resource->getConnection();

        return (int)$connection->fetchOne(
            $connection->select()
                ->from($this->resource->getTableName('quote'), 'is_active')
                ->where('entity_id = ?', $quoteId)
        ) === 1;
    }

    /**
     * Marks that this request entered through CartManagementInterface::placeOrder()
     * and passed the guardrail plugin. Per-request state only.
     */
    public function beginGuardedOrder(int $quoteId): void
    {
        $this->guardedOrders[$quoteId] = true;
    }

    public function endGuardedOrder(int $quoteId): void
    {
        unset($this->guardedOrders[$quoteId]);
    }

    public function isGuardedOrder(int $quoteId): bool
    {
        return isset($this->guardedOrders[$quoteId]);
    }
}
