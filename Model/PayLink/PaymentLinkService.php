<?php
/**
 * Copyright (c) Angeo (angeo.dev). All rights reserved.
 * See LICENSE for license details.
 */
declare(strict_types=1);

namespace Angeo\McpCheckout\Model\PayLink;

use Angeo\McpCheckout\Model\Config;
use Magento\Payment\Model\InfoInterface;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * Orchestrates pay-by-link for an already-placed order:
 *  - builds the minimal PSP context (GDPR data minimization);
 *  - calls the configured provider;
 *  - persists the link on the order payment (additional_information), which
 *    makes place_order replays idempotent for the link too;
 *  - leaves an audit trail in the order status history.
 *
 * Fail-soft by design: if link creation fails, the order still exists in
 * pending-payment state; the caller communicates a fallback to the customer
 * and the merchant sees the error in logs + order comments. If the cleanup cron
 * is enabled (it is off by default), it cancels the order later if never paid.
 */
class PaymentLinkService
{
    public const INFO_KEY_URL = 'angeo_paylink_url';
    public const INFO_KEY_EXPIRES = 'angeo_paylink_expires_at';
    public const INFO_KEY_PROVIDER = 'angeo_paylink_provider';

    public function __construct(
        private readonly Config $config,
        private readonly ProviderPool $providerPool,
        private readonly OrderRepositoryInterface $orderRepository,
        private readonly StoreManagerInterface $storeManager,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * Returns the existing link for an order if one was already generated
     * (idempotent replay path), or null.
     *
     * @return array{url: string, expires_at: string, provider: string}|null
     */
    public function getExistingLink(OrderInterface $order): ?array
    {
        $payment = $order->getPayment();
        // The order payment is always Magento\Sales\Model\Order\Payment, which
        // implements InfoInterface (keyed additional-information accessors).
        if (!$payment instanceof InfoInterface) {
            return null;
        }

        $url = $this->readInfo($payment, self::INFO_KEY_URL);
        if ($url === '') {
            return null;
        }

        return [
            'url' => $url,
            'expires_at' => $this->readInfo($payment, self::INFO_KEY_EXPIRES),
            'provider' => $this->readInfo($payment, self::INFO_KEY_PROVIDER),
        ];
    }

    /**
     * One additional-information value as a string ('' when missing).
     */
    private function readInfo(InfoInterface $payment, string $key): string
    {
        $value = $payment->getAdditionalInformation($key);

        return is_scalar($value) ? (string)$value : '';
    }

    /**
     * Creates a payment link for the order and persists it.
     *
     * @return array{url: string, expires_at: string, provider: string}
     * @throws \RuntimeException on PSP/config failure (caller handles fail-soft)
     */
    public function createForOrder(OrderInterface $order, ?string $customerEmail = null): array
    {
        $storeId = (int)$order->getStoreId();
        $providerCode = $this->config->getPayLinkProvider($storeId);
        $provider = $this->providerPool->get($providerCode);

        $context = [
            'amount' => (float)$order->getGrandTotal(),
            'currency' => (string)$order->getOrderCurrencyCode(),
            'reference' => (string)$order->getIncrementId(),
            'expires_at' => time() + $this->config->getPayLinkExpiryHours($storeId) * 3600,
            'return_url' => $this->storeManager->getStore($storeId)->getBaseUrl(),
            'webhook_url' => $this->buildWebhookUrl($providerCode, $storeId),
        ];

        // GDPR data minimization: forward the customer email only on explicit
        // merchant opt-in (PSP receipt flow); default is OFF.
        if ($customerEmail !== null && $this->config->shouldSendCustomerEmailToPsp($storeId)) {
            $context['email'] = $customerEmail;
        }

        $link = $provider->createLink($context, $storeId);

        $payment = $order->getPayment();
        if ($payment instanceof InfoInterface) {
            $payment->setAdditionalInformation(self::INFO_KEY_URL, $link['url']);
            $payment->setAdditionalInformation(self::INFO_KEY_EXPIRES, $link['expires_at']);
            $payment->setAdditionalInformation(self::INFO_KEY_PROVIDER, $providerCode);
        }

        if ($order instanceof Order) {
            $order->addCommentToStatusHistory(
                sprintf(
                    'Pay-by-link generated via %s, expires %s. The customer pays on the PSP-hosted page; '
                    . 'no card data passes through Magento or the AI agent.',
                    $providerCode,
                    $link['expires_at']
                ),
                false,
                false
            );
        }
        $this->orderRepository->save($order);

        $this->logger->info(sprintf(
            '[Angeo_McpCheckout] Payment link created for order #%s via %s (expires %s).',
            $order->getIncrementId(),
            $providerCode,
            $link['expires_at']
        ));

        return $link + ['provider' => $providerCode];
    }

    private function buildWebhookUrl(string $providerCode, int $storeId): string
    {
        // Frontend route registered in etc/frontend/routes.xml.
        return rtrim($this->storeManager->getStore($storeId)->getBaseUrl(), '/')
            . '/angeo-mcp-checkout/webhook/' . $providerCode;
    }
}
