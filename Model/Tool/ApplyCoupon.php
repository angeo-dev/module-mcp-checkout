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

class ApplyCoupon extends AbstractTool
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
        return 'apply_coupon';
    }

    public function getDescription(): string
    {
        return 'Apply a coupon (discount) code to a guest cart. A cart holds one code, so this replaces any code already applied.'
            . "\n\n"
            . 'USE THIS when the user gives you a coupon or discount code. Only use a code the user gave you; never guess or try codes. '
            . 'Returns the updated cart: coupon_code, discount and grand_total show what the code did. Fails with a clear message if the code is not valid for this cart. '
            . 'If the user already confirmed a total, show them the new one before place_order.';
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
                'coupon_code' => [
                    'type' => 'string',
                    'description' => 'The coupon code exactly as the user gave it.',
                ],
            ],
            'required' => ['cart_id', 'coupon_code'],
            'additionalProperties' => false,
        ];
    }

    protected function doExecute(array $args, StoreInterface $store): array
    {
        $cartId = (string)$args['cart_id'];
        $storeId = (int)$store->getId();
        $quote = $this->cartResolver->getQuoteByMaskedId($cartId, $storeId);

        if (!$quote->getItemsCount()) {
            throw new \InvalidArgumentException(
                'The cart is empty. Add a product with add_to_cart before applying a coupon.'
            );
        }

        $code = trim((string)$args['coupon_code']);
        if ($code === '') {
            throw new \InvalidArgumentException('Missing required argument: "coupon_code".');
        }

        $quoteId = (int)$quote->getId();
        $previous = (string)$this->couponManagement->get($quoteId);

        try {
            $this->couponManagement->set($quoteId, $code);
        } catch (\Exception $e) {
            $this->restore($quoteId, $previous);
            throw $e;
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
            'title'           => 'Apply coupon code',
            'readOnlyHint'    => false,
            'destructiveHint' => false,
            'idempotentHint'  => true,
            'openWorldHint'   => false,
        ];
    }

    /**
     * Magento saves the cart before it rejects a code, which drops the code
     * already applied. Put that code back so a failed attempt changes nothing.
     */
    private function restore(int $quoteId, string $previous): void
    {
        if ($previous === '') {
            return;
        }
        try {
            $this->couponManagement->set($quoteId, $previous);
        } catch (\Exception $e) {
            $this->logger->warning(sprintf(
                '[Angeo_McpCheckout] Could not restore coupon code on quote %d: %s',
                $quoteId,
                $e->getMessage()
            ));
        }
    }
}
