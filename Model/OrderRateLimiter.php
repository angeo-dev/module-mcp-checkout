<?php
/**
 * Copyright (c) Angeo (angeo.dev). All rights reserved.
 * See LICENSE for license details.
 */
declare(strict_types=1);

namespace Angeo\McpCheckout\Model;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\AlreadyExistsException;

/**
 * Database-backed rate limiter for agent-placed orders.
 *
 * DESIGN NOTE (important): Claude and other cloud MCP clients connect from a
 * small pool of provider egress IPs, NOT from end-user devices. A strict
 * per-IP cap would therefore throttle *all* users of a public demo behind one
 * bucket. So:
 *   - the GLOBAL orders/hour cap is the primary safety valve;
 *   - the per-IP cap is a secondary abuse brake, defaulted loosely and meant
 *     mainly for direct (non-cloud) callers hitting the endpoint.
 * Tune both in admin per deployment.
 *
 * A plain table (not the cache backend) keeps counting transaction-safe on
 * shared hosting (open_basedir-safe) and doubles as an audit trail plus the
 * cleanup cron source.
 *
 * IDEMPOTENCY: the table also serves as the idempotency store for place_order.
 * A row is claimed by quote_id BEFORE the order is created; the unique key on
 * quote_id means a concurrent or repeated place_order for the same cart cannot
 * insert a second row, and therefore cannot create a second order. See
 * claimQuote()/finalizeOrder()/findOrderIdByQuoteId().
 */
class OrderRateLimiter
{
    public const TABLE = 'angeo_mcp_order_log';

    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly Config $config
    ) {
    }

    /**
     * @throws \InvalidArgumentException When a configured limit is hit.
     *
     * Counts every row in the last hour, including in-flight idempotency claims
     * (order_id NULL). That is intentional: a claim is an order attempt and
     * should count toward the cap. Orphaned claims are pruned by the cleanup
     * cron, so any transient over-count is short-lived.
     */
    public function assertAllowed(string $remoteIp, ?int $storeId = null): void
    {
        $connection = $this->resource->getConnection();
        $table = $this->resource->getTableName(self::TABLE);
        $oneHourAgo = gmdate('Y-m-d H:i:s', time() - 3600);

        $globalLimit = $this->config->getOrdersPerHour($storeId);
        if ($globalLimit > 0) {
            $globalCount = (int)$connection->fetchOne(
                $connection->select()
                    ->from($table, 'COUNT(*)')
                    ->where('created_at >= ?', $oneHourAgo)
            );
            if ($globalCount >= $globalLimit) {
                throw new \InvalidArgumentException(
                    'The store has reached its hourly limit for agent-placed orders. Please try again later.'
                );
            }
        }

        $ipLimit = $this->config->getOrdersPerHourPerIp($storeId);
        if ($ipLimit > 0) {
            $ipCount = (int)$connection->fetchOne(
                $connection->select()
                    ->from($table, 'COUNT(*)')
                    ->where('created_at >= ?', $oneHourAgo)
                    ->where('remote_ip = ?', substr($remoteIp, 0, 45))
            );
            if ($ipCount >= $ipLimit) {
                throw new \InvalidArgumentException(
                    'This connection has reached its hourly order limit. Please try again later.'
                );
            }
        }
    }

    /**
     * Idempotency guard, phase 1 (before the order is placed).
     *
     * Atomically claims this quote by inserting an order-log row with a null
     * order_id. Returns true if the claim succeeded (this call owns the order
     * placement). Returns false if the quote was already claimed — i.e. a
     * previous or concurrent place_order already ran for this cart — in which
     * case the caller must NOT place a second order and should instead resolve
     * the existing order via findOrderIdByQuoteId().
     *
     * The unique key on quote_id makes this race-safe: two parallel retries
     * both attempt the insert, exactly one wins, the other gets a duplicate
     * and returns false.
     */
    public function claimQuote(string $remoteIp, int $quoteId): bool
    {
        try {
            $this->resource->getConnection()->insert(
                $this->resource->getTableName(self::TABLE),
                [
                    'remote_ip' => substr($remoteIp, 0, 45),
                    'order_id' => null,
                    'quote_id' => $quoteId,
                    'created_at' => gmdate('Y-m-d H:i:s'),
                ]
            );

            return true;
        } catch (AlreadyExistsException $e) {
            return false;
        } catch (\Exception $e) {
            // Zend/PDO duplicate-key errors surface as a generic exception on
            // some platforms; treat SQLSTATE 23000 as "already claimed" too.
            if (str_contains($e->getMessage(), 'Duplicate entry')
                || str_contains($e->getMessage(), 'SQLSTATE[23000]')
            ) {
                return false;
            }

            throw $e;
        }
    }

    /**
     * Idempotency guard, phase 2 (after the order is placed): attach the real
     * order_id to the row claimed in phase 1.
     */
    public function finalizeOrder(int $quoteId, int $orderId): void
    {
        $this->resource->getConnection()->update(
            $this->resource->getTableName(self::TABLE),
            ['order_id' => $orderId],
            ['quote_id = ?' => $quoteId]
        );
    }

    /**
     * Releases a claim made in phase 1 when order placement failed, so a later
     * legitimate retry of the same cart is not permanently blocked. Only rows
     * that never received an order_id are removed.
     */
    public function releaseClaim(int $quoteId): void
    {
        $this->resource->getConnection()->delete(
            $this->resource->getTableName(self::TABLE),
            ['quote_id = ?' => $quoteId, 'order_id IS NULL']
        );
    }

    /**
     * Returns the order_id previously recorded for this quote, or null if the
     * quote was never successfully turned into an order. Used to make
     * place_order idempotent: a retry returns the original order instead of
     * creating a new one.
     */
    public function findOrderIdByQuoteId(int $quoteId): ?int
    {
        $connection = $this->resource->getConnection();
        $orderId = $connection->fetchOne(
            $connection->select()
                ->from($this->resource->getTableName(self::TABLE), 'order_id')
                ->where('quote_id = ?', $quoteId)
                ->where('order_id IS NOT NULL')
                ->limit(1)
        );

        return $orderId !== false && $orderId !== null ? (int)$orderId : null;
    }
}
