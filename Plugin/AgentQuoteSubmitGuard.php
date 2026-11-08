<?php
/**
 * Copyright (c) Angeo (angeo.dev). All rights reserved.
 * See LICENSE for license details.
 */
declare(strict_types=1);

namespace Angeo\McpCheckout\Plugin;

use Angeo\McpCheckout\Model\AgentQuoteRegistry;
use Angeo\McpCheckout\Model\GuardrailValidator;
use Angeo\McpCheckout\Model\OrderConfirmation;
use Magento\Framework\Exception\LocalizedException;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\QuoteManagement;

/**
 * Last check before an order is created (3.0.0).
 *
 * Plugin\AgentOrderGuardrails sits on CartManagementInterface::placeOrder(). Some
 * Magento code, such as PayPal Express, calls QuoteManagement::submit() directly
 * and skips that method. This plugin runs on submit(), so it also sees those routes.
 *
 * WHY A PLUGIN AND NOT AN OBSERVER. The event sales_model_service_quote_submit_before
 * looks like the obvious place, but Magento_CatalogInventory subtracts stock on the
 * same event, and core dispatches it outside the try block that reverts stock.
 * Refusing there could lose stock for an order that never existed. Nothing has
 * been changed yet when submit() is called.
 *
 * It refuses:
 *  - an agent cart that did not pass the placeOrder() plugin: it has no rate-limit
 *    slot and no audit row;
 *  - a cart that was ordered by another request after this request loaded it. The
 *    quote repository caches per request, so only a direct read can see this. Since
 *    Magento 2.4.8 core holds a cart lock here, which makes the check exact;
 *  - a cart that breaks a limit, or whose total changed, after the final totals step.
 */
class AgentQuoteSubmitGuard
{
    public function __construct(
        private readonly AgentQuoteRegistry $agentQuoteRegistry,
        private readonly GuardrailValidator $guardrailValidator,
        private readonly OrderConfirmation $orderConfirmation
    ) {
    }

    /**
     * @param QuoteManagement $subject
     * @param Quote $quote
     * @param array<string, mixed> $orderData
     * @return null
     * @throws LocalizedException
     */
    public function beforeSubmit(QuoteManagement $subject, Quote $quote, $orderData = [])
    {
        $quoteId = (int)$quote->getId();
        if (!$this->agentQuoteRegistry->isAgentQuote($quoteId)) {
            return null;
        }

        if (!$this->agentQuoteRegistry->isGuardedOrder($quoteId)) {
            throw new LocalizedException(
                __('This cart was created by an AI agent and can only be ordered through the standard checkout route.')
            );
        }

        if (!$this->agentQuoteRegistry->isQuoteActiveInDatabase($quoteId)) {
            throw new LocalizedException(
                __('This cart has already been ordered. No second order was created.')
            );
        }

        try {
            $this->guardrailValidator->validate(
                $quote,
                (int)$quote->getStoreId(),
                (string)$quote->getPayment()->getMethod()
            );
            $this->orderConfirmation->assertExpected(
                $quoteId,
                (float)$quote->getGrandTotal(),
                (string)$quote->getQuoteCurrencyCode()
            );
        } catch (\InvalidArgumentException $e) {
            throw new LocalizedException(__($e->getMessage()), $e);
        }

        return null;
    }
}
