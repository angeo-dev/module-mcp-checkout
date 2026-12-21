<?php
/**
 * Copyright (c) Angeo (angeo.dev). All rights reserved.
 * See LICENSE for license details.
 */
declare(strict_types=1);

namespace Angeo\McpCheckout\Test\Unit\Model;

use Angeo\McpCheckout\Model\CartFormatter;
use Angeo\McpCheckout\Test\Unit\Fixture\FakeQuote;
use PHPUnit\Framework\TestCase;

class CartFormatterTest extends TestCase
{
    public function testShowsTheAppliedCodeAndTheDiscountRoundedToCents(): void
    {
        $quote = new FakeQuote();
        $quote->setData(['coupon_code' => 'H20', 'subtotal' => 10.0, 'subtotal_with_discount' => 6.666]);

        $cart = (new CartFormatter())->format($quote);

        $this->assertSame('H20', $cart['coupon_code']);
        $this->assertSame(3.33, $cart['discount']);
    }

    public function testShowsNoCodeAndNoDiscountWithoutACoupon(): void
    {
        $quote = new FakeQuote();
        $quote->setData(['coupon_code' => null, 'subtotal' => 7.0, 'subtotal_with_discount' => 7.0]);

        $cart = (new CartFormatter())->format($quote);

        $this->assertNull($cart['coupon_code']);
        $this->assertSame(0.0, $cart['discount']);
    }
}
