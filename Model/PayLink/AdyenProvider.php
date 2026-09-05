<?php
/**
 * Copyright (c) Angeo (angeo.dev). All rights reserved.
 * See LICENSE for license details.
 */
declare(strict_types=1);

namespace Angeo\McpCheckout\Model\PayLink;

/**
 * Adyen adapter, using the native Pay by Link API (POST /paymentLinks on
 * Checkout API v70+). The order increment id travels as `reference`, which
 * Adyen echoes back as `merchantReference` in webhook notifications — the
 * cleanest reconciliation of the three providers.
 *
 * Endpoints: test uses checkout-test.adyen.com; live requires the
 * merchant-specific URL prefix (configured in the admin panel, see Adyen
 * docs on live endpoints).
 *
 * Data sent to Adyen (GDPR minimization): amount, currency, reference and —
 * only when the merchant opted in — shopperEmail.
 *
 * Re-verify against https://docs.adyen.com/api-explorer/Checkout/latest/post/paymentLinks
 * on upgrade.
 */
class AdyenProvider extends AbstractProvider
{
    private const ENDPOINT_TEST = 'https://checkout-test.adyen.com/v70/paymentLinks';
    private const ENDPOINT_LIVE_TEMPLATE = 'https://%s-checkout-live.adyenpayments.com/checkout/v70/paymentLinks';

    private const XML_PATH_KEY = 'angeo_mcp_checkout/paylink/adyen_api_key';
    private const XML_PATH_MERCHANT = 'angeo_mcp_checkout/paylink/adyen_merchant_account';
    private const XML_PATH_LIVE = 'angeo_mcp_checkout/paylink/adyen_live_mode';
    private const XML_PATH_LIVE_PREFIX = 'angeo_mcp_checkout/paylink/adyen_live_url_prefix';

    public function getCode(): string
    {
        return 'adyen';
    }

    public function createLink(array $context, ?int $storeId = null): array
    {
        $apiKey = $this->getSecret(self::XML_PATH_KEY, $storeId);
        $merchantAccount = $this->getPlain(self::XML_PATH_MERCHANT, $storeId);
        if ($merchantAccount === '') {
            throw new \RuntimeException('Adyen merchant account is not configured.');
        }

        $expiresAtIso = gmdate('Y-m-d\TH:i:sP', $context['expires_at']);

        $body = [
            'amount' => [
                'currency' => strtoupper($context['currency']),
                'value' => $this->toMinorUnits($context['amount'], $context['currency']),
            ],
            'reference' => $context['reference'],
            'merchantAccount' => $merchantAccount,
            'expiresAt' => $expiresAtIso,
            'returnUrl' => $context['return_url'],
        ];

        if (!empty($context['email'])) {
            $body['shopperEmail'] = $context['email'];
        }

        $response = $this->postJson(
            $this->resolveEndpoint($storeId),
            ['X-API-Key' => $apiKey],
            $body
        );

        if (empty($response['url'])) {
            throw new \RuntimeException('Adyen response did not contain a payment link URL.');
        }

        return [
            'url' => (string)$response['url'],
            'expires_at' => (string)($response['expiresAt'] ?? $expiresAtIso),
        ];
    }

    private function resolveEndpoint(?int $storeId): string
    {
        $live = $this->getPlain(self::XML_PATH_LIVE, $storeId) === '1';
        if (!$live) {
            return self::ENDPOINT_TEST;
        }

        $prefix = trim($this->getPlain(self::XML_PATH_LIVE_PREFIX, $storeId));
        if ($prefix === '') {
            throw new \RuntimeException(
                'Adyen live mode is enabled but the live URL prefix is not configured.'
            );
        }

        return sprintf(self::ENDPOINT_LIVE_TEMPLATE, $prefix);
    }
}
