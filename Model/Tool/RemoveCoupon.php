<?php
/**
 * Copyright (c) Angeo (angeo.dev). All rights reserved.
 * See LICENSE for license details.
 */
declare(strict_types=1);

namespace Angeo\McpCheckout\Model\Tool;

use Angeo\McpCheckout\Model\CartFormatter;
use Angeo\McpCheckout\Model\CartResolver;
use Angeo\McpCheckout\Model\Config;
use Magento\Quote\Api\CouponManagementInterface;
use Magento\Store\Api\Data\StoreInterface;
use Psr\Log\LoggerInterface;

class RemoveCoupon extends AbstractTool
{
    public function __construct(
        Config $config,
        LoggerInterface $logger,
        private readonly CartResolver $cartResolver,
        private readonly CartFormatter $cartFormatter,
        private readonly CouponManagementInterface $couponManagement
    ) {
        parent::__construct($config, $logger);
    }

    public function getName(): string
    {
        return 'remove_coupon';
    }

    public function getDescription(): string
    {
        return 'Remove the coupon code from a guest cart.'
            . "\n\n"
            . 'USE THIS when the user wants to drop a code. Returns the updated cart with its totals; '
            . 'a cart without a code is returned unchanged.';
    }

    public function getInputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'cart_id' => [
                    'type' => 'string',
                    'description' => 'Cart ID returned by create_cart.',
                ],
            ],
            'required' => ['cart_id'],
            'additionalProperties' => false,
        ];
    }

    protected function doExecute(array $args, StoreInterface $store): array
    {
        $cartId = (string)$args['cart_id'];
        $storeId = (int)$store->getId();
        $quoteId = (int)$this->cartResolver->getQuoteByMaskedId($cartId, $storeId)->getId();

        if ((string)$this->couponManagement->get($quoteId) !== '') {
            $this->couponManagement->remove($quoteId);
        }

        return [
            'cart' => $this->cartFormatter->format($this->cartResolver->getQuoteByMaskedId($cartId, $storeId)),
        ];
    }

    /**
     * MCP behavioural hints. These MUST match actual behaviour — Anthropic's
     * Software Directory Policy requires descriptions and hints to reflect what
     * the tool really does, and clients use destructiveHint to decide whether to
     * ask the user for confirmation.
     */
    public function getAnnotations(): array
    {
        return [
            'title'           => 'Remove coupon code',
            'readOnlyHint'    => false,
            'destructiveHint' => false,
            'idempotentHint'  => true,
            'openWorldHint'   => false,
        ];
    }
}
