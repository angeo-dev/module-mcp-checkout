<?php
/**
 * Copyright (c) Angeo (angeo.dev). All rights reserved.
 * See LICENSE for license details.
 */
declare(strict_types=1);

namespace Angeo\McpCheckout\Model\Tool;

use Angeo\McpCheckout\Model\CartResolver;
use Angeo\McpCheckout\Model\Config;
use Angeo\McpServer\Api\ToolAnnotationsInterface;
use Angeo\McpCheckout\Model\OrderRateLimiter;
use Magento\Checkout\Api\GuestPaymentInformationManagementInterface;
use Magento\Framework\HTTP\PhpEnvironment\RemoteAddress;
use Angeo\McpCheckout\Model\PayLink\PaymentLinkService;
use Angeo\McpCheckout\Model\PayLink\PaymentMethod as PayLinkMethod;
use Magento\Quote\Api\Data\CartInterface;
use Magento\Quote\Api\Data\PaymentInterfaceFactory;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;
use Magento\Store\Api\Data\StoreInterface;
use Psr\Log\LoggerInterface;

class PlaceOrder extends AbstractTool implements ToolAnnotationsInterface
{
    public function __construct(
        Config $config,
        LoggerInterface $logger,
        private readonly GuestPaymentInformationManagementInterface $paymentInformationManagement,
        private readonly PaymentInterfaceFactory $paymentFactory,
        private readonly CartResolver $cartResolver,
        private readonly OrderRateLimiter $rateLimiter,
        private readonly OrderRepositoryInterface $orderRepository,
        private readonly RemoteAddress $remoteAddress,
        private readonly PaymentLinkService $paymentLinkService
    ) {
        parent::__construct($config, $logger);
    }

    public function getName(): string
    {
        return 'place_order';
    }

    /**
     * MCP ToolAnnotations: creates a real, binding order — destructive per
     * the MCP spec (irreversible from the agent's perspective). idempotentHint
     * is honestly TRUE in this implementation: the quote_id claim guarantees
     * that repeated calls for the same cart return the original order and
     * never create a duplicate (see README "Idempotency & retries").
     */
    public function getAnnotations(): array
    {
        return [
            'readOnlyHint' => false,
            'destructiveHint' => true,
            'idempotentHint' => true,
            'openWorldHint' => false,
        ];
    }

