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
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\ConfigurableProduct\Model\Product\Type\Configurable;
use Magento\Framework\DataObject;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\GroupedProduct\Model\Product\Type\Grouped;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Api\Data\CartItemInterfaceFactory;
use Magento\Quote\Api\GuestCartItemRepositoryInterface;
use Magento\Store\Api\Data\StoreInterface;
use Psr\Log\LoggerInterface;

class AddToCart extends AbstractTool implements ToolAnnotationsInterface
{
    public function __construct(
        Config $config,
        LoggerInterface $logger,
        private readonly GuestCartItemRepositoryInterface $guestCartItemRepository,
        private readonly CartItemInterfaceFactory $cartItemFactory,
        private readonly CartResolver $cartResolver,
        private readonly CartFormatter $cartFormatter,
        private readonly ProductRepositoryInterface $productRepository,
        private readonly Configurable $configurableType,
        private readonly CartRepositoryInterface $cartRepository
    ) {
        parent::__construct($config, $logger);
    }

    public function getName(): string
    {
        return 'add_to_cart';
    }

    /**
     * MCP ToolAnnotations: mutates the cart (not read-only) but destroys
     * nothing (not destructive); repeating the call adds MORE quantity, so
     * NOT idempotent.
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
        return 'Add a product to an existing guest cart by SKU (use the sku field from '
            . 'search_products or get_product). Supports simple, virtual, and configurable '
            . 'products. For configurable products either pass the exact variant SKU directly, '
            . 'or pass the parent SKU plus the "options" object (attribute code to option label, '
            . 'e.g. {"size": "M", "color": "Blue"}); if options are missing, the error lists the '
            . 'required attributes and available values. Grouped products cannot be added as one '
            . 'unit — the error lists their component SKUs to add individually. Bundle and '
            . 'downloadable products are not supported. Returns the updated cart summary. Fails '
            . 'with a clear message if the SKU does not exist, is out of stock, or if adding it '
            . 'would exceed the store\'s per-item quantity, cart size, or maximum order total limits.';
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
                'sku' => [
                    'type' => 'string',
                    'description' => 'Exact product SKU from search_products / get_product results. '
                        . 'For configurable products this may be either the specific variant SKU '
                        . 'or the parent SKU (then "options" is required).',
                ],
                'qty' => [
                    'type' => 'integer',
                    'description' => 'Quantity to add. Defaults to 1.',
                    'minimum' => 1,
                    'default' => 1,
                ],
                'options' => [
                    'type' => 'object',
                    'description' => 'For configurable parent SKUs only: map of attribute code to '
                        . 'the desired option label or option id, e.g. {"size": "M", "color": "Blue"}. '
                        . 'Ignored for other product types.',
                    'additionalProperties' => ['type' => ['string', 'integer']],
                ],
            ],
            'required' => ['cart_id', 'sku'],
        ];
    }

    protected function doExecute(array $args, StoreInterface $store): array
    {
        $storeId = (int)$store->getId();
        $cartId = (string)$args['cart_id'];
        $sku = trim((string)$args['sku']);
        $qty = max(1, (int)($args['qty'] ?? 1));
        $options = is_array($args['options'] ?? null) ? $args['options'] : [];

        $maxQty = $this->config->getMaxQtyPerItem($storeId);
        if ($qty > $maxQty) {
            throw new \InvalidArgumentException(sprintf(
                'Quantity %d exceeds the per-item limit of %d for agent orders.',
                $qty,
                $maxQty
            ));
        }

        $quote = $this->cartResolver->getQuoteByMaskedId($cartId);

        $maxItems = $this->config->getMaxCartItems($storeId);
        if (count($quote->getAllVisibleItems()) >= $maxItems) {
            throw new \InvalidArgumentException(sprintf(
                'The cart already contains the maximum of %d line items allowed for agent orders.',
                $maxItems
            ));
        }

        try {
            $product = $this->productRepository->get($sku, false, $storeId);
        } catch (NoSuchEntityException $e) {
            throw new \InvalidArgumentException(sprintf(
                'No product exists with SKU "%s". Use search_products to find valid SKUs.',
                $sku
            ));
        }

        // Type dispatch. Each branch either adds to the quote or throws an
        // agent-actionable InvalidArgumentException.
        switch ($product->getTypeId()) {
            case 'simple':
            case 'virtual':
                $parentIds = $this->configurableType->getParentIdsByChild((int)$product->getId());
                if ($parentIds !== []) {
                    // Variant of a configurable: buy through the parent with
                    // super_attribute so the cart line reflects the
                    // configurable selection (correct pricing and display).
                    $this->addConfigurableByChild($quote, (int)$parentIds[0], $product, $qty, $storeId);
                } else {
                    $this->addSimple($cartId, $sku, $qty);
                }
                break;

            case Configurable::TYPE_CODE:
                $this->addConfigurableByOptions($quote, $product, $options, $qty);
                break;

            case Grouped::TYPE_CODE:
                throw new \InvalidArgumentException($this->buildGroupedGuidance($product));

            default:
                throw new \InvalidArgumentException(sprintf(
                    'Product "%s" is a %s product, which cannot be added by this tool in the current '
                    . 'release (supported: simple, virtual, configurable). Choose a supported product.',
                    $sku,
                    $product->getTypeId()
                ));
        }

        // Re-load with fresh totals and enforce the order-total cap. If the cap
        // is breached, roll the add back so the cart never enters a state that
        // place_order would reject anyway.
        $quote = $this->cartResolver->getQuoteByMaskedId($cartId);
        $maxTotal = $this->config->getMaxOrderTotal($storeId);
        if ($maxTotal > 0 && (float)$quote->getGrandTotal() > $maxTotal) {
            $this->rollBackLastAdd($cartId, $sku);

            throw new \InvalidArgumentException(sprintf(
                'Adding "%s" (qty %d) would push the order total above the %s %s limit for agent '
                . 'orders. The item was not added. Choose a cheaper alternative or reduce quantities.',
                $sku,
                $qty,
                number_format($maxTotal, 2),
                (string)$quote->getQuoteCurrencyCode()
            ));
        }

        return [
            'added' => ['sku' => $sku, 'qty' => $qty],
            'cart' => $this->cartFormatter->format($quote),
            'next_step' => 'Add more items, or call get_shipping_methods when the cart is complete.',
        ];
    }

    /**
     * Plain simple/virtual product: the repository path validates stock,
     * status, and website assignment for guest carts.
     */
    private function addSimple(string $cartId, string $sku, int $qty): void
    {
        $cartItem = $this->cartItemFactory->create();
        $cartItem->setQuoteId($cartId);
        $cartItem->setSku($sku);
        $cartItem->setQty($qty);

        $this->guestCartItemRepository->save($cartItem);
    }

