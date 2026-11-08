<?php
/**
 * Copyright (c) Angeo (angeo.dev). All rights reserved.
 * See LICENSE for license details.
 */
declare(strict_types=1);

namespace Angeo\McpCheckout\Controller\Webhook;

use Angeo\McpCheckout\Model\Config;
use Magento\Framework\App\Request\Http as HttpRequest;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Framework\Controller\Result\RawFactory;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Store\Model\ScopeInterface;
use Psr\Log\LoggerInterface;

/**
 * Stripe webhook: verifies the Stripe-Signature header (HMAC-SHA256 over
 * "{timestamp}.{payload}" with the endpoint's webhook secret), then handles
 * checkout.session.completed by resolving the order from session metadata.
 *
 * Endpoint: POST /angeo-mcp-checkout/webhook/stripe
 * Configure it in the Stripe dashboard with the event
 * checkout.session.completed and paste the signing secret into the module
 * configuration.
 */
class Stripe extends AbstractWebhook
{
    private const XML_PATH_WH_SECRET = 'angeo_mcp_checkout/paylink/stripe_webhook_secret';
    private const TOLERANCE_SECONDS = 300;

    public function __construct(
        HttpRequest $request,
        RawFactory $rawFactory,
        Config $config,
        OrderRepositoryInterface $orderRepository,
        SearchCriteriaBuilder $searchCriteriaBuilder,
        LoggerInterface $logger,
        private readonly ScopeConfigInterface $scopeConfig,
        private readonly EncryptorInterface $encryptor
    ) {
        parent::__construct($request, $rawFactory, $config, $orderRepository, $searchCriteriaBuilder, $logger);
    }

    protected function getProviderCode(): string
    {
        return 'stripe';
    }

    protected function handle(string $rawBody): string
    {
        $this->verifySignature($rawBody);

        $event = json_decode($rawBody, true);
        if (!is_array($event) || empty($event['type'])) {
            throw new \InvalidArgumentException('Malformed Stripe event.');
        }

        if ($event['type'] !== 'checkout.session.completed') {
            // Not an event we act on; acknowledge so Stripe stops retrying.
            return '';
        }

        $incrementId = (string)($event['data']['object']['metadata']['order_increment_id'] ?? '');
        if ($incrementId === '') {
            throw new \InvalidArgumentException('Stripe session has no order reference in metadata.');
        }

        // Only fully paid sessions confirm the order.
        $paymentStatus = (string)($event['data']['object']['payment_status'] ?? '');
        if ($paymentStatus !== 'paid') {
            return '';
        }

        $this->markOrderPaid($incrementId);

        return '';
    }

    private function verifySignature(string $rawBody): void
    {
        $header = (string)$this->request->getHeader('Stripe-Signature');
        if ($header === '') {
            throw new \InvalidArgumentException('Missing Stripe-Signature header.');
        }

        $secretEncrypted = (string)$this->scopeConfig->getValue(
            self::XML_PATH_WH_SECRET,
            ScopeInterface::SCOPE_STORE
        );
        if ($secretEncrypted === '') {
            throw new \InvalidArgumentException('Stripe webhook secret is not configured.');
        }
        // decrypt() returns '' when the value cannot be read, for example after a
        // crypt key change. An empty key would let anyone compute a valid signature.
        $secret = $this->encryptor->decrypt($secretEncrypted);
        if ($secret === '') {
            throw new \InvalidArgumentException('Stripe webhook secret could not be decrypted.');
        }

        $timestamp = null;
        $signatures = [];
        foreach (explode(',', $header) as $part) {
            [$key, $value] = array_pad(explode('=', trim($part), 2), 2, '');
            if ($key === 't') {
                $timestamp = (int)$value;
            } elseif ($key === 'v1') {
                $signatures[] = $value;
            }
        }

        if ($timestamp === null || $signatures === []) {
            throw new \InvalidArgumentException('Unparsable Stripe-Signature header.');
        }

        if (abs(time() - $timestamp) > self::TOLERANCE_SECONDS) {
            throw new \InvalidArgumentException('Stripe signature timestamp outside tolerance.');
        }

        $expected = hash_hmac('sha256', $timestamp . '.' . $rawBody, $secret);
        foreach ($signatures as $signature) {
            if (hash_equals($expected, $signature)) {
                return;
            }
        }

        throw new \InvalidArgumentException('Stripe signature verification failed.');
    }
}
