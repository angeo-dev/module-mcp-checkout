<?php
/**
 * Copyright (c) Angeo (angeo.dev). All rights reserved.
 * See LICENSE for license details.
 */
declare(strict_types=1);

namespace Angeo\McpCheckout\Model\PayLink;

use Angeo\McpCheckout\Api\PaymentLinkProviderInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Framework\HTTP\Client\Curl;
use Magento\Store\Model\ScopeInterface;
use Psr\Log\LoggerInterface;

/**
 * Shared plumbing for PSP adapters: encrypted-config access and a thin JSON
 * HTTP helper on top of the framework Curl client (no external SDKs — keeps
 * the module dependency-free and shared-hosting friendly).
 *
 * Error hygiene: PSP error bodies may echo request data; they are logged for
 * the merchant but NEVER propagated to the agent (AbstractTool masks internal
 * errors with a generic message).
 */
abstract class AbstractProvider implements PaymentLinkProviderInterface
{
    private const HTTP_TIMEOUT_SECONDS = 15;

    public function __construct(
        protected readonly ScopeConfigInterface $scopeConfig,
        protected readonly EncryptorInterface $encryptor,
        protected readonly Curl $curl,
        protected readonly LoggerInterface $logger
    ) {
    }

    protected function getSecret(string $path, ?int $storeId): string
    {
        $raw = (string)$this->scopeConfig->getValue($path, ScopeInterface::SCOPE_STORE, $storeId);

        if ($raw === '') {
            throw new \RuntimeException(sprintf(
                '[%s] Missing PSP credential at config path "%s".',
                $this->getCode(),
                $path
            ));
        }

        return $this->encryptor->decrypt($raw);
    }

    protected function getPlain(string $path, ?int $storeId): string
    {
        return (string)$this->scopeConfig->getValue($path, ScopeInterface::SCOPE_STORE, $storeId);
    }

    /**
     * @param array<string, string> $headers
     * @param string|array<string, mixed> $body raw string (form-encoded) or array (JSON-encoded)
     * @return array<string, mixed> decoded JSON response
     */
    protected function postJson(string $url, array $headers, string|array $body): array
    {
        $this->curl->setTimeout(self::HTTP_TIMEOUT_SECONDS);

        if (is_array($body)) {
            $headers['Content-Type'] = 'application/json';
            $payload = json_encode($body, JSON_THROW_ON_ERROR);
        } else {
            $headers['Content-Type'] = $headers['Content-Type'] ?? 'application/x-www-form-urlencoded';
            $payload = $body;
        }

        $this->curl->setHeaders($headers);
        $this->curl->post($url, $payload);

        $status = $this->curl->getStatus();
        $responseBody = (string)$this->curl->getBody();

        if ($status < 200 || $status >= 300) {
            $this->logger->error(sprintf(
                '[Angeo_McpCheckout][%s] PSP call failed: HTTP %d %s',
                $this->getCode(),
                $status,
                // Bodies can contain request echoes; log only for the merchant.
                mb_substr($responseBody, 0, 2000)
            ));

            throw new \RuntimeException(sprintf(
                '%s payment-link API returned HTTP %d.',
                $this->getCode(),
                $status
            ));
        }

        try {
            $decoded = json_decode($responseBody, true, 32, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new \RuntimeException(sprintf(
                '%s payment-link API returned a non-JSON response.',
                $this->getCode()
            ), 0, $e);
        }

        return is_array($decoded) ? $decoded : [];
    }

    protected function getJson(string $url, array $headers): array
    {
        $this->curl->setTimeout(self::HTTP_TIMEOUT_SECONDS);
        $this->curl->setHeaders($headers);
        $this->curl->get($url);

        $status = $this->curl->getStatus();
        if ($status < 200 || $status >= 300) {
            throw new \RuntimeException(sprintf(
                '%s API GET returned HTTP %d.',
                $this->getCode(),
                $status
            ));
        }

        $decoded = json_decode((string)$this->curl->getBody(), true);

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * Major → minor units for PSPs that bill in cents (Stripe, Adyen).
     * LIMITATION: assumes a 2-decimal currency. Zero-decimal currencies (JPY,
     * KRW, ...) are rejected fail-closed rather than mischarged 100x.
     */
    protected function toMinorUnits(float $amount, string $currency): int
    {
        $zeroDecimal = ['JPY', 'KRW', 'VND', 'CLP', 'ISK', 'BIF', 'DJF', 'GNF',
            'KMF', 'MGA', 'PYG', 'RWF', 'UGX', 'VUV', 'XAF', 'XOF', 'XPF'];
        if (in_array(strtoupper($currency), $zeroDecimal, true)) {
            throw new \RuntimeException(sprintf(
                'Currency %s (zero-decimal) is not supported by the pay-by-link adapters in this release.',
                $currency
            ));
        }

        return (int)round($amount * 100);
    }
}
