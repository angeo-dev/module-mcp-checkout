<?php
/**
 * Copyright (c) Angeo (angeo.dev). All rights reserved.
 * See LICENSE for license details.
 */
declare(strict_types=1);

namespace Angeo\McpCheckout\Test\Unit\Model;

use Angeo\McpCheckout\Model\Config;
use Angeo\McpCheckout\Model\OrderRateLimiter;
use Angeo\McpCheckout\Test\Unit\Fixture\SqliteConnection;
use Magento\Framework\App\ResourceConnection;
use PHPUnit\Framework\TestCase;

/**
 * The limiter's real queries on a real SQL engine.
 */
class OrderRateLimiterTest extends TestCase
{
    private SqliteConnection $connection;

    protected function setUp(): void
    {
        $this->connection = new SqliteConnection();
    }

    private function limiter(int $global, int $perIp): OrderRateLimiter
    {
        $resource = $this->createMock(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($this->connection);
        $resource->method('getTableName')->willReturnArgument(0);

        $config = $this->createMock(Config::class);
        $config->method('getOrdersPerHour')->willReturn($global);
        $config->method('getOrdersPerHourPerIp')->willReturn($perIp);

        return new OrderRateLimiter($resource, $config);
    }

    private function countRows(): int
    {
        return (int)$this->connection->pdo->query('SELECT COUNT(*) FROM angeo_mcp_order_log')->fetchColumn();
    }

    public function testGlobalCapAdmitsExactlyTheLimit(): void
    {
        $limiter = $this->limiter(3, 0);
        for ($i = 1; $i <= 3; $i++) {
            $limiter->reserve('10.0.0.' . $i, 1);
        }

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('hourly limit');

        $limiter->reserve('10.0.0.9', 1);
    }

    public function testRefusedReservationLeavesNoRow(): void
    {
        $limiter = $this->limiter(1, 0);
        $limiter->reserve('10.0.0.1', 1);

        try {
            $limiter->reserve('10.0.0.2', 1);
            $this->fail('The second reservation must be refused');
        } catch (\InvalidArgumentException $e) {
            $this->assertSame(1, $this->countRows());
        }
    }

    /**
     * The 1.0.x race: a second request arrives between the first one's insert and
     * its count. Only one is admitted. Test/RedTeam/rate-limit-race.php runs this
     * with real parallel processes on InnoDB.
     */
    public function testOverlappingRequestsCannotBothTakeTheLastSlot(): void
    {
        $limiter = $this->limiter(1, 0);
        $secondRefused = false;

        $this->connection->onInsert = function () use ($limiter, &$secondRefused): void {
            try {
                $limiter->reserve('10.0.0.2', 1);
            } catch (\InvalidArgumentException $e) {
                $secondRefused = true;
            }
        };

        $limiter->reserve('10.0.0.1', 1);

        $this->assertTrue($secondRefused);
        $this->assertSame(1, $this->countRows());
    }

    public function testPerIpCapIsSeparateFromOtherIps(): void
    {
        $limiter = $this->limiter(0, 1);
        $limiter->reserve('10.0.0.1', 1);
        $limiter->reserve('10.0.0.2', 1);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('This connection');

        $limiter->reserve('10.0.0.1', 1);
    }

    public function testLimitsAreCountedPerStore(): void
    {
        $limiter = $this->limiter(1, 0);
        $limiter->reserve('10.0.0.1', 1);
        $limiter->reserve('10.0.0.1', 2);

        $this->assertSame(2, $this->countRows());
    }

    public function testReleasedSlotCanBeUsedAgain(): void
    {
        $limiter = $this->limiter(1, 0);
        $limiter->release($limiter->reserve('10.0.0.1', 1));
        $limiter->reserve('10.0.0.1', 1);

        $this->assertSame(1, $this->countRows());
    }

    public function testConfirmedRowCannotBeReleased(): void
    {
        $limiter = $this->limiter(5, 0);
        $reservation = $limiter->reserve('10.0.0.1', 1);
        $limiter->confirm($reservation, 77, 5);
        $limiter->release($reservation);

        $this->assertSame(1, $this->countRows());
    }

    public function testRowsOlderThanAnHourDoNotCount(): void
    {
        $this->connection->insert('angeo_mcp_order_log', [
            'remote_ip' => '10.0.0.1',
            'store_id' => 1,
            'order_id' => 1,
            'quote_id' => 1,
            'created_at' => gmdate('Y-m-d H:i:s', time() - 3700),
        ]);

        $this->limiter(1, 0)->reserve('10.0.0.1', 1);

        $this->assertSame(2, $this->countRows());
    }

    public function testRetryFindsTheOriginalOrder(): void
    {
        $limiter = $this->limiter(5, 0);
        $limiter->confirm($limiter->reserve('10.0.0.1', 1), 77, 5);

        $this->assertSame(77, $limiter->findOrderIdByQuoteId(5));
    }

    public function testUnconfirmedReservationIsNotAnOrder(): void
    {
        $limiter = $this->limiter(5, 0);
        $limiter->reserve('10.0.0.1', 1);

        $this->assertNull($limiter->findOrderIdByQuoteId(0));
        $this->assertNull($limiter->findOrderIdByQuoteId(5));
    }
}
