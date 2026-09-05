<?php
/**
 * Copyright (c) Angeo (angeo.dev). All rights reserved.
 * See LICENSE for license details.
 */
declare(strict_types=1);

namespace Angeo\McpCheckout\Model\PayLink;

/**
 * Stripe adapter, using a Checkout Session in payment mode as the pay-by-link
 * mechanism: hosted page, arbitrary one-off amount, configurable expiry
 * (Stripe allows 30 minutes to 24 hours), webhook `checkout.session.completed`.
 *
 * Data sent to Stripe (GDPR minimization): amount, currency, order reference
 * (as product name + metadata) and — only when the merchant opted in —
 * the customer email for Stripe's receipt.
 *
 * API surface verified against Stripe API 2023-10+; re-verify field names
 * against https://stripe.com/docs/api/checkout/sessions/create on upgrade.
 */
class StripeProvider extends AbstractProvider
{
    private const ENDPOINT = 'https://api.stripe.com/v1/checkout/sessions';
    private const XML_PATH_SECRET = 'angeo_mcp_checkout/paylink/stripe_secret_key';

    public function getCode(): string
    {
        return 'stripe';
    }

    public function createLink(array $context, ?int $storeId = null): array
    {
        $secret = $this->getSecret(self::XML_PATH_SECRET, $storeId);

        // Stripe caps session expiry at 24h; clamp rather than fail.
        $expiresAt = min($context['expires_at'], time() + 24 * 3600 - 60);
        $expiresAt = max($expiresAt, time() + 1800 + 60); // floor: 30 min

        $params = [
            'mode' => 'payment',
            'expires_at' => (string)$expiresAt,
            'line_items[0][quantity]' => '1',
            'line_items[0][price_data][currency]' => strtolower($context['currency']),
            'line_items[0][price_data][unit_amount]'
                => (string)$this->toMinorUnits($context['amount'], $context['currency']),
            'line_items[0][price_data][product_data][name]'
                => 'Order ' . $context['reference'],
            'metadata[order_increment_id]' => $context['reference'],
            // Stripe requires a merchant success_url; the customer lands on
            // the storefront after paying. return_url is injected by
            // PaymentLinkService as the store base URL.
            'success_url' => $context['return_url'],
        ];

        if (!empty($context['email'])) {
            $params['customer_email'] = $context['email'];
        }

        $response = $this->postJson(
            self::ENDPOINT,
            ['Authorization' => 'Bearer ' . $secret],
            http_build_query($params)
        );

        if (empty($response['url'])) {
            throw new \RuntimeException('Stripe response did not contain a checkout URL.');
        }

        return [
            'url' => (string)$response['url'],
            'expires_at' => gmdate('c', $expiresAt),
        ];
    }
}
