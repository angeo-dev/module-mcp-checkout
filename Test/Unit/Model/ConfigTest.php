<?php
/**
 * Copyright (c) Angeo (angeo.dev). All rights reserved.
 * See LICENSE for license details.
 */
declare(strict_types=1);

namespace Angeo\McpCheckout\Test\Unit\Model;

use Angeo\McpCheckout\Model\Config;
use Magento\Framework\App\Config\ScopeConfigInterface;
use PHPUnit\Framework\TestCase;

/**
 * The guardrails are only as good as the parsing behind them: a whitelist that
 * silently becomes an empty string, or a cap that reads as 0 where 0 means
 * "unlimited", turns a documented limit into no limit at all. These tests pin
 * the parsing rules the security model is written against.
 */
class ConfigTest extends TestCase
{
    private function configReturning(array $values): Config
    {
        $scopeConfig = $this->createMock(ScopeConfigInterface::class);
        $scopeConfig->method('getValue')->willReturnCallback(
            static fn (string $path) => $values[$path] ?? null
        );
        $scopeConfig->method('isSetFlag')->willReturnCallback(
            static fn (string $path) => (bool)($values[$path] ?? false)
        );

        return new Config($scopeConfig);
    }

    public function testDisabledByDefaultWhenNothingIsConfigured(): void
    {
        $this->assertFalse($this->configReturning([])->isEnabled());
    }

    /**
     * The fail-safe: checkout tools place real orders, so they stay hidden while
     * the MCP endpoint is unauthenticated, however the merchant set the checkout
     * flag itself.
     */
    public function testCheckoutStaysOffWhileTheEndpointIsUnauthenticated(): void
    {
        $config = $this->configReturning([
            'angeo_mcp_checkout/general/enabled' => true,
            'angeo_mcp/general/require_token' => false,
        ]);

        $this->assertTrue($config->isCheckoutFlagOn());
        $this->assertFalse($config->isEnabled());
        $this->assertTrue($config->isMisconfigured(), 'the admin notice must fire in this state');
    }

    public function testCheckoutIsOnWhenBothFlagsAreSet(): void
    {
        $config = $this->configReturning([
            'angeo_mcp_checkout/general/enabled' => true,
            'angeo_mcp/general/require_token' => true,
        ]);

        $this->assertTrue($config->isEnabled());
        $this->assertFalse($config->isMisconfigured());
    }

    /**
     * Cancellation is destructive and the default offline payment method leaves
     * legitimate orders in exactly the state the cron cancels, so the switch
     * must ship off.
     */
    public function testDemoCleanupIsOffByDefault(): void
    {
        $this->assertFalse($this->configReturning([])->isCleanupEnabled());
    }

    public function testPaymentMethodWhitelistIsSplitAndTrimmed(): void
    {
        $config = $this->configReturning([
            'angeo_mcp_checkout/payment/allowed_methods' => ' checkmo , angeo_mcp_paylink ',
        ]);

        $this->assertSame(['checkmo', 'angeo_mcp_paylink'], $config->getAllowedPaymentMethods());
    }

    /**
     * An empty whitelist must produce an empty array, not [''] — place_order
     * relies on the empty array to fail closed with "no payment methods are
     * allowed" instead of accepting a method code of "".
     */
    public function testEmptyPaymentWhitelistFailsClosed(): void
    {
        $config = $this->configReturning(['angeo_mcp_checkout/payment/allowed_methods' => ' , ']);

        $this->assertSame([], $config->getAllowedPaymentMethods());
    }

    public function testCountryWhitelistIsUppercasedAndTrimmed(): void
    {
        $config = $this->configReturning([
            'angeo_mcp_checkout/shipping/allowed_countries' => 'nl, de ,be',
        ]);

        $this->assertSame(['NL', 'DE', 'BE'], $config->getAllowedCountries());
        $this->assertTrue($config->isCountryAllowed('de'));
        $this->assertFalse($config->isCountryAllowed('FR'));
    }

    /**
     * Documented behaviour: an empty country list means "whatever the store
     * itself allows", not "nothing".
     */
    public function testEmptyCountryWhitelistAllowsEverything(): void
    {
        $config = $this->configReturning(['angeo_mcp_checkout/shipping/allowed_countries' => '']);

        $this->assertSame([], $config->getAllowedCountries());
        $this->assertTrue($config->isCountryAllowed('JP'));
    }

    public function testOrderTotalCapIsNeverNegative(): void
    {
        $config = $this->configReturning(['angeo_mcp_checkout/limits/max_order_total' => '-50']);

        $this->assertSame(0.0, $config->getMaxOrderTotal());
    }

    public function testQuantityCapsClampToAtLeastOne(): void
    {
        $config = $this->configReturning([
            'angeo_mcp_checkout/limits/max_qty_per_item' => '0',
            'angeo_mcp_checkout/limits/max_cart_items' => '-3',
        ]);

        $this->assertSame(1, $config->getMaxQtyPerItem());
        $this->assertSame(1, $config->getMaxCartItems());
    }

    /**
     * 0 is a meaningful value for the rate limits ("no limit"), so it must
     * survive rather than being clamped up the way the quantity caps are.
     */
    public function testRateLimitsPreserveZeroAsUnlimited(): void
    {
        $config = $this->configReturning([
            'angeo_mcp_checkout/limits/orders_per_hour' => '0',
            'angeo_mcp_checkout/limits/orders_per_hour_per_ip' => '0',
        ]);

        $this->assertSame(0, $config->getOrdersPerHour());
        $this->assertSame(0, $config->getOrdersPerHourPerIp());
    }

    /**
     * GDPR data minimisation: forwarding the shopper email to the PSP is an
     * explicit opt-in and must stay off when unconfigured.
     */
    public function testCustomerEmailIsNotSentToPspByDefault(): void
    {
        $this->assertFalse($this->configReturning([])->shouldSendCustomerEmailToPsp());
    }

    public function testPayLinkExpiryClampsToAtLeastOneHour(): void
    {
        $config = $this->configReturning(['angeo_mcp_checkout/paylink/expiry_hours' => '0']);

        $this->assertSame(1, $config->getPayLinkExpiryHours());
    }
}
