<?php
/**
 * Copyright (c) Angeo (angeo.dev). All rights reserved.
 * See LICENSE for license details.
 */
declare(strict_types=1);

namespace Angeo\McpCheckout\Model\PayLink;

use Angeo\McpCheckout\Api\PaymentLinkProviderInterface;

/**
 * DI-extensible pool of payment-link providers, mirroring the ToolRegistry
 * pattern from Angeo_McpServer: third-party modules can register additional
 * PSP adapters via di.xml without touching this module.
 */
class ProviderPool
{
    /**
     * @param PaymentLinkProviderInterface[] $providers keyed by provider code
     */
    public function __construct(
        private readonly array $providers = []
    ) {
        foreach ($providers as $code => $provider) {
            if (!$provider instanceof PaymentLinkProviderInterface) {
                throw new \InvalidArgumentException(sprintf(
                    'Payment link provider "%s" must implement PaymentLinkProviderInterface.',
                    (string)$code
                ));
            }
        }
    }

    public function get(string $code): PaymentLinkProviderInterface
    {
        if (!isset($this->providers[$code])) {
            throw new \RuntimeException(sprintf(
                'Payment link provider "%s" is not registered. Available: %s.',
                $code,
                implode(', ', array_keys($this->providers)) ?: '(none)'
            ));
        }

        return $this->providers[$code];
    }
}
