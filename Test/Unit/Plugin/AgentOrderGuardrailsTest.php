<?php
/**
 * Copyright (c) Angeo (angeo.dev). All rights reserved.
 * See LICENSE for license details.
 */
declare(strict_types=1);

namespace Angeo\McpCheckout\Test\Unit\Plugin;

use Angeo\McpCheckout\Model\AgentQuoteRegistry;
use Angeo\McpCheckout\Model\GuardrailValidator;
use Angeo\McpCheckout\Model\OrderConfirmation;
use Angeo\McpCheckout\Model\OrderRateLimiter;
use Angeo\McpCheckout\Plugin\AgentOrderGuardrails;
use Angeo\McpCheckout\Test\Unit\Fixture\FakeQuote;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\HTTP\PhpEnvironment\RemoteAddress;
use Magento\Quote\Api\CartManagementInterface;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class AgentOrderGuardrailsTest extends TestCase
{
    /** @var AgentQuoteRegistry&MockObject */
    private $registry;

    /** @var GuardrailValidator&MockObject */
    private $validator;

    /** @var OrderRateLimiter&MockObject */
    private $limiter;

    /** @var CartRepositoryInterface&MockObject */
    private $carts;

    private OrderConfirmation $confirmation;

    private bool $orderPlaced = false;

    protected function setUp(): void
    {
        $this->registry = $this->createMock(AgentQuoteRegistry::class);
        $this->validator = $this->createMock(GuardrailValidator::class);
        $this->limiter = $this->createMock(OrderRateLimiter::class);
        $this->carts = $this->createMock(CartRepositoryInterface::class);
        $this->confirmation = new OrderConfirmation();
        $this->carts->method('get')->willReturn(new FakeQuote(5, 42.5, 42.5));
    }

    private function plugin(): AgentOrderGuardrails
    {
        $remote = $this->createMock(RemoteAddress::class);
        $remote->method('getRemoteAddress')->willReturn('10.0.0.1');

        return new AgentOrderGuardrails(
            $this->registry,
            $this->validator,
            $this->limiter,
            $this->carts,
            $this->createMock(OrderRepositoryInterface::class),
            $remote,
            $this->createMock(LoggerInterface::class),
            $this->confirmation
        );
    }

    /**
     * @return int|string
     */
    private function place()
    {
        return $this->plugin()->aroundPlaceOrder(
            $this->createMock(CartManagementInterface::class),
            function (): int {
                $this->orderPlaced = true;

                return 77;
            },
            5
        );
    }

    private function assertRefusedWithoutAnOrder(): void
    {
        try {
            $this->place();
            $this->fail('The order must be refused');
        } catch (LocalizedException $e) {
            $this->assertFalse($this->orderPlaced);
        }
    }

    public function testNonAgentCartIsNotTouched(): void
    {
        $this->registry->method('isAgentQuote')->willReturn(false);
        $this->validator->expects($this->never())->method('validate');
        $this->limiter->expects($this->never())->method('reserve');

        $this->assertSame(77, $this->place());
    }

    /**
     * What the anonymous guest-cart REST route reaches: no MCP tool ran.
     */
    public function testBreachedCapRefusesTheOrderAndTakesNoSlot(): void
    {
        $this->registry->method('isAgentQuote')->willReturn(true);
        $this->validator->method('validate')->willThrowException(new \InvalidArgumentException('over the cap'));
        $this->limiter->expects($this->never())->method('reserve');

        $this->assertRefusedWithoutAnOrder();
    }

    public function testExhaustedRateLimitRefusesTheOrder(): void
    {
        $this->registry->method('isAgentQuote')->willReturn(true);
        $this->limiter->method('reserve')->willThrowException(new \InvalidArgumentException('hourly limit'));

        $this->assertRefusedWithoutAnOrder();
    }

    public function testCartThatCannotBeLoadedFailsClosed(): void
    {
        $this->registry->method('isAgentQuote')->willReturn(true);
        $carts = $this->createMock(CartRepositoryInterface::class);
        $carts->method('get')->willThrowException(new \RuntimeException('database is down'));
        $this->carts = $carts;

        $this->assertRefusedWithoutAnOrder();
    }

    public function testTotalChangedAfterConfirmationRefusesTheOrder(): void
    {
        $this->registry->method('isAgentQuote')->willReturn(true);
        $this->confirmation->expect(5, ['cents' => 4000, 'currency' => 'EUR']);
        $this->limiter->expects($this->never())->method('reserve');

        $this->assertRefusedWithoutAnOrder();
    }

    public function testMatchingTotalPlacesTheOrderAndConfirmsTheSlot(): void
    {
        $this->registry->method('isAgentQuote')->willReturn(true);
        $this->confirmation->expect(5, ['cents' => 4250, 'currency' => 'EUR']);
        $this->limiter->method('reserve')->willReturn(9);
        $this->limiter->expects($this->once())->method('confirm')->with(9, 77, 5);

        $this->assertSame(77, $this->place());
    }

    public function testFailedOrderGivesTheSlotBack(): void
    {
        $this->registry->method('isAgentQuote')->willReturn(true);
        $this->limiter->method('reserve')->willReturn(9);
        $this->limiter->expects($this->once())->method('release')->with(9);
        $this->registry->expects($this->once())->method('endGuardedOrder')->with(5);

        $this->expectException(\RuntimeException::class);

        $this->plugin()->aroundPlaceOrder(
            $this->createMock(CartManagementInterface::class),
            static function (): void {
                throw new \RuntimeException('payment failed');
            },
            5
        );
    }

    public function testOrderStepRunsInsideTheGuardedState(): void
    {
        $this->registry->method('isAgentQuote')->willReturn(true);
        $this->limiter->method('reserve')->willReturn(9);
        $this->registry->expects($this->once())->method('beginGuardedOrder')->with(5);
        $this->registry->expects($this->once())->method('endGuardedOrder')->with(5);

        $this->place();
    }
}