    /**
     * Configurable bought via a specific variant SKU: derive super_attribute
     * from the child's own attribute values and add the PARENT with that
     * buyRequest, exactly as storefront checkout would.
     */
    private function addConfigurableByChild(
        \Magento\Quote\Model\Quote $quote,
        int $parentId,
        \Magento\Catalog\Api\Data\ProductInterface $child,
        int $qty,
        int $storeId
    ): void {
        $parent = $this->productRepository->getById($parentId, false, $storeId);

        $superAttribute = [];
        foreach ($this->configurableType->getConfigurableAttributes($parent) as $attribute) {
            $productAttribute = $attribute->getProductAttribute();
            if ($productAttribute === null) {
                continue;
            }
            $value = $child->getData($productAttribute->getAttributeCode());
            if ($value === null) {
                throw new \InvalidArgumentException(sprintf(
                    'Variant "%s" is missing a value for configurable attribute "%s"; it cannot be '
                    . 'added. Report this SKU to the store.',
                    (string)$child->getSku(),
                    (string)$productAttribute->getAttributeCode()
                ));
            }
            $superAttribute[(int)$productAttribute->getId()] = (int)$value;
        }

        $this->addWithBuyRequest($quote, $parent, $superAttribute, $qty);
    }

    /**
     * Configurable bought via the parent SKU + options map. Labels and ids are
     * both accepted; unknown or incomplete selections throw with the full list
     * of required attributes and available values, so the agent can self-correct
     * in one round-trip.
     */
    private function addConfigurableByOptions(
        \Magento\Quote\Model\Quote $quote,
        \Magento\Catalog\Api\Data\ProductInterface $parent,
        array $options,
        int $qty
    ): void {
        $superAttribute = [];
        $catalog = [];

        foreach ($this->configurableType->getConfigurableAttributes($parent) as $attribute) {
            $productAttribute = $attribute->getProductAttribute();
            if ($productAttribute === null) {
                continue;
            }
            $code = (string)$productAttribute->getAttributeCode();
            $valuesByLabel = [];
            foreach ($attribute->getOptions() ?? [] as $option) {
                $valuesByLabel[mb_strtolower((string)$option['label'])] = (int)$option['value_index'];
            }
            $catalog[$code] = $valuesByLabel;

            $requested = $options[$code] ?? null;
            if ($requested === null) {
                continue; // reported below with the full catalog
            }

            $requestedNormalized = mb_strtolower(trim((string)$requested));
            if (isset($valuesByLabel[$requestedNormalized])) {
                $superAttribute[(int)$productAttribute->getId()] = $valuesByLabel[$requestedNormalized];
            } elseif (in_array((int)$requested, $valuesByLabel, true)) {
                $superAttribute[(int)$productAttribute->getId()] = (int)$requested;
            }
        }

        if (count($superAttribute) !== count($catalog)) {
            throw new \InvalidArgumentException(sprintf(
                'Configurable product "%s" requires a choice for every attribute. Required options: %s. '
                . 'Pass them via the "options" argument, e.g. {"%s": "..."} — or pass the exact variant '
                . 'SKU instead.',
                (string)$parent->getSku(),
                $this->describeOptionCatalog($catalog),
                implode('": "...", "', array_keys($catalog))
            ));
        }

        $this->addWithBuyRequest($quote, $parent, $superAttribute, $qty);
    }

