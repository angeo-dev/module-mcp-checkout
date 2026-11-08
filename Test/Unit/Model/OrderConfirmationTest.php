<?php
/**
 * Copyright (c) Angeo (angeo.dev). All rights reserved.
 * See LICENSE for license details.
 */
declare(strict_types=1);

namespace Angeo\McpCheckout\Test\Unit\Model;

use Angeo\McpCheckout\Model\OrderConfirmation;
use PHPUnit\Framework\TestCase;

/**
 * Pure logic, no Magento container: the confirmed-total rule is the one
 * guardrail that decides whether a real order is created at a given price, so
 * its edge cases are pinned here.
 */
class OrderConfirmationTest extends TestCase
{
    private OrderConfirmation $confirmation;

    protected function setUp(): void
    {
        $this->confirmation = new OrderConfirmation();
    }

    public function testParsesNumberAndNormalisesCurrency(): void
    {
        $parsed = $this->confirmation->parse(['confirmed_total' => 42.5, 'confirmed_currency' => ' eur ']);

        $this->assertSame(['cents' => 4250, 'currency' => 'EUR'], $parsed);
    }

    public function testAcceptsNumericString(): void
    {
        $parsed = $this->confirmation->parse(['confirmed_total' => '19.99', 'confirmed_currency' => 'GBP']);

        $this->assertSame(1999, $parsed['cents']);
    }

    /**
     * @return array<string, array{0: mixed}>
     */
    public static function badTotalProvider(): array
    {
        return [
            'missing' => [null],
            'text' => ['about 40'],
            'bool' => [true],
            'zero' => [0],
            'negative' => [-5],
            'infinite' => [INF],
        ];
    }

    /**
     * @dataProvider badTotalProvider
     */
    public function testRejectsBadTotal(mixed $total): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->confirmation->parse(['confirmed_total' => $total, 'confirmed_currency' => 'EUR']);
    }

    /**
     * @return array<string, array{0: mixed}>
     */
    public static function badCurrencyProvider(): array
    {
        return [
            'missing' => [null],
            'symbol' => ['€'],
            'too long' => ['EURO'],
            'digits' => ['978'],
        ];
    }

    /**
     * @dataProvider badCurrencyProvider
     */
    public function testRejectsBadCurrency(mixed $currency): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->confirmation->parse(['confirmed_total' => 10, 'confirmed_currency' => $currency]);
    }

    public function testMatchingTotalPasses(): void
    {
        $this->confirmation->assertTotal(['cents' => 4250, 'currency' => 'EUR'], 42.5, 'eur');

        $this->addToAssertionCount(1);
    }

    /**
     * Stored totals are floats; 0.1 + 0.2 style noise must not refuse an order.
     */
    public function testFloatNoiseWithinACentPasses(): void
    {
        $this->confirmation->assertTotal(['cents' => 30, 'currency' => 'EUR'], 0.1 + 0.2, 'EUR');

        $this->addToAssertionCount(1);
    }

    public function testOneCentDifferenceIsRefusedWithTheCurrentTotal(): void
    {
        try {
            $this->confirmation->assertTotal(['cents' => 4250, 'currency' => 'EUR'], 42.51, 'EUR');
            $this->fail('A one-cent difference must refuse the order');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('NOT placed', $e->getMessage());
            $this->assertStringContainsString('42.51 EUR', $e->getMessage());
            $this->assertStringContainsString('confirmed_total 42.51', $e->getMessage());
        }
    }

    public function testCurrencyMismatchIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->confirmation->assertTotal(['cents' => 4250, 'currency' => 'EUR'], 42.5, 'GBP');
    }

    public function testNoExpectationMeansNoCheck(): void
    {
        // Orders that do not come through place_order are governed by the caps only.
        $this->confirmation->assertExpected(7, 999.99, 'EUR');

        $this->assertFalse($this->confirmation->hasExpectation(7));
    }

    public function testExpectationIsEnforcedAndForgotten(): void
    {
        $this->confirmation->expect(7, ['cents' => 4250, 'currency' => 'EUR']);
        $this->assertTrue($this->confirmation->hasExpectation(7));

        // Surcharge added when the payment method was applied.
        try {
            $this->confirmation->assertExpected(7, 44.00, 'EUR');
            $this->fail('A changed final total must refuse the order');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('44.00 EUR', $e->getMessage());
        }

        // Another quote in the same request is unaffected.
        $this->confirmation->assertExpected(8, 1.00, 'EUR');

        $this->confirmation->forget(7);
        $this->assertFalse($this->confirmation->hasExpectation(7));
    }
}
