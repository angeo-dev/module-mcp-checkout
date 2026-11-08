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
use Angeo\McpCheckout\Model\GuardrailValidator;
use Magento\Catalog\Api\Data\ProductInterface;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\ConfigurableProduct\Model\Product\Type\Configurable;
use Magento\Framework\DataObject;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\GroupedProduct\Model\Product\Type\Grouped;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Api\Data\CartInterface;
use Magento\Quote\Api\Data\CartItemInterfaceFactory;
use Magento\Quote\Api\GuestCartItemRepositoryInterface;
use Magento\Store\Api\Data\StoreInterface;
use Psr\Log\LoggerInterface;

/**
 * Adds a product to an agent cart.
 *
 * Two things are happening here and they are worth separating.
 *
 * PRODUCT TYPES (2.0.0). Simple, virtual and configurable products are
 * supported. A configurable can be bought either by its exact variant SKU — in
 * which case the parent is added with a derived super_attribute buy request, so
 * the cart line shows a proper configurable selection — or by the parent SKU
 * plus an options map. Grouped products fail with the component SKUs to add
 * instead; bundle and downloadable are out of scope.
 *
 * LIMITS (1.1.0). The pre-checks below produce a good message before the cart is
 * touched, but they are not the enforcement point. After the add, the resulting
 * cart is validated with GuardrailValidator — resulting quantity, line-item
 * count, and the order total in BASE currency — and an over-cap add is rolled
 * back. Validating the result rather than the increment is what stops repeated
 * calls stacking past the per-item cap, and it covers the configurable paths
 * where the line item's SKU is not the SKU that was requested.
 */
class AddToCart extends AbstractTool
{
    public function __construct(
        Config $config,
        LoggerInterface $logger,
        private readonly GuestCartItemRepositoryInterface $guestCartItemRepository,
        private readonly CartItemInterfaceFactory $cartItemFactory,
        private readonly CartResolver $cartResolver,
        private readonly CartFormatter $cartFormatter,
        private readonly GuardrailValidator $guardrailValidator,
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

    public function getDescription(): string
    {
        return 'Add a product to an existing guest cart by SKU, using the sku field from search_products or get_product.'
            . "\n\n"
            . 'USE THIS when the user wants to buy something or add it to their cart. For configurable products (clothing with sizes and colours), first call get_product to see the variants, then add the specific variant SKU the user chose — if they have not chosen yet, ask which size and colour before calling this. Alternatively pass the parent SKU plus an "options" map such as {"size": "M", "color": "Blue"}; if the selection is incomplete the error lists every required attribute and its available values, so you can correct it in one more call.'
            . "\n\n"
            . 'Grouped products cannot be added as a single unit — the error lists their component SKUs to add individually. Bundle and downloadable products are not supported.'
            . "\n\n"
            . 'Returns the updated cart with line items and totals. Fails with a clear message if the SKU does not exist, is out of stock, or if adding it would exceed the store\'s order limits.';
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
            // The additionalProperties inside "options" is that map's value
            // schema, not this one: the root still has to refuse unknown
            // arguments of its own.
            'additionalProperties' => false,
        ];
    }

