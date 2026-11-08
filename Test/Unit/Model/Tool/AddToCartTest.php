<?php
/**
 * Copyright (c) Angeo (angeo.dev). All rights reserved.
 * See LICENSE for license details.
 */
declare(strict_types=1);

namespace Angeo\McpCheckout\Test\Unit\Model\Tool;

use Angeo\McpCheckout\Model\CartFormatter;
use Angeo\McpCheckout\Model\CartResolver;
use Angeo\McpCheckout\Model\Config;
use Angeo\McpCheckout\Model\GuardrailValidator;
use Angeo\McpCheckout\Model\Tool\AddToCart;
use Angeo\McpCheckout\Test\Unit\Fixture\FakeQuote;
use Magento\Catalog\Api\Data\ProductInterface;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\ConfigurableProduct\Model\Product\Type\Configurable;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Api\Data\CartItemInterface;
use Magento\Quote\Api\Data\CartItemInterfaceFactory;
use Magento\Quote\Api\GuestCartItemRepositoryInterface;
use Magento\Store\Api\Data\StoreInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

require_once dirname(__DIR__, 2) . '/Fixture/GeneratedFactories.php';

class AddToCartTest extends TestCase
{
    /** @var array<int, object> */
    private array $lines = [];

    /** @var GuestCartItemRepositoryInterface&MockObject */
    private $items;

    /** @var CartRepositoryInterface&MockObject */
    private $carts;

    /** @var GuardrailValidator&MockObject */
    private $validator;

    protected function setUp(): void
    {
        $this->items = $this->createMock(GuestCartItemRepositoryInterface::class);
        $this->carts = $this->createMock(CartRepositoryInterface::class);
        $this->validator = $this->createMock(GuardrailValidator::class);
    }

    private function line(int $id, string $sku, float $qty): object
    {
        return new class ($id, $sku, $qty) {
            public function __construct(private int $id, private string $sku, public float $qty)
            {
            }

            public function getItemId(): int
            {
                return $this->id;
            }

            public function getSku(): string
            {
                return $this->sku;
            }

            public function getQty(): float
            {
                return $this->qty;
            }

            public function setQty(float $qty): void
            {
                $this->qty = $qty;
            }

            public function getChildren(): array
            {
                return [];
            }

            public function getName(): string
            {
                return $this->sku;
            }

            public function getPrice(): float
            {
                return 1.0;
            }

            public function getRowTotal(): float
            {
                return $this->qty;
            }
        };
    }

    /**
     * @param array<string, mixed> $arguments
     * @return array<string, mixed>
     */
    private function call(array $arguments): array
    {
        $test = $this;
        $quote = new class ($test) extends FakeQuote {
            public function __construct(private AddToCartTest $owner)
            {
                parent::__construct();
            }

            public function getAllVisibleItems()
            {
                return $this->owner->currentLines();
            }

            public function collectTotals()
            {
                return $this;
            }
        };

        $resolver = $this->createMock(CartResolver::class);
        $resolver->method('getQuoteByMaskedId')->willReturn($quote);

        $config = $this->createMock(Config::class);
        $config->method('isEnabled')->willReturn(true);
        $config->method('getMaxQtyPerItem')->willReturn(5);
        $config->method('getMaxCartItems')->willReturn(10);

        $product = $this->createMock(ProductInterface::class);
        $product->method('getTypeId')->willReturn('simple');
        $product->method('getId')->willReturn(1);
        $products = $this->createMock(ProductRepositoryInterface::class);
        $products->method('get')->willReturn($product);

        $configurable = $this->createMock(Configurable::class);
        $configurable->method('getParentIdsByChild')->willReturn([]);

        $itemFactory = $this->createMock(CartItemInterfaceFactory::class);
        $itemFactory->method('create')->willReturn($this->createMock(CartItemInterface::class));

        $tool = new AddToCart(
            $config,
            $this->createMock(LoggerInterface::class),
            $this->items,
            $itemFactory,
            $resolver,
            new CartFormatter(),
            $this->validator,
            $products,
            $configurable,
            $this->carts
        );

        return $tool->execute($arguments, $this->createConfiguredMock(StoreInterface::class, ['getId' => 1]));
    }

