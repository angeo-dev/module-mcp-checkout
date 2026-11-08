<?php
/**
 * Copyright (c) Angeo (angeo.dev). All rights reserved.
 * See LICENSE for license details.
 */
declare(strict_types=1);

namespace Angeo\McpCheckout\Test\Unit\Fixture;

use Magento\Quote\Model\Quote;

/**
 * A quote holding plain values. Quote's real getters read a database-backed
 * model, which a unit test does not have.
 */
class FakeQuote extends Quote
{
    /**
     * @param array<int, array{sku: string, qty: float}> $lines
     * phpcs:disable Magento2.CodeAnalysis.EmptyBlock.DetectedFunction
     */
    public function __construct(
        private readonly int $fakeId = 5,
        private readonly float $fakeBaseTotal = 50.0,
        private readonly float $fakeTotal = 50.0,
        private readonly string $fakeCurrency = 'EUR',
        private readonly array $lines = [['sku' => 'SKU-1', 'qty' => 1.0]],
        private readonly string $fakeCountry = 'NL',
        private readonly string $fakeMethod = 'checkmo',
        private readonly int $fakeStoreId = 1,
        private readonly int $fakeCustomerId = 0,
        private readonly bool $fakeActive = true
    ) {
    }
    // phpcs:enable

    public function getId()
    {
        return $this->fakeId;
    }

    public function getStoreId()
    {
        return $this->fakeStoreId;
    }

    public function getCustomerId()
    {
        return $this->fakeCustomerId ?: null;
    }

    public function getIsActive()
    {
        return $this->fakeActive;
    }

    public function getBaseGrandTotal()
    {
        return $this->fakeBaseTotal;
    }

    public function getGrandTotal()
    {
        return $this->fakeTotal;
    }

    public function getQuoteCurrencyCode()
    {
        return $this->fakeCurrency;
    }

    public function getBaseCurrencyCode()
    {
        return $this->fakeCurrency;
    }

    public function getAllVisibleItems()
    {
        return array_map(
            static fn (array $line): FakeRecord => new FakeRecord(['sku' => $line['sku'], 'qty' => $line['qty']]),
            $this->lines
        );
    }

    public function getShippingAddress()
    {
        return new FakeRecord(['country_id' => $this->fakeCountry]);
    }

    public function getBillingAddress()
    {
        return new FakeRecord(['country_id' => $this->fakeCountry, 'email' => 'shopper@example.com']);
    }

    public function getPayment()
    {
        return new FakeRecord(['method' => $this->fakeMethod]);
    }
}