    protected function doExecute(array $args, StoreInterface $store): array
    {
        $storeId = (int)$store->getId();
        $cartId = (string)$args['cart_id'];
        $sku = trim((string)$args['sku']);
        $qty = max(1, (int)($args['qty'] ?? 1));
        $options = is_array($args['options'] ?? null) ? $args['options'] : [];

        $quote = $this->cartResolver->getQuoteByMaskedId($cartId, $storeId);
        $linesBefore = $this->lineQuantities($quote);

        $maxQty = $this->config->getMaxQtyPerItem($storeId);
        if ($qty > $maxQty) {
            throw new \InvalidArgumentException(sprintf(
                'Quantity %d exceeds the per-item limit of %d for agent orders.',
                $qty,
                $maxQty
            ));
        }

        // Best-effort pre-check so the common case gets a message before the
        // cart is mutated. Magento merges same-SKU additions into one line and
        // sums the quantity, so the increment alone says nothing about the cap.
        // The authoritative check runs on the resulting cart further down.
        $existingQty = $this->existingQtyForSku($quote, $sku);
        if ($existingQty + $qty > $maxQty) {
            throw new \InvalidArgumentException(sprintf(
                'The cart already contains %s × "%s"; adding %d more would exceed the per-item limit '
                . 'of %d for agent orders.',
                $this->formatQty($existingQty),
                $sku,
                $qty,
                $maxQty
            ));
        }

        $maxItems = $this->config->getMaxCartItems($storeId);
        if ($existingQty === 0.0 && count($quote->getAllVisibleItems()) >= $maxItems) {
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

        // Authoritative check, against the cart as it now stands: resulting
        // quantities, line-item count, and the order total in base currency.
        // If anything is over, roll the add back so the cart never sits in a
        // state place_order would reject anyway.
        $quote = $this->cartResolver->getQuoteByMaskedId($cartId, $storeId);
        try {
            $this->guardrailValidator->assertItemLimits($quote, $storeId);
            $this->guardrailValidator->assertOrderTotal($quote, $storeId);
        } catch (\InvalidArgumentException $capBreached) {
            $this->restoreCart($cartId, $storeId, $linesBefore, $sku);

            throw new \InvalidArgumentException(sprintf(
                'Adding "%s" (qty %d) would push the cart past the limits for agent orders. '
                . 'The item was not added. Choose a cheaper alternative or reduce quantities. (%s)',
                $sku,
                $qty,
                $capBreached->getMessage()
            ), 0, $capBreached);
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
        CartInterface $quote,
        int $parentId,
        ProductInterface $child,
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
     *
     * @param array<string, mixed> $options
     */
    private function addConfigurableByOptions(
        CartInterface $quote,
        ProductInterface $parent,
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
        CartInterface $quote,
        ProductInterface $parent,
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
    private function buildGroupedGuidance(ProductInterface $product): string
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
     * Quantity already in the cart for this SKU. Matches the line item's own SKU
     * and, for configurables added through a buy request, the SKU recorded on
     * the chosen child product.
     */
    private function existingQtyForSku(CartInterface $quote, string $sku): float
    {
        foreach ($quote->getAllVisibleItems() as $item) {
            if ((string)$item->getSku() === $sku) {
                return (float)$item->getQty();
            }
            foreach ($item->getChildren() ?? [] as $child) {
                if ((string)$child->getSku() === $sku) {
                    return (float)$item->getQty();
                }
            }
        }

        return 0.0;
    }

    /**
     * @return array<int, float> item id => quantity
     */
    private function lineQuantities(CartInterface $quote): array
    {
        $lines = [];
        foreach ($quote->getAllVisibleItems() as $item) {
            $lines[(int)$item->getItemId()] = (float)$item->getQty();
        }

        return $lines;
    }

    /**
     * Puts the cart back as it was before an over-cap add.
     *
     * Until 2.1.3 this deleted one line. When the add merged into an existing line,
     * the shopper lost the units they already had. When the requested SKU matched
     * no line, as with a configurable added by parent SKU, an unrelated line was
     * deleted instead.
     *
     * @param array<int, float> $linesBefore item id => quantity
     */
    private function restoreCart(string $cartId, int $storeId, array $linesBefore, string $sku): void
    {
        try {
            $quote = $this->cartResolver->getQuoteByMaskedId($cartId, $storeId);

            $changed = false;
            $newLines = [];
            foreach ($quote->getAllVisibleItems() as $item) {
                $itemId = (int)$item->getItemId();
                if (!isset($linesBefore[$itemId])) {
                    $newLines[] = $itemId;
                } elseif ((float)$item->getQty() !== $linesBefore[$itemId]) {
                    $item->setQty($linesBefore[$itemId]);
                    $changed = true;
                }
            }

            if ($changed) {
                $quote->collectTotals();
                $this->cartRepository->save($quote);
            }

            foreach ($newLines as $itemId) {
                $this->guestCartItemRepository->deleteById($cartId, $itemId);
            }
        } catch (\Throwable $rollbackFailed) {
            // The caps still hold at place_order and in the guardrail plugin, so
            // nothing unsafe can result — but the cart is now in a state the
            // agent cannot explain. Make it findable.
            $this->logger->error(sprintf(
                '[Angeo_McpCheckout] Could not roll back over-cap addition of "%s" on cart %s: %s',
                $sku,
                $cartId,
                $rollbackFailed->getMessage()
            ), ['exception' => $rollbackFailed]);
        }
    }

    private function formatQty(float $qty): string
    {
        return rtrim(rtrim(number_format($qty, 2, '.', ''), '0'), '.');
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
            'title'           => 'Add item to cart',
            'readOnlyHint'    => false,
            'destructiveHint' => false,
            'idempotentHint'  => false,
            'openWorldHint'   => false,
        ];
    }
}
