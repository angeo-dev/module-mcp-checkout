<?php
/**
 * Copyright (c) Angeo (angeo.dev). All rights reserved.
 * See LICENSE for license details.
 */
declare(strict_types=1);

namespace Angeo\McpCheckout\Test\Unit\Model\Tool;

use Angeo\McpCheckout\Model\AgentQuoteRegistry;
use Angeo\McpCheckout\Model\CartResolver;
use Angeo\McpCheckout\Model\Config;
use Angeo\McpCheckout\Model\GuardrailValidator;
use Angeo\McpCheckout\Model\OrderConfirmation;
use Angeo\McpCheckout\Model\OrderRateLimiter;
use Angeo\McpCheckout\Model\PayLink\PaymentLinkService;
use Angeo\McpCheckout\Model\PayLink\PaymentMethod as PayLinkMethod;
use Angeo\McpCheckout\Model\Tool\PlaceOrder;
use Angeo\McpCheckout\Test\Unit\Fixture\FakeQuote;
use Magento\Checkout\Api\GuestPaymentInformationManagementInterface;
use Magento\Framework\HTTP\PhpEnvironment\RemoteAddress;
use Magento\Quote\Api\Data\PaymentInterface;
use Magento\Quote\Api\Data\PaymentInterfaceFactory;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;
use Magento\Store\Api\Data\StoreInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

require_once dirname(__DIR__, 2) . '/Fixture/GeneratedFactories.php';

class PlaceOrderTest extends TestCase
{
    /** @var GuestPaymentInformationManagementInterface&MockObject */
    private $checkout;

    /** @var OrderRateLimiter&MockObject */
    private $limiter;

    /** @var GuardrailValidator&MockObject */
    private $validator;

    /** @var Config&MockObject */
    private $config;

    /** @var AgentQuoteRegistry&MockObject */
    private $registry;

    private OrderConfirmation $confirmation;

    private FakeQuote $quote;

    protected function setUp(): void
    {
        $this->checkout = $this->createMock(GuestPaymentInformationManagementInterface::class);
        $this->limiter = $this->createMock(OrderRateLimiter::class);
        $this->validator = $this->createMock(GuardrailValidator::class);
        $this->config = $this->createMock(Config::class);
        $this->config->method('isEnabled')->willReturn(true);
        $this->config->method('getAllowedPaymentMethods')->willReturn(['checkmo']);
        $this->registry = $this->createMock(AgentQuoteRegistry::class);
        $this->confirmation = new OrderConfirmation();
        $this->quote = new FakeQuote(5, 42.5, 42.5);
    }

    /**
     * @param array<string, mixed> $arguments
     * @return array<string, mixed>
     */
    private function call(array $arguments): array
    {
        $resolver = $this->createMock(CartResolver::class);
        $resolver->method('getQuoteByMaskedId')->willReturn($this->quote);

        $order = $this->createMock(Order::class);
        $order->method('getIncrementId')->willReturn('000000005');
        $order->method('getStatus')->willReturn('pending');
        $order->method('getGrandTotal')->willReturn(42.5);
        $order->method('getOrderCurrencyCode')->willReturn('EUR');
        $orders = $this->createMock(OrderRepositoryInterface::class);
        $orders->method('get')->willReturn($order);

        $paymentFactory = $this->createMock(PaymentInterfaceFactory::class);
        $paymentFactory->method('create')->willReturn($this->createMock(PaymentInterface::class));

        $tool = new PlaceOrder(
            $this->config,
            $this->createMock(LoggerInterface::class),
            $this->checkout,
            $paymentFactory,
            $resolver,
            $this->limiter,
            $this->validator,
            $orders,
            $this->createMock(RemoteAddress::class),
            $this->createMock(PaymentLinkService::class),
            $this->confirmation,
            $this->registry
        );

        return $tool->execute($arguments, $this->createConfiguredMock(StoreInterface::class, ['getId' => 1]));
    }

    public function testCallWithoutAConfirmedTotalIsRefused(): void
    {
        $this->checkout->expects($this->never())->method('savePaymentInformationAndPlaceOrder');

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('confirmed_total');

        $this->call(['cart_id' => 'abc']);
    }

    public function testOneCentDifferenceIsRefusedBeforeCheckout(): void
    {
        $this->checkout->expects($this->never())->method('savePaymentInformationAndPlaceOrder');

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('42.50 EUR');

        $this->call(['cart_id' => 'abc', 'confirmed_total' => 42.49, 'confirmed_currency' => 'EUR']);
    }

    public function testCurrencyDifferenceIsRefusedBeforeCheckout(): void
    {
        $this->checkout->expects($this->never())->method('savePaymentInformationAndPlaceOrder');

        $this->expectException(\InvalidArgumentException::class);

        $this->call(['cart_id' => 'abc', 'confirmed_total' => 42.5, 'confirmed_currency' => 'USD']);
    }