    /**
     * @return array<int, object>
     */
    public function currentLines(): array
    {
        return $this->lines;
    }

    private function capBreachedAfterTheAdd(): void
    {
        $this->validator->method('assertOrderTotal')->willThrowException(new \InvalidArgumentException('over the cap'));
    }

    public function testQuantityOverTheCapChangesNothing(): void
    {
        $this->items->expects($this->never())->method('save');

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('exceeds the per-item limit');

        $this->call(['cart_id' => 'abc', 'sku' => 'A', 'qty' => 500]);
    }

    public function testAddingToAnExistingLinePastTheCapChangesNothing(): void
    {
        $this->lines = [$this->line(10, 'A', 3.0)];
        $this->items->expects($this->never())->method('save');

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('already contains');

        $this->call(['cart_id' => 'abc', 'sku' => 'A', 'qty' => 3]);
    }

    public function testResultIsCheckedAfterTheAdd(): void
    {
        $this->validator->expects($this->once())->method('assertItemLimits');
        $this->validator->expects($this->once())->method('assertOrderTotal');

        $this->call(['cart_id' => 'abc', 'sku' => 'A', 'qty' => 1]);
    }

    /**
     * Until 2.1.3 this deleted the whole line, with the unit the shopper already had.
     */
    public function testBreachOnAnExistingLineRestoresItsQuantity(): void
    {
        $existing = $this->line(10, 'A', 1.0);
        $this->lines = [$existing];
        $this->items->method('save')->willReturnCallback(function () use ($existing) {
            $existing->setQty(2.0);

            return $this->createMock(CartItemInterface::class);
        });
        $this->capBreachedAfterTheAdd();
        $this->items->expects($this->never())->method('deleteById');
        $this->carts->expects($this->once())->method('save');

        try {
            $this->call(['cart_id' => 'abc', 'sku' => 'A', 'qty' => 1]);
            $this->fail('The add must be refused');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('was not added', $e->getMessage());
        }

        $this->assertSame(1.0, $existing->qty);
    }

    public function testBreachOnANewLineRemovesOnlyThatLine(): void
    {
        $existing = $this->line(10, 'B', 2.0);
        $this->lines = [$existing];
        $this->items->method('save')->willReturnCallback(function () {
            $this->lines[] = $this->line(11, 'A', 1.0);

            return $this->createMock(CartItemInterface::class);
        });
        $this->capBreachedAfterTheAdd();
        $this->items->expects($this->once())->method('deleteById')->with('abc', 11);

        $this->expectException(\InvalidArgumentException::class);

        $this->call(['cart_id' => 'abc', 'sku' => 'A', 'qty' => 1]);
    }

    /**
     * The add merged into a line the SKU does not match, as a configurable added by
     * parent SKU does. Until 2.1.3 the last line in the cart was deleted, whatever it was.
     */
    public function testBreachWithAnUnmatchedSkuLeavesOtherLinesAlone(): void
    {
        $merged = $this->line(10, 'SHIRT-M', 3.0);
        $other = $this->line(11, 'BAG', 1.0);
        $this->lines = [$merged, $other];
        $this->items->method('save')->willReturnCallback(function () use ($merged) {
            $merged->setQty(4.0);

            return $this->createMock(CartItemInterface::class);
        });
        $this->capBreachedAfterTheAdd();
        $this->items->expects($this->never())->method('deleteById');

        try {
            $this->call(['cart_id' => 'abc', 'sku' => 'SHIRT', 'qty' => 1]);
            $this->fail('The add must be refused');
        } catch (\InvalidArgumentException $e) {
            $this->assertSame(3.0, $merged->qty);
            $this->assertSame(1.0, $other->qty);
        }
    }
}