    public function getDescription(): string
    {
        return 'Place the order for a fully prepared guest cart (items added, shipping information set). '
            . 'IMPORTANT: only call this after the user has explicitly confirmed the final total and '
            . 'shipping details. This action creates a real order and cannot be undone by the agent. '
            . 'Safe to retry: a repeat call for the same cart returns the existing order, never a duplicate. '
            . 'If the response contains payment_url, show that link to the user so they can pay securely '
            . 'on the payment provider\'s page — NEVER ask for card or bank details in the conversation.';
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
                'payment_method' => [
                    'type' => 'string',
                    'description' => 'Payment method code from set_shipping_information response. '
                        . 'If omitted, the first allowed method is used.',
                ],
            ],
            'required' => ['cart_id'],
        ];
    }

    protected function doExecute(array $args, StoreInterface $store): array
    {
        $storeId = (int)$store->getId();
        $cartId = (string)$args['cart_id'];
        $remoteIp = (string)($this->remoteAddress->getRemoteAddress() ?: 'unknown');

        $quote = $this->cartResolver->getQuoteByMaskedId($cartId);
        $quoteId = (int)$quote->getId();

        // Idempotency (fast path): if this cart already produced an order — e.g.
        // a previous place_order succeeded but its response was lost and the
        // agent is retrying — return that same order instead of creating a new
        // one. Agent retries are normal MCP behaviour, so this must never mint
        // a duplicate order.
        $existingOrderId = $this->rateLimiter->findOrderIdByQuoteId($quoteId);
        if ($existingOrderId !== null) {
            $order = $this->orderRepository->get($existingOrderId);
            $storedLink = $order instanceof Order
                ? $this->paymentLinkService->getExistingLink($order)
                : null;

            return $this->formatSuccess($order, $this->resolveEmail($quote), true, $storedLink, false);
        }

        // Guardrail 0: never try to place an order for an empty cart.
        if ($quote->getItemsCount() === null || (int)$quote->getItemsCount() === 0
            || $quote->getAllVisibleItems() === []
        ) {
            throw new \InvalidArgumentException(
                'The cart is empty. Add at least one item with add_to_cart before placing the order.'
            );
        }

        // Guardrail 1: rate limits (global + per client key).
        $this->rateLimiter->assertAllowed($remoteIp, $storeId);

        // Guardrail 2: order total cap, re-checked at the last possible moment.
        $maxTotal = $this->config->getMaxOrderTotal($storeId);
        $grandTotal = (float)$quote->getGrandTotal();
        if ($maxTotal > 0 && $grandTotal > $maxTotal) {
            throw new \InvalidArgumentException(sprintf(
                'The order total %s %s exceeds the %s %s limit for agent orders. '
                . 'Remove items or reduce quantities, then try again.',
                number_format($grandTotal, 2),
                (string)$quote->getQuoteCurrencyCode(),
                number_format($maxTotal, 2),
                (string)$quote->getQuoteCurrencyCode()
            ));
        }

        // Guardrail 3: payment method whitelist.
        $allowed = $this->config->getAllowedPaymentMethods($storeId);
        if ($allowed === []) {
            throw new \InvalidArgumentException(
                'No payment methods are allowed for agent orders. The store administrator must configure at least one.'
            );
        }
        $methodCode = trim((string)($args['payment_method'] ?? '')) ?: $allowed[0];
        if (!in_array($methodCode, $allowed, true)) {
            throw new \InvalidArgumentException(sprintf(
                'Payment method "%s" is not allowed for agent orders. Allowed: %s.',
                $methodCode,
                implode(', ', $allowed)
            ));
        }

        // Email must have been provided in set_shipping_information.
        $email = $this->resolveEmail($quote);
        if ($email === '') {
            throw new \InvalidArgumentException(
                'No customer email is set on the cart. Call set_shipping_information first.'
            );
        }

        // Idempotency (write path): claim this quote BEFORE placing the order.
        // If the claim fails, a concurrent place_order for the same cart won
        // the race — resolve and return its order rather than placing a second.
        if (!$this->rateLimiter->claimQuote($remoteIp, $quoteId)) {
            $concurrentOrderId = $this->rateLimiter->findOrderIdByQuoteId($quoteId);
            if ($concurrentOrderId !== null) {
                $order = $this->orderRepository->get($concurrentOrderId);
                $storedLink = $order instanceof Order
                    ? $this->paymentLinkService->getExistingLink($order)
                    : null;

                return $this->formatSuccess($order, $email, true, $storedLink, false);
            }

            // Claimed but not yet finalized by the other request: tell the agent
            // to retry shortly rather than risk a duplicate.
            throw new \InvalidArgumentException(
                'This order is already being placed. Wait a moment and call get_cart to check, '
                . 'or retry place_order once — it will return the existing order rather than duplicate it.'
            );
        }

        try {
            $payment = $this->paymentFactory->create();
            $payment->setMethod($methodCode);

            $orderId = (int)$this->paymentInformationManagement->savePaymentInformationAndPlaceOrder(
                $cartId,
                $email,
                $payment
            );
        } catch (\Throwable $e) {
            // Placement failed: release the claim so a legitimate retry is not
            // permanently blocked, then let AbstractTool map the error.
            $this->rateLimiter->releaseClaim($quoteId);

            throw $e;
        }

        // Order exists from here on; attach the real id to the idempotency row.
        $this->rateLimiter->finalizeOrder($quoteId, $orderId);

        $order = $this->orderRepository->get($orderId);

        // Pay-by-link: for the paylink method, generate the PSP-hosted link.
        // Fail-soft — the order already exists; a link failure must not surface
        // as a failed order to the agent.
        $payLink = null;
        $payLinkFailed = false;
        if ($methodCode === PayLinkMethod::CODE && $this->config->isPayLinkEnabled($storeId)) {
            try {
                $payLink = $this->paymentLinkService->createForOrder($order, $email);
            } catch (\Throwable $e) {
                $payLinkFailed = true;
                $this->logger->error(sprintf(
                    '[Angeo_McpCheckout] Payment link creation failed for order #%s: %s',
                    $order->getIncrementId(),
                    $e->getMessage()
                ));
                if ($order instanceof Order) {
                    $order->addCommentToStatusHistory(
                        'Pay-by-link generation FAILED after order placement; '
                        . 'the customer was told the store will follow up with payment instructions.',
                        false,
                        false
                    );
                    $this->orderRepository->save($order);
                }
            }
        }

        if ($order instanceof Order) {
            $order->addCommentToStatusHistory(
                sprintf('Order placed by an AI agent via MCP (Angeo_McpCheckout, IP: %s).', $remoteIp),
                false,
                false
            );
            $this->orderRepository->save($order);
        }

        $this->logger->info(sprintf(
            '[Angeo_McpCheckout] Agent order placed: #%s, total %s %s, IP %s',
            $order->getIncrementId(),
            $order->getGrandTotal(),
            $order->getOrderCurrencyCode(),
            $remoteIp
        ));

        return $this->formatSuccess($order, $email, false, $payLink, $payLinkFailed);
    }

    /**
     * Reads the customer email set on the cart during set_shipping_information.
     */
    private function resolveEmail(CartInterface $quote): string
    {
        return (string)($quote->getBillingAddress()?->getEmail()
            ?: $quote->getShippingAddress()?->getEmail());
    }

    /**
     * Builds the place_order success payload. Shared by the fresh-order path and
     * the idempotent replay paths so a retry is byte-for-byte consistent with
     * the original response (aside from the replayed flag).
     *
     * @param array{url: string, expires_at: string, provider: string}|null $payLink
     * @return array<string, mixed>
     */
    private function formatSuccess(
        Order $order,
        string $email,
        bool $replayed,
        ?array $payLink = null,
        bool $payLinkFailed = false
    ): array {
        $incrementId = (string)$order->getIncrementId();

        $result = [
            'order_number' => $incrementId,
            'status' => (string)$order->getStatus(),
            'grand_total' => round((float)$order->getGrandTotal(), 2),
            'currency' => (string)$order->getOrderCurrencyCode(),
            'already_placed' => $replayed,
        ];

        if ($payLink !== null && $payLink['url'] !== '') {
            $result['payment_url'] = $payLink['url'];
            $result['payment_link_expires_at'] = $payLink['expires_at'];
            $result['message'] = sprintf(
                'Order %s has been placed%s. To complete it, the customer must pay via this secure '
                . 'link hosted by the payment provider: %s (valid until %s). Show the link to the user. '
                . 'Card or bank details are entered ONLY on the provider\'s page — never in this conversation.',
                $incrementId,
                $replayed ? ' (already placed for this cart; no duplicate was created)' : '',
                $payLink['url'],
                $payLink['expires_at']
            );

            return $result;
        }

        if ($payLinkFailed) {
            $result['payment_url'] = null;
            $result['message'] = sprintf(
                'Order %s has been placed, but the payment link could not be generated right now. '
                . 'Tell the customer the store will follow up with payment instructions by email (%s); '
                . 'the order is reserved in the meantime.',
                $incrementId,
                $email
            );

            return $result;
        }

        $result['message'] = $replayed
            ? sprintf(
                'Order %s was already placed for this cart; returning the existing order '
                . '(no duplicate was created).',
                $incrementId
            )
            : sprintf(
                'Order %s has been placed successfully. If the store has order emails configured, '
                . 'a confirmation will be sent to %s.',
                $incrementId,
                $email
            );

        return $result;
    }
}