    /**
     * @param array<int, int> $superAttribute attribute_id => value_index
     */
    private function addWithBuyRequest(
        \Magento\Quote\Model\Quote $quote,
        \Magento\Catalog\Api\Data\ProductInterface $parent,
        array $superAttribute,
        int $qty
    ): void {
        $buyRequest = new DataObject([
            'qty' => $qty,
            'super_attribute' => $superAttribute,
        ]);

        // addProduct returns a string error message instead of throwing for
        // recoverable problems (e.g. selection out of stock) — normalize.
        $result = $quote->addProduct($parent, $buyRequest);
        if (is_string($result)) {
            throw new \InvalidArgumentException(sprintf(
                'Could not add "%s": %s',
                (string)$parent->getSku(),
                $result
            ));
        }

        $quote->collectTotals();
        $this->cartRepository->save($quote);
    }

    /**
     * Grouped products are a display construct — the purchasable units are the
     * associated simples. Tell the agent exactly what to add instead.
     */
    private function buildGroupedGuidance(\Magento\Catalog\Api\Data\ProductInterface $product): string
    {
        $children = [];
        $typeInstance = $product->getTypeInstance();
        if ($typeInstance instanceof Grouped) {
            foreach ($typeInstance->getAssociatedProducts($product) as $child) {
                $children[] = (string)$child->getSku();
            }
        }

        return sprintf(
            '"%s" is a grouped product — it is a display bundle, not a purchasable unit. '
            . 'Add its component products individually instead%s.',
            (string)$product->getSku(),
            $children !== [] ? ': ' . implode(', ', array_slice($children, 0, 20)) : ''
        );
    }

    /**
     * @param array<string, array<string, int>> $catalog code => [label => value]
     */
    private function describeOptionCatalog(array $catalog): string
    {
        $parts = [];
        foreach ($catalog as $code => $values) {
            $parts[] = sprintf('%s (%s)', $code, implode(' | ', array_keys($values)));
        }

        return implode('; ', $parts);
    }

    /**
     * Rolls back the most recently added line for the given SKU after a
     * total-cap breach (covers both the repository path and the buyRequest
     * path, where the visible line may carry the parent SKU).
     */
    private function rollBackLastAdd(string $cartId, string $sku): void
    {
        $quote = $this->cartResolver->getQuoteByMaskedId($cartId);
        $lastMatch = null;
        foreach ($quote->getAllVisibleItems() as $item) {
            if ((string)$item->getSku() === $sku || str_starts_with($sku, (string)$item->getSku())) {
                $lastMatch = $item;
            }
        }
        if ($lastMatch === null) {
            $items = $quote->getAllVisibleItems();
            $lastMatch = end($items) ?: null;
        }
        if ($lastMatch !== null) {
            $this->guestCartItemRepository->deleteById($cartId, (int)$lastMatch->getItemId());
        }
    }
}
