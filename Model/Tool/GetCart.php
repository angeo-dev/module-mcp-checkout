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
use Angeo\McpServer\Api\ToolAnnotationsInterface;
use Magento\Store\Api\Data\StoreInterface;
use Psr\Log\LoggerInterface;

class GetCart extends AbstractTool implements ToolAnnotationsInterface
{
    public function __construct(
        Config $config,
        LoggerInterface $logger,
        private readonly CartResolver $cartResolver,
        private readonly CartFormatter $cartFormatter
    ) {
        parent::__construct($config, $logger);
    }

    public function getName(): string
    {
        return 'get_cart';
    }

    /**
     * MCP ToolAnnotations: pure read of cart state, closed commerce domain.
     */
    public function getAnnotations(): array
    {
        return ['readOnlyHint' => true, 'openWorldHint' => false];
    }

    public function getDescription(): string
    {
        return 'Get the current contents and totals of a guest cart: line items with SKU, name, '
            . 'quantity and price, plus subtotal and grand total. Use this to verify the cart '
            . 'before proceeding to shipping and payment.';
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
        ];
    }

    protected function doExecute(array $args, StoreInterface $store): array
    {
        $quote = $this->cartResolver->getQuoteByMaskedId((string)$args['cart_id']);

        return [
            'cart' => $this->cartFormatter->format($quote),
        ];
    }
}
