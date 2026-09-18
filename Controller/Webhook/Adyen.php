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
 * Adyen standard webhook (notification items). Each AUTHORISATION item is
 * verified against the configured HMAC key using Adyen's canonical
 * signing-string scheme (pspReference:originalReference:merchantAccountCode:
 * merchantReference:value:currency:eventCode:success), HMAC-SHA256 over the
 * binary key, base64-encoded — constant-time compared with the
 * additionalData.hmacSignature field.
 *
 * merchantReference carries the order increment id (set as `reference` on
 * link creation), so reconciliation is direct.
 *
 * Endpoint: POST /angeo-mcp-checkout/webhook/adyen
 * Response body "[accepted]" is what Adyen expects.
 *
 * Re-verify the signing scheme against
 * https://docs.adyen.com/development-resources/webhooks/verify-hmac-signatures
 * on upgrade.
 */
class Adyen extends AbstractWebhook
{
    private const XML_PATH_HMAC = 'angeo_mcp_checkout/paylink/adyen_hmac_key';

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
        return 'adyen';
    }

    protected function handle(string $rawBody): string
    {
        $payload = json_decode($rawBody, true);
        if (!is_array($payload) || !isset($payload['notificationItems']) || !is_array($payload['notificationItems'])) {
            throw new \InvalidArgumentException('Malformed Adyen notification.');
        }

        $hmacKey = $this->getHmacKey();

        foreach ($payload['notificationItems'] as $wrapper) {
            $item = $wrapper['NotificationRequestItem'] ?? null;
            if (!is_array($item)) {
                continue;
            }

            if (!$this->isValidSignature($item, $hmacKey)) {
                throw new \InvalidArgumentException('Adyen HMAC verification failed for a notification item.');
            }

            $eventCode = (string)($item['eventCode'] ?? '');
            $success = (string)($item['success'] ?? '');
            if ($eventCode !== 'AUTHORISATION' || $success !== 'true') {
                continue;
            }

            $incrementId = (string)($item['merchantReference'] ?? '');
            if ($incrementId !== '') {
                $this->markOrderPaid($incrementId);
            }
        }

        return '[accepted]';
    }

    private function getHmacKey(): string
    {
        $encrypted = (string)$this->scopeConfig->getValue(self::XML_PATH_HMAC, ScopeInterface::SCOPE_STORE);
        if ($encrypted === '') {
            throw new \InvalidArgumentException('Adyen HMAC key is not configured.');
        }

        return $this->encryptor->decrypt($encrypted);
    }

    /**
     * @param array<string, mixed> $item
     */
    private function isValidSignature(array $item, string $hmacKeyHex): bool
    {
        $provided = (string)($item['additionalData']['hmacSignature'] ?? '');
        if ($provided === '') {
            return false;
        }

        $signingString = implode(':', [
            (string)($item['pspReference'] ?? ''),
            (string)($item['originalReference'] ?? ''),
            (string)($item['merchantAccountCode'] ?? ''),
            (string)($item['merchantReference'] ?? ''),
            (string)($item['amount']['value'] ?? ''),
            (string)($item['amount']['currency'] ?? ''),
            (string)($item['eventCode'] ?? ''),
            (string)($item['success'] ?? ''),
        ]);

        $hmacKeyHex = trim($hmacKeyHex);
        // Validate first: hex2bin() raises a warning on bad input.
        if ($hmacKeyHex === '' || strlen($hmacKeyHex) % 2 !== 0 || !ctype_xdigit($hmacKeyHex)) {
            return false;
        }
        $binaryKey = hex2bin($hmacKeyHex);
        if ($binaryKey === false) {
            return false;
        }

        $expected = base64_encode(hash_hmac('sha256', $signingString, $binaryKey, true));

        return hash_equals($expected, $provided);
    }
}
