<?php
/**
 * Copyright (c) Angeo (angeo.dev). All rights reserved.
 * See LICENSE for license details.
 */
declare(strict_types=1);

namespace Angeo\McpCheckout\Test\Unit\Model;

use Angeo\McpCheckout\Model\Config;
use Angeo\McpCheckout\Model\GuardrailValidator;
use Angeo\McpCheckout\Test\Unit\Fixture\FakeQuote;
use Magento\Framework\App\Config\ScopeConfigInterface;
use PHPUnit\Framework\TestCase;

/**
 * Runs the real Config defaults from etc/config.xml, not mocked limits.
 */
class GuardrailValidatorTest extends TestCase
{
    private const DEFAULTS = [
        'angeo_mcp_checkout/limits/max_order_total' => '100',
        'angeo_mcp_checkout/limits/max_qty_per_item' => '5',
        'angeo_mcp_checkout/limits/max_cart_items' => '10',
        'angeo_mcp_checkout/payment/allowed_methods' => 'checkmo,angeo_mcp_paylink',
        'angeo_mcp_checkout/shipping/allowed_countries' => 'NL',
    ];

    /**
     * @param array<string, string> $overrides
     */
    private function validator(array $overrides = []): GuardrailValidator
    {
        $values = array_merge(self::DEFAULTS, $overrides);
        $scopeConfig = $this->createMock(ScopeConfigInterface::class);
        $scopeConfig->method('getValue')->willReturnCallback(
            static fn (string $path) => $values[$path] ?? null
        );

        return new GuardrailValidator(new Config($scopeConfig));
    }

    public function testAValidCartPasses(): void
    {
        $this->validator()->validate(new FakeQuote(), 1, 'checkmo');

        $this->addToAssertionCount(1);
    }

    public function testTotalOverTheCapIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('exceeds the 100.00 EUR limit');

        $this->validator()->validate(new FakeQuote(5, 100.01), 1, 'checkmo');
    }

    public function testTotalExactlyAtTheCapPasses(): void
    {
        $this->validator()->validate(new FakeQuote(5, 100.0), 1, 'checkmo');

        $this->addToAssertionCount(1);
    }

    /**
     * Shopper currency must not move the cap: 10,000 JPY is a small base amount.
     */
    public function testCapComparesBaseCurrencyNotShopperCurrency(): void
    {
        $this->validator()->validate(new FakeQuote(5, 60.0, 10000.0, 'JPY'), 1, 'checkmo');

        $this->addToAssertionCount(1);
    }

    public function testQuantityOverTheCapIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('limited to 5 per line item');

        $this->validator()->validate(new FakeQuote(5, 50.0, 50.0, 'EUR', [['sku' => 'A', 'qty' => 500.0]]), 1, 'checkmo');
    }

    public function testTooManyLineItemsAreRefused(): void
    {
        $lines = array_fill(0, 11, ['sku' => 'A', 'qty' => 1.0]);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('limited to 10');

        $this->validator()->validate(new FakeQuote(5, 50.0, 50.0, 'EUR', $lines), 1, 'checkmo');
    }

    public function testCountryOutsideTheWhitelistIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Shipping to "US"');

        $this->validator()->validate(new FakeQuote(5, 50.0, 50.0, 'EUR', [], 'US'), 1, 'checkmo');
    }

    public function testMissingDestinationFailsClosed(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('no delivery address');

        $this->validator()->validate(new FakeQuote(5, 50.0, 50.0, 'EUR', [], ''), 1, 'checkmo');
    }

    public function testPaymentMethodOutsideTheWhitelistIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('"cashondelivery" is not allowed');

        $this->validator()->validate(new FakeQuote(), 1, 'cashondelivery');
    }

    public function testEmptyPaymentMethodIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->validator()->validate(new FakeQuote(), 1, '');
    }

    public function testEmptyPaymentWhitelistFailsClosed(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('No payment methods are allowed');

        $this->validator(['angeo_mcp_checkout/payment/allowed_methods' => ''])->validate(new FakeQuote(), 1, 'checkmo');
    }
}
