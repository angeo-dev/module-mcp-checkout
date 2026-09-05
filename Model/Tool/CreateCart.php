<?php
/**
 * Copyright (c) Angeo (angeo.dev). All rights reserved.
 * See LICENSE for license details.
 */
declare(strict_types=1);

namespace Angeo\McpCheckout\Model\Tool;

use Angeo\McpCheckout\Model\Config;
use Angeo\McpServer\Api\ToolAnnotationsInterface;
use Magento\Quote\Api\GuestCartManagementInterface;
use Magento\Store\Api\Data\StoreInterface;
use Psr\Log\LoggerInterface;

class CreateCart extends AbstractTool implements ToolAnnotationsInterface
{
    public function __construct(
        Config $config,
        LoggerInterface $logger,
        private readonly GuestCartManagementInterface $guestCartManagement
    ) {
        parent::__construct($config, $logger);
    }

    public function getName(): string
    {
        return 'create_cart';
    }

    /**
     * MCP ToolAnnotations: creates state (a new empty quote), so not
     * read-only; nothing is overwritten or lost (not destructive); each call
     * creates ANOTHER cart, so explicitly NOT idempotent — clients should not
     * blind-retry this on timeout without checking for an existing cart id.
     */
    public function getAnnotations(): array
    {
        return [
            'readOnlyHint' => false,
            'destructiveHint' => false,
            'idempotentHint' => false,
            'openWorldHint' => false,
        ];
    }

    public function getDescription(): string
    {
        return 'Create a new, empty guest shopping cart. Returns a cart_id that every other cart '
            . 'and checkout tool requires. Always call this once at the start of a purchase flow '
            . 'and reuse the same cart_id for all subsequent calls.';
    }

    public function getInputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => new \stdClass(),
            'required' => [],
        ];
    }

    protected function doExecute(array $args, StoreInterface $store): array
    {
        $cartId = $this->guestCartManagement->createEmptyCart();

        return [
            'cart_id' => $cartId,
            'currency' => (string)$store->getCurrentCurrencyCode(),
            'store_code' => (string)$store->getCode(),
            'next_step' => 'Add products with add_to_cart using this cart_id.',
        ];
    }
}
