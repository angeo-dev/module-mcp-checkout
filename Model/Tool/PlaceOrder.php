<?php
/**
 * Copyright (c) Angeo (angeo.dev). All rights reserved.
 * See LICENSE for license details.
 */
declare(strict_types=1);

namespace Angeo\McpCheckout\Model\Tool;

use Angeo\McpCheckout\Model\AgentQuoteRegistry;
use Angeo\McpCheckout\Model\CartResolver;
use Angeo\McpCheckout\Model\Config;
use Angeo\McpCheckout\Model\GuardrailValidator;
use Angeo\McpCheckout\Model\OrderConfirmation;
use Angeo\McpCheckout\Model\OrderRateLimiter;
use Angeo\McpCheckout\Model\PayLink\PaymentLinkService;
use Angeo\McpCheckout\Model\PayLink\PaymentMethod as PayLinkMethod;
use Magento\Checkout\Api\GuestPaymentInformationManagementInterface;
use Magento\Framework\HTTP\PhpEnvironment\RemoteAddress;
use Magento\Quote\Api\Data\CartInterface;
use Magento\Quote\Api\Data\PaymentInterfaceFactory;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;
use Magento\Store\Api\Data\StoreInterface;
use Psr\Log\LoggerInterface;

/**
 * ENFORCEMENT MODEL (1.1.0). The checks in this class are a fast, agent-readable
 * pre-flight: they exist so the model gets a specific, recoverable message
 * before payment information is touched. They are NOT the security boundary.
 *
 * The boundary is Plugin\AgentOrderGuardrails, which re-runs the same
 * GuardrailValidator and claims the rate-limit slot inside
 * CartManagementInterface::placeOrder() — the point the order routes pass
 * through, including Magento's own anonymous guest-cart REST endpoints, with
 * Plugin\AgentQuoteSubmitGuard behind it for code that calls submit() directly.
 * Skipping this tool does not skip the limits.
 *
 * RETRY MODEL (2.1.0). Agent clients retry tool calls as a matter of course, so
 * a place_order whose response was lost to a timeout will come back. Two layers
 * handle that. A duplicate order is impossible because the quote is deactivated
 * once ordered and CartResolver refuses an inactive cart for mutation. On top of
 * that, a retry that reaches an already-ordered cart resolves the original order
 * from the audit log and returns it with already_placed = true, so the agent
 * reports a clean success to the user rather than an error about a cart it can
 * no longer inspect. That makes the call safe to retry without claiming MCP
 * idempotency — a second cart holding the same items is still a second order.
 *
 * CONFIRMED TOTAL (3.0.0). The call must carry confirmed_total and
 * confirmed_currency — the grand total the agent showed the user. It is checked
 * here against the cart, and again by the guardrail plugin inside placeOrder()
 * against the final quote, so an order is never placed at a total the user did
 * not see. See Model\OrderConfirmation for exactly what this does and does not
 * prove.
 *
 * PAY BY LINK (2.0.0). When the order is placed with the paylink method, the
 * PSP-hosted link is generated after placement and returned as payment_url. Link
 * generation is fail-soft: the order already exists, so a PSP outage must never
 * surface to the agent as a failed order.
 */
class PlaceOrder extends AbstractTool
{
    public function __construct(
        Config $config,
        LoggerInterface $logger,
        private readonly GuestPaymentInformationManagementInterface $paymentInformationManagement,
        private readonly PaymentInterfaceFactory $paymentFactory,
        private readonly CartResolver $cartResolver,
        private readonly OrderRateLimiter $rateLimiter,
        private readonly GuardrailValidator $guardrailValidator,
        private readonly OrderRepositoryInterface $orderRepository,
        private readonly RemoteAddress $remoteAddress,
        private readonly PaymentLinkService $paymentLinkService,
        private readonly OrderConfirmation $orderConfirmation,
        private readonly AgentQuoteRegistry $agentQuoteRegistry
    ) {
        parent::__construct($config, $logger);
    }

    public function getName(): string
    {
        return 'place_order';
    }

