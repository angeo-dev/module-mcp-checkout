<?php
/**
 * Copyright (c) Angeo (angeo.dev). All rights reserved.
 * See LICENSE for license details.
 */
declare(strict_types=1);

namespace Angeo\McpCheckout\Test\Unit\Plugin;

use Angeo\McpCheckout\Model\AgentQuoteRegistry;
use Angeo\McpCheckout\Model\GuardrailValidator;
use Angeo\McpCheckout\Model\OrderConfirmation;
use Angeo\McpCheckout\Plugin\AgentQuoteSubmitGuard;
use Angeo\McpCheckout\Test\Unit\Fixture\FakeQuote;
use Magento\Framework\Exception\LocalizedException;
use Magento\Quote\Model\QuoteManagement;
use PHPUnit\Framework\TestCase;

class AgentQuoteSubmitGuardTest extends TestCase
{
    private function runGuard(
        bool $isAgent,
        bool $isGuarded,
        ?GuardrailValidator $validator = null,
        ?OrderConfirmation $confirmation = null,
        bool $isActive = true
    ): void {
        $registry = $this->createMock(AgentQuoteRegistry::class);
        $registry->method('isAgentQuote')->willReturn($isAgent);
        $registry->method('isGuardedOrder')->willReturn($isGuarded);
        $registry->method('isQuoteActiveInDatabase')->willReturn($isActive);

        $guard = new AgentQuoteSubmitGuard(
            $registry,
            $validator ?? $this->createMock(GuardrailValidator::class),
            $confirmation ?? new OrderConfirmation()
        );

        $guard->beforeSubmit($this->createMock(QuoteManagement::class), new FakeQuote(5, 42.5, 42.5));
    }

    public function testNonAgentCartIsNotTouched(): void
    {
        $this->runGuard(false, false);

        $this->addToAssertionCount(1);
    }

    /**
     * The route that skips placeOrder(), such as PayPal Express calling submit().
     */
    public function testAgentCartThatSkippedThePluginIsRefused(): void
    {
        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('standard checkout route');

        $this->runGuard(true, false);
    }

    public function testGuardedAgentCartPasses(): void
    {
        $this->runGuard(true, true);

        $this->addToAssertionCount(1);
    }

    /**
     * Another request ordered this cart after this request loaded it.
     */
    public function testCartOrderedByAnotherRequestIsRefused(): void
    {
        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('No second order');

        $this->runGuard(true, true, null, null, false);
    }

    public function testBreachedCapIsRefusedAtTheLastStep(): void
    {
        $validator = $this->createMock(GuardrailValidator::class);
        $validator->method('validate')->willThrowException(new \InvalidArgumentException('over the cap'));

        $this->expectException(LocalizedException::class);

        $this->runGuard(true, true, $validator);
    }

    /**
     * Magento can recalculate totals inside placeOrder(), after the plugin ran.
     */
    public function testTotalChangedAfterThePluginIsRefused(): void
    {
        $confirmation = new OrderConfirmation();
        $confirmation->expect(5, ['cents' => 4000, 'currency' => 'EUR']);

        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('NOT placed');

        $this->runGuard(true, true, null, $confirmation);
    }
}
