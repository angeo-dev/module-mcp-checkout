<?php
/**
 * Copyright (c) Angeo (angeo.dev). All rights reserved.
 * See LICENSE for license details.
 */
declare(strict_types=1);

namespace Angeo\McpCheckout\Test\Unit\Model;

use Angeo\McpCheckout\Model\CartResolver;
use Angeo\McpCheckout\Test\Unit\Fixture\FakeQuote;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Model\MaskedQuoteIdToQuoteIdInterface;
use Magento\Quote\Model\QuoteIdMaskFactory;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__) . '/Fixture/GeneratedFactories.php';

class CartResolverTest extends TestCase
{
    private function resolver(FakeQuote $quote): CartResolver
    {
        $carts = $this->createMock(CartRepositoryInterface::class);
        $carts->method('get')->willReturn($quote);
        $mask = $this->createMock(MaskedQuoteIdToQuoteIdInterface::class);
        $mask->method('execute')->willReturn(5);

        return new CartResolver($this->createMock(QuoteIdMaskFactory::class), $carts, $mask);
    }

    public function testGuestCartOnTheSameStoreResolves(): void
    {
        $quote = new FakeQuote();

        $this->assertSame($quote, $this->resolver($quote)->getQuoteByMaskedId('abc', 1));
    }

    public function testCustomerCartIsRefused(): void
    {
        $this->expectException(NoSuchEntityException::class);

        $quote = new FakeQuote(5, 1.0, 1.0, 'EUR', [], 'NL', 'checkmo', 1, 42);
        $this->resolver($quote)->getQuoteByMaskedId('abc', 1);
    }

    public function testCartFromAnotherStoreIsRefused(): void
    {
        $this->expectException(NoSuchEntityException::class);

        $quote = new FakeQuote(5, 1.0, 1.0, 'EUR', [], 'NL', 'checkmo', 2);
        $this->resolver($quote)->getQuoteByMaskedId('abc', 1);
    }

    public function testOrderedCartCannotBeChanged(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $quote = new FakeQuote(5, 1.0, 1.0, 'EUR', [], 'NL', 'checkmo', 1, 0, false);
        $this->resolver($quote)->getQuoteByMaskedId('abc', 1);
    }

    public function testOrderedCartCanStillBeReadForARetry(): void
    {
        $quote = new FakeQuote(5, 1.0, 1.0, 'EUR', [], 'NL', 'checkmo', 1, 0, false);

        $this->assertSame($quote, $this->resolver($quote)->getQuoteByMaskedId('abc', 1, false));
    }

    public function testUnknownCartIsRefused(): void
    {
        $mask = $this->createMock(MaskedQuoteIdToQuoteIdInterface::class);
        $mask->method('execute')->willThrowException(new NoSuchEntityException());
        $resolver = new CartResolver(
            $this->createMock(QuoteIdMaskFactory::class),
            $this->createMock(CartRepositoryInterface::class),
            $mask
        );

        $this->expectException(NoSuchEntityException::class);
        $this->expectExceptionMessage('Call create_cart first');

        $resolver->getQuoteByMaskedId('nope', 1);
    }
}
