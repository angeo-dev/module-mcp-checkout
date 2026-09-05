<?php
/**
 * Copyright (c) Angeo (angeo.dev). All rights reserved.
 * See LICENSE for license details.
 */
declare(strict_types=1);

namespace Angeo\McpCheckout\Test\Unit\Model\PayLink;

use Angeo\McpCheckout\Api\PaymentLinkProviderInterface;
use Angeo\McpCheckout\Model\PayLink\ProviderPool;
use Angeo\McpCheckout\Model\PayLink\StripeProvider;
use PHPUnit\Framework\TestCase;

/**
 * Money and provider wiring: the two places where a quiet mistake becomes a
 * wrong charge rather than an error message.
 */
class PayLinkTest extends TestCase
{
    private function toMinorUnits(float $amount, string $currency): int
    {
        $provider = (new \ReflectionClass(StripeProvider::class))->newInstanceWithoutConstructor();
        $method = new \ReflectionMethod($provider, 'toMinorUnits');
        $method->setAccessible(true);

        return $method->invoke($provider, $amount, $currency);
    }

    public function testConvertsMajorUnitsToCents(): void
    {
        $this->assertSame(6900, $this->toMinorUnits(69.00, 'USD'));
        $this->assertSame(1999, $this->toMinorUnits(19.99, 'EUR'));
    }

    /**
     * Float arithmetic on prices is where 10.10 becomes 1009 cents. Rounding,
     * not truncation, is the contract.
     */
    public function testRoundsRatherThanTruncatesFloatArtefacts(): void
    {
        $this->assertSame(1010, $this->toMinorUnits(10.10, 'EUR'));
        $this->assertSame(1, $this->toMinorUnits(0.005, 'EUR'));
    }

    /**
     * A zero-decimal currency multiplied by 100 would charge the shopper a
     * hundred times the total, so the adapters refuse the call instead.
     */
    public function testZeroDecimalCurrenciesAreRejectedRatherThanMischarged(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/zero-decimal/');

        $this->toMinorUnits(5000.0, 'JPY');
    }

    public function testZeroDecimalDetectionIsCaseInsensitive(): void
    {
        $this->expectException(\RuntimeException::class);

        $this->toMinorUnits(5000.0, 'jpy');
    }

    public function testPoolReturnsTheRegisteredProvider(): void
    {
        $provider = $this->createMock(PaymentLinkProviderInterface::class);
        $pool = new ProviderPool(['mollie' => $provider]);

        $this->assertSame($provider, $pool->get('mollie'));
    }

    public function testPoolFailsLoudlyForAnUnregisteredCode(): void
    {
        $pool = new ProviderPool([]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/not registered/');

        $pool->get('stripe');
    }

    /**
     * A misconfigured di.xml entry must blow up at object construction, not at
     * the moment an agent tries to pay.
     */
    public function testPoolRejectsAnythingThatIsNotAProvider(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new ProviderPool(['broken' => new \stdClass()]);
    }
}
