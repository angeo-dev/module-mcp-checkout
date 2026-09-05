<?php
/**
 * Copyright (c) Angeo (angeo.dev). All rights reserved.
 * See LICENSE for license details.
 */
declare(strict_types=1);

namespace Angeo\McpCheckout\Model;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Store\Model\ScopeInterface;

class Config
{
    private const XML_PATH_ENABLED = 'angeo_mcp_checkout/general/enabled';
    private const XML_PATH_MAX_ORDER_TOTAL = 'angeo_mcp_checkout/limits/max_order_total';
    private const XML_PATH_MAX_QTY_PER_ITEM = 'angeo_mcp_checkout/limits/max_qty_per_item';
    private const XML_PATH_MAX_CART_ITEMS = 'angeo_mcp_checkout/limits/max_cart_items';
    private const XML_PATH_ORDERS_PER_HOUR = 'angeo_mcp_checkout/limits/orders_per_hour';
    private const XML_PATH_ORDERS_PER_HOUR_PER_IP = 'angeo_mcp_checkout/limits/orders_per_hour_per_ip';
    private const XML_PATH_ALLOWED_PAYMENT_METHODS = 'angeo_mcp_checkout/payment/allowed_methods';
    private const XML_PATH_ALLOWED_COUNTRIES = 'angeo_mcp_checkout/shipping/allowed_countries';
    private const XML_PATH_CLEANUP_ENABLED = 'angeo_mcp_checkout/cleanup/enabled';
    private const XML_PATH_CLEANUP_ORDER_AGE_HOURS = 'angeo_mcp_checkout/cleanup/order_age_hours';
    private const XML_PATH_PAYLINK_ENABLED = 'angeo_mcp_checkout/paylink/enabled';
    private const XML_PATH_PAYLINK_PROVIDER = 'angeo_mcp_checkout/paylink/provider';
    private const XML_PATH_PAYLINK_EXPIRY_HOURS = 'angeo_mcp_checkout/paylink/expiry_hours';
    private const XML_PATH_PAYLINK_SEND_EMAIL = 'angeo_mcp_checkout/paylink/send_customer_email';

    public function __construct(
        private readonly ScopeConfigInterface $scopeConfig
    ) {
    }

    public function isEnabled(?int $storeId = null): bool
    {
        return $this->scopeConfig->isSetFlag(
            self::XML_PATH_ENABLED,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
    }

    /**
     * Hard cap on quote grand total, in the quote currency. 0 disables the cap.
     */
    public function getMaxOrderTotal(?int $storeId = null): float
    {
        return max(0.0, (float)$this->scopeConfig->getValue(
            self::XML_PATH_MAX_ORDER_TOTAL,
            ScopeInterface::SCOPE_STORE,
            $storeId
        ));
    }

    public function getMaxQtyPerItem(?int $storeId = null): int
    {
        return max(1, (int)$this->scopeConfig->getValue(
            self::XML_PATH_MAX_QTY_PER_ITEM,
            ScopeInterface::SCOPE_STORE,
            $storeId
        ));
    }

    public function getMaxCartItems(?int $storeId = null): int
    {
        return max(1, (int)$this->scopeConfig->getValue(
            self::XML_PATH_MAX_CART_ITEMS,
            ScopeInterface::SCOPE_STORE,
            $storeId
        ));
    }

    /**
     * Global cap across all agents. 0 disables the cap.
     */
    public function getOrdersPerHour(?int $storeId = null): int
    {
        return max(0, (int)$this->scopeConfig->getValue(
            self::XML_PATH_ORDERS_PER_HOUR,
            ScopeInterface::SCOPE_STORE,
            $storeId
        ));
    }

    /**
     * Per-remote-IP cap. 0 disables the cap.
     */
    public function getOrdersPerHourPerIp(?int $storeId = null): int
    {
        return max(0, (int)$this->scopeConfig->getValue(
            self::XML_PATH_ORDERS_PER_HOUR_PER_IP,
            ScopeInterface::SCOPE_STORE,
            $storeId
        ));
    }

    /**
     * @return string[] Payment method codes agents are allowed to use.
     */
    public function getAllowedPaymentMethods(?int $storeId = null): array
    {
        $raw = (string)$this->scopeConfig->getValue(
            self::XML_PATH_ALLOWED_PAYMENT_METHODS,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );

        return array_values(array_filter(array_map('trim', explode(',', $raw))));
    }

    /**
     * @return string[] ISO 3166-1 alpha-2 country codes. Empty array = all allowed.
     */
    public function getAllowedCountries(?int $storeId = null): array
    {
        $raw = (string)$this->scopeConfig->getValue(
            self::XML_PATH_ALLOWED_COUNTRIES,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );

        return array_values(array_filter(array_map(
            static fn (string $code): string => strtoupper(trim($code)),
            explode(',', $raw)
        )));
    }

    public function isCountryAllowed(string $countryId, ?int $storeId = null): bool
    {
        $allowed = $this->getAllowedCountries($storeId);

        return $allowed === [] || in_array(strtoupper($countryId), $allowed, true);
    }

    public function isPayLinkEnabled(?int $storeId = null): bool
    {
        return $this->scopeConfig->isSetFlag(
            self::XML_PATH_PAYLINK_ENABLED,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
    }

    /**
     * @return string One of: stripe, mollie, adyen.
     */
    public function getPayLinkProvider(?int $storeId = null): string
    {
        return (string)$this->scopeConfig->getValue(
            self::XML_PATH_PAYLINK_PROVIDER,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
    }

    public function getPayLinkExpiryHours(?int $storeId = null): int
    {
        return max(1, (int)$this->scopeConfig->getValue(
            self::XML_PATH_PAYLINK_EXPIRY_HOURS,
            ScopeInterface::SCOPE_STORE,
            $storeId
        ));
    }

    /**
     * GDPR data minimization: customer email is only forwarded to the PSP
     * (for their receipt flow) when the merchant explicitly opts in.
     */
    public function shouldSendCustomerEmailToPsp(?int $storeId = null): bool
    {
        return $this->scopeConfig->isSetFlag(
            self::XML_PATH_PAYLINK_SEND_EMAIL,
            ScopeInterface::SCOPE_STORE,
            $storeId
        );
    }

    public function isCleanupEnabled(): bool
    {
        return $this->scopeConfig->isSetFlag(self::XML_PATH_CLEANUP_ENABLED);
    }

    public function getCleanupOrderAgeHours(): int
    {
        return max(1, (int)$this->scopeConfig->getValue(self::XML_PATH_CLEANUP_ORDER_AGE_HOURS));
    }
}