    public function getDescription(): string
    {
        return 'Place the order for a fully prepared guest cart (items added, shipping information set).'
            . "\n\n"
            . 'IMPORTANT: this creates a REAL order and cannot be undone. First show the user the final grand total and currency from set_shipping_information (or get_cart), and get their explicit confirmation. Then pass exactly that total as confirmed_total and confirmed_currency. The order is refused if they do not match the cart; the error returns the current total, which you must show the user and confirm again. Never call it speculatively or to "check" anything.'
            . "\n\n"
            . 'Safe to retry: if a call times out, calling it again for the same cart returns the order that was already placed rather than creating a second one.'
            . "\n\n"
            . 'Returns the order number and, where the store uses pay-by-link, a payment_url the user completes on the payment provider\'s own page. Show that link to the user. NEVER ask for card or bank details in the conversation.';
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
                OrderConfirmation::ARG_TOTAL => [
                    'type' => 'number',
                    'exclusiveMinimum' => 0,
                    'description' => 'The grand total the user saw and confirmed, exactly as returned by '
                        . 'set_shipping_information or get_cart (grand_total), for example 42.5. '
                        . 'Never estimate it and never fill it in without showing it to the user first.',
                ],
                OrderConfirmation::ARG_CURRENCY => [
                    'type' => 'string',
                    'pattern' => '^[A-Za-z]{3}$',
                    'description' => 'Three-letter currency code of the confirmed total, exactly as returned '
                        . 'with it (for example EUR).',
                ],
                'payment_method' => [
                    'type' => 'string',
                    'description' => 'Payment method code from set_shipping_information response. '
                        . 'If omitted, the first allowed method is used.',
                ],
            ],
            'required' => ['cart_id', OrderConfirmation::ARG_TOTAL, OrderConfirmation::ARG_CURRENCY],
            'additionalProperties' => false,
        ];
    }

    protected function doExecute(array $args, StoreInterface $store): array
    {
        $storeId = (int)$store->getId();
        $cartId = (string)$args['cart_id'];
        $remoteIp = (string)($this->remoteAddress->getRemoteAddress() ?: 'unknown');

        // Resolved without requiring an active cart, so a retry against an
        // already-ordered cart can be answered with the original order rather
        // than an error. Store binding and the guest-only check still apply.
        $quote = $this->cartResolver->getQuoteByMaskedId($cartId, $storeId, false);
        $quoteId = (int)$quote->getId();

        $existingOrderId = $this->rateLimiter->findOrderIdByQuoteId($quoteId);
        if ($existingOrderId !== null) {
            $order = $this->orderRepository->get($existingOrderId);

            return $this->formatSuccess(
                $order,
                $this->resolveEmail($quote),
                true,
                $this->paymentLinkService->getExistingLink($order),
                false
            );
        }

        // Ordered through some other route and therefore absent from the audit
        // log: there is nothing to replay, and the cart cannot be reused.
        if (!$quote->getIsActive()) {
            throw new \InvalidArgumentException(sprintf(
                'Cart "%s" has already been ordered and can no longer be used. '
                . 'Call create_cart to start a new one.',
                $cartId
            ));
        }

        // Guardrail 0: never try to place an order for an empty cart.
        if ($quote->getAllVisibleItems() === []) {
            throw new \InvalidArgumentException(
                'The cart is empty. Add at least one item with add_to_cart before placing the order.'
            );
        }

        // Confirmation: the total the user saw must be the total in the cart.
        // Checked against the stored totals here for a fast, specific message;
        // the plugin re-checks the final quote inside placeOrder().
        $confirmed = $this->orderConfirmation->parse($args);
        $this->orderConfirmation->assertTotal(
            $confirmed,
            (float)$quote->getGrandTotal(),
            (string)$quote->getQuoteCurrencyCode()
        );

        // Pre-flight 1: rate limits. Advisory read — the slot is actually
        // claimed by the guardrail plugin, atomically, further down the stack.
        $this->rateLimiter->assertAllowed($remoteIp, $storeId);

        // Pre-flight 2: payment method whitelist, resolved before validation so
        // the default-to-first-allowed behaviour stays observable to the agent.
        $allowed = $this->config->getAllowedPaymentMethods($storeId);
        if ($allowed === []) {
            throw new \InvalidArgumentException(
                'No payment methods are allowed for agent orders. The store administrator must configure at least one.'
            );
        }
        $methodCode = trim((string)($args['payment_method'] ?? '')) ?: $allowed[0];

        // A pay-by-link order with pay-by-link switched off would be placed with
        // no way to pay it.
        if ($methodCode === PayLinkMethod::CODE && !$this->config->isPayLinkEnabled($storeId)) {
            throw new \InvalidArgumentException(
                'Pay by link is not enabled on this store. Choose another payment method.'
            );
        }

        // Pre-flight 3: total cap against final totals (shipping and tax
        // included), quantity and line-item caps, destination country, and the
        // payment method.
        $this->guardrailValidator->validate($quote, $storeId, $methodCode);

        // Email must have been provided in set_shipping_information.
        $email = $this->resolveEmail($quote);
        if ($email === '') {
            throw new \InvalidArgumentException(
                'No customer email is set on the cart. Call set_shipping_information first.'
            );
        }

        // A cart that did not come from create_cart, such as one an attacker made
        // over REST and named in a prompt injection, would otherwise skip the
        // plugin: no rate-limit slot, no audit row, no final total check.
        $this->agentQuoteRegistry->mark($quoteId, $storeId);

        $payment = $this->paymentFactory->create();
        $payment->setMethod($methodCode);

        // Rate-limit reservation, the final confirmed-total check, order
        // tagging and the audit row all happen inside
        // Plugin\AgentOrderGuardrails, on the far side of this call.
        $this->orderConfirmation->expect($quoteId, $confirmed);
        try {
            $orderId = (int)$this->paymentInformationManagement->savePaymentInformationAndPlaceOrder(
                $cartId,
                $email,
                $payment
            );
        } finally {
            $this->orderConfirmation->forget($quoteId);
        }

        $order = $this->orderRepository->get($orderId);

        [$payLink, $payLinkFailed] = $this->generatePayLink($order, $methodCode, $storeId, $email);

        $this->logger->info(sprintf(
            '[Angeo_McpCheckout] Agent order placed: #%s, total %s %s',
            $order->getIncrementId(),
            $order->getGrandTotal(),
            $order->getOrderCurrencyCode()
        ));

        return $this->formatSuccess($order, $email, false, $payLink, $payLinkFailed);
    }

    /**
     * Fail-soft pay-by-link generation. The order exists by the time this runs,
     * so a PSP failure is recorded on the order and reported to the agent as a
     * follow-up instruction — never as a failed order.
     *
     * @return array{0: array{url: string, expires_at: string, provider: string}|null, 1: bool}
     */
    private function generatePayLink(
        OrderInterface $order,
        string $methodCode,
        int $storeId,
        string $email
    ): array {
        if ($methodCode !== PayLinkMethod::CODE || !$this->config->isPayLinkEnabled($storeId)) {
            return [null, false];
        }

        try {
            return [$this->paymentLinkService->createForOrder($order, $email), false];
        } catch (\Throwable $e) {
            $this->logger->error(sprintf(
                '[Angeo_McpCheckout] Payment link creation failed for order #%s: %s',
                $order->getIncrementId(),
                $e->getMessage()
            ), ['exception' => $e]);

            try {
                if ($order instanceof Order) {
                    $order->addCommentToStatusHistory(
                        'Pay-by-link generation FAILED after order placement; the customer was told '
                        . 'the store will follow up with payment instructions.',
                        false,
                        false
                    );
                    $this->orderRepository->save($order);
                }
            } catch (\Throwable $commentFailed) {
                $this->logger->warning(sprintf(
                    '[Angeo_McpCheckout] Could not record the pay-by-link failure on order #%s: %s',
                    $order->getIncrementId(),
                    $commentFailed->getMessage()
                ));
            }

            return [null, true];
        }
    }

    private function resolveEmail(CartInterface $quote): string
    {
        return (string)($quote->getBillingAddress()?->getEmail()
            ?: $quote->getShippingAddress()?->getEmail());
    }

    /**
     * Builds the place_order success payload. Shared by the fresh-order path and
     * the replay path, so a retry is consistent with the original response aside
     * from the already_placed flag.
     *
     * @param array{url: string, expires_at: string, provider: string}|null $payLink
     * @return array<string, mixed>
     */
    private function formatSuccess(
        OrderInterface $order,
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

    /**
     * MCP behavioural hints. These MUST match actual behaviour — Anthropic's
     * Software Directory Policy requires descriptions and hints to reflect what
     * the tool really does, and clients use destructiveHint to decide whether to
     * ask the user for confirmation.
     *
     * idempotentHint stays FALSE: retrying the same cart is safe and returns the
     * original order, but the tool is not idempotent over its arguments in
     * general — a different cart holding the same items is a second, intended
     * order. openWorldHint is TRUE because placing the order may call out to an
     * external payment provider to mint the pay-by-link.
     */
    public function getAnnotations(): array
    {
        return [
            'title'           => 'Place order',
            'readOnlyHint'    => false,
            'destructiveHint' => true,
            'idempotentHint'  => false,
            'openWorldHint'   => true,
        ];
    }
}