    public function testBreachedCapIsRefusedBeforeCheckout(): void
    {
        $this->validator->method('validate')->willThrowException(new \InvalidArgumentException('over the cap'));
        $this->checkout->expects($this->never())->method('savePaymentInformationAndPlaceOrder');

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('over the cap');

        $this->call(['cart_id' => 'abc', 'confirmed_total' => 42.5, 'confirmed_currency' => 'EUR']);
    }

    public function testConfirmedOrderIsPlaced(): void
    {
        $this->checkout->expects($this->once())->method('savePaymentInformationAndPlaceOrder')->willReturn(77);

        $result = $this->call(['cart_id' => 'abc', 'confirmed_total' => 42.5, 'confirmed_currency' => 'EUR']);

        $this->assertSame('000000005', $result['order_number']);
        $this->assertFalse($result['already_placed']);
    }

    public function testConfirmationIsHeldDuringCheckoutAndClearedAfter(): void
    {
        $seen = false;
        $this->checkout->method('savePaymentInformationAndPlaceOrder')->willReturnCallback(
            function () use (&$seen): int {
                $seen = $this->confirmation->hasExpectation(5);

                return 77;
            }
        );

        $this->call(['cart_id' => 'abc', 'confirmed_total' => 42.5, 'confirmed_currency' => 'EUR']);

        $this->assertTrue($seen);
        $this->assertFalse($this->confirmation->hasExpectation(5));
    }

    public function testConfirmationIsClearedWhenCheckoutFails(): void
    {
        $this->checkout->method('savePaymentInformationAndPlaceOrder')
            ->willThrowException(new \RuntimeException('payment failed'));

        try {
            $this->call(['cart_id' => 'abc', 'confirmed_total' => 42.5, 'confirmed_currency' => 'EUR']);
            $this->fail('The failure must reach the agent');
        } catch (\InvalidArgumentException $e) {
            $this->assertFalse($this->confirmation->hasExpectation(5));
        }
    }

    /**
     * A retry after a lost response returns the first order, not a second one.
     */
    public function testRetryReturnsTheOriginalOrderWithoutASecondCheckout(): void
    {
        $this->limiter->method('findOrderIdByQuoteId')->willReturn(77);
        $this->checkout->expects($this->never())->method('savePaymentInformationAndPlaceOrder');

        $result = $this->call(['cart_id' => 'abc', 'confirmed_total' => 42.5, 'confirmed_currency' => 'EUR']);

        $this->assertTrue($result['already_placed']);
    }

    public function testCartOrderedThroughAnotherRouteCannotBeReused(): void
    {
        $this->quote = new FakeQuote(5, 42.5, 42.5, 'EUR', [], 'NL', 'checkmo', 1, 0, false);
        $this->checkout->expects($this->never())->method('savePaymentInformationAndPlaceOrder');

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('already been ordered');

        $this->call(['cart_id' => 'abc', 'confirmed_total' => 42.5, 'confirmed_currency' => 'EUR']);
    }

    /**
     * A prompt injection names a cart the attacker prepared over REST. Without the
     * flag, the plugin ignores it: no rate limit, no audit row, no final check.
     */
    public function testCartIsFlaggedBeforeCheckoutSoThePluginCannotSkipIt(): void
    {
        $flaggedFirst = false;
        $this->registry->expects($this->once())->method('mark')->with(5, 1)
            ->willReturnCallback(function () use (&$flaggedFirst): void {
                $flaggedFirst = true;
            });
        $this->checkout->method('savePaymentInformationAndPlaceOrder')->willReturnCallback(
            function () use (&$flaggedFirst): int {
                $this->assertTrue($flaggedFirst);

                return 77;
            }
        );

        $this->call(['cart_id' => 'abc', 'confirmed_total' => 42.5, 'confirmed_currency' => 'EUR']);
    }

    public function testPayLinkOrderIsRefusedWhenPayLinkIsOff(): void
    {
        $this->config->method('isPayLinkEnabled')->willReturn(false);
        $this->checkout->expects($this->never())->method('savePaymentInformationAndPlaceOrder');

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('not enabled');

        $this->call([
            'cart_id' => 'abc',
            'confirmed_total' => 42.5,
            'confirmed_currency' => 'EUR',
            'payment_method' => PayLinkMethod::CODE,
        ]);
    }

    public function testEmptyCartIsRefused(): void
    {
        $this->quote = new FakeQuote(5, 0.0, 0.0, 'EUR', []);
        $this->checkout->expects($this->never())->method('savePaymentInformationAndPlaceOrder');

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('empty');

        $this->call(['cart_id' => 'abc', 'confirmed_total' => 1, 'confirmed_currency' => 'EUR']);
    }
}
