<?php
/**
 * Copyright (c) Angeo (angeo.dev). All rights reserved.
 * See LICENSE for license details.
 */
declare(strict_types=1);

namespace Angeo\McpCheckout\Model\PayLink;

/**
 * Mollie adapter, using the Payment Links API (v2/payment-links): a hosted,
 * long-lived link with configurable expiry — the natural fit for "pay later
 * from a chat message".
 *
 * Reconciliation note: Mollie payment links do not carry pass-through
 * metadata to the payments they spawn, so the order increment id is encoded
 * in the link *description* ("Order <increment_id>") and parsed back in the
 * webhook after fetching the payment. Keep the description format stable.
 *
 * Data sent to Mollie (GDPR minimization): amount, currency, description with
 * the order reference. Mollie's payment-link API takes no customer email, so
 * the send-email toggle is a no-op for this provider.
 *
 * Re-verify against https://docs.mollie.com/reference/create-payment-link
 * on upgrade.
 */
class MollieProvider extends AbstractProvider
{
    private const ENDPOINT = 'https://api.mollie.com/v2/payment-links';
    private const XML_PATH_KEY = 'angeo_mcp_checkout/paylink/mollie_api_key';

    public const DESCRIPTION_PREFIX = 'Order ';

    public function getCode(): string
    {
        return 'mollie';
    }

    public function createLink(array $context, ?int $storeId = null): array
    {
        $apiKey = $this->getSecret(self::XML_PATH_KEY, $storeId);
        $expiresAtIso = gmdate('Y-m-d\TH:i:sP', $context['expires_at']);

        $body = [
            'amount' => [
                'currency' => strtoupper($context['currency']),
                'value' => number_format($context['amount'], 2, '.', ''),
            ],
            'description' => self::DESCRIPTION_PREFIX . $context['reference'],
            'expiresAt' => $expiresAtIso,
            'redirectUrl' => $context['return_url'],
        ];

        if (!empty($context['webhook_url'])) {
            $body['webhookUrl'] = $context['webhook_url'];
        }

        $response = $this->postJson(
            self::ENDPOINT,
            ['Authorization' => 'Bearer ' . $apiKey],
            $body
        );

        $url = (string)($response['_links']['paymentLink']['href'] ?? '');
        if ($url === '') {
            throw new \RuntimeException('Mollie response did not contain a payment link URL.');
        }

        return [
            'url' => $url,
            'expires_at' => $expiresAtIso,
        ];
    }

    /**
     * Webhook helper: fetch a payment resource by id.
     *
     * @return array<string, mixed>
     */
    public function fetchPayment(string $paymentId, ?int $storeId = null): array
    {
        if (!preg_match('/^tr_[A-Za-z0-9]+$/', $paymentId)) {
            throw new \RuntimeException('Malformed Mollie payment id.');
        }

        return $this->getJson(
            'https://api.mollie.com/v2/payments/' . $paymentId,
            ['Authorization' => 'Bearer ' . $this->getSecret(self::XML_PATH_KEY, $storeId)]
        );
    }
}
