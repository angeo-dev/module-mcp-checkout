<?php
/**
 * Copyright (c) Angeo (angeo.dev). All rights reserved.
 * See LICENSE for license details.
 */
declare(strict_types=1);

namespace Angeo\McpCheckout\Api;

/**
 * A payment-link provider (PSP adapter).
 *
 * Contract notes (GDPR / data minimization):
 *  - implementations receive ONLY the data passed in $context and MUST NOT
 *    load additional customer PII from the order;
 *  - $context['email'] is present only when the merchant explicitly enabled
 *    "send customer email to PSP" — treat it as optional;
 *  - the returned URL must be an opaque PSP-hosted link containing no
 *    personal data in the URL itself.
 *
 * @api
 * @since 2.0.0
 */
interface PaymentLinkProviderInterface
{
    /**
     * @param array{
     *     amount: float,
     *     currency: string,
     *     reference: string,
     *     expires_at: int,
     *     return_url: string,
     *     webhook_url: string,
     *     email?: string
     * } $context amount in major units; reference is the order increment id;
     *            expires_at is a UNIX timestamp (UTC); return_url is the store
     *            base URL the shopper lands on after paying; webhook_url is this
     *            module's endpoint for the provider code, used by PSPs that take
     *            a per-link callback (Mollie) and ignored by PSPs configured
     *            with a dashboard-level webhook (Stripe, Adyen)
     * @return array{url: string, expires_at: string} expires_at as ISO 8601 UTC
     * @throws \RuntimeException when the PSP call fails or is misconfigured
     */
    public function createLink(array $context, ?int $storeId = null): array;

    /**
     * Provider code as used in configuration, e.g. "stripe".
     */
    public function getCode(): string;
}
