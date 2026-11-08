<?php
/**
 * Copyright (c) Angeo (angeo.dev). All rights reserved.
 * See LICENSE for license details.
 */
declare(strict_types=1);

namespace Angeo\McpCheckout\Model;

/**
 * Binds a place_order call to the total the shopper actually confirmed (3.0.0).
 *
 * WHY. Before 3.0.0 the only thing standing between an agent and a real order
 * was a sentence in the tool description: "show the user the total and get
 * their confirmation". The server could not tell whether that had happened.
 * place_order now requires the agent to state the grand total and currency it
 * showed the user, and the order is refused unless both match the cart.
 *
 * WHAT THIS PROVES, AND WHAT IT DOES NOT. The server cannot see the
 * conversation, so it cannot prove a human said "yes". It proves two narrower
 * things that matter in practice:
 *   1. the agent read the final totals before ordering — it cannot place an
 *      order "blind" or speculatively without first fetching them; and
 *   2. nothing changed between what the user was shown and what is ordered —
 *      a price rule, a shipping change, a tax recalculation or a payment
 *      surcharge that moves the total makes the call fail, and the agent gets
 *      the new total back to show the user again.
 * Together with destructiveHint (which makes clients ask the user before the
 * call runs) that is the confirmation step.
 *
 * TWO CHECKPOINTS, ONE RULE. PlaceOrder checks the stored cart totals first,
 * for a fast, specific message. It then registers the expectation here, and
 * Plugin\AgentOrderGuardrails checks it again inside
 * CartManagementInterface::placeOrder(), against the quote as it stands after
 * the payment method is applied — so a surcharge added at that stage is caught
 * before the order exists. The registry is request-scoped (Magento DI shares
 * this instance for the request), keyed by quote id.
 *
 * Routes that never pass through the place_order tool (Magento's own guest-cart
 * REST endpoint, for example) register no expectation, so this check does not
 * apply to them. They remain bound by every cap in GuardrailValidator. The
 * confirmation is about consent inside the agent flow; a caller that bypasses
 * the agent flow on purpose is a different threat, and the caps are what
 * bound it.
 *
 * Money is compared in integer minor units (cents) in the QUOTE currency — the
 * currency the shopper sees and the one get_cart / set_shipping_information
 * report — never as floats.
 */
class OrderConfirmation
{
    public const ARG_TOTAL = 'confirmed_total';
    public const ARG_CURRENCY = 'confirmed_currency';

    /** @var array<int, array{cents: int, currency: string}> */
    private array $expected = [];

    /**
     * Validates and normalises the two confirmation arguments.
     *
     * @param array<string, mixed> $args
     * @return array{cents: int, currency: string}
     * @throws \InvalidArgumentException
     */
    public function parse(array $args): array
    {
        $rawTotal = $args[self::ARG_TOTAL] ?? null;
        if (is_bool($rawTotal) || !is_numeric($rawTotal)) {
            throw new \InvalidArgumentException(sprintf(
                '"%s" must be the grand total you showed the user, as a number (for example 42.50).',
                self::ARG_TOTAL
            ));
        }

        $total = (float)$rawTotal;
        if (!is_finite($total) || $total <= 0.0) {
            throw new \InvalidArgumentException(sprintf(
                '"%s" must be a positive number: the grand total you showed the user.',
                self::ARG_TOTAL
            ));
        }

        $currency = self::normaliseCurrency((string)($args[self::ARG_CURRENCY] ?? ''));
        if (preg_match('/^[A-Z]{3}$/', $currency) !== 1) {
            throw new \InvalidArgumentException(sprintf(
                '"%s" must be the three-letter currency code of the total you showed the user (for example EUR).',
                self::ARG_CURRENCY
            ));
        }

        return ['cents' => self::toCents($total), 'currency' => $currency];
    }

    /**
     * Compares a confirmation with the cart's actual total.
     *
     * @param array{cents: int, currency: string} $confirmed
     * @throws \InvalidArgumentException With the current total, so the agent can re-confirm.
     */
    public function assertTotal(array $confirmed, float $actualTotal, string $actualCurrency): void
    {
        $actualCents = self::toCents($actualTotal);
        $actualCurrency = self::normaliseCurrency($actualCurrency);

        if ($confirmed['cents'] === $actualCents && $confirmed['currency'] === $actualCurrency) {
            return;
        }

        throw new \InvalidArgumentException(sprintf(
            'The order was NOT placed. The cart total is %s %s, but the confirmed total was %s %s. '
            . 'Show the user the current total %s %s, ask them to confirm it again, and only then '
            . 'call place_order with confirmed_total %s and confirmed_currency "%s".',
            self::format($actualCents),
            $actualCurrency,
            self::format($confirmed['cents']),
            $confirmed['currency'],
            self::format($actualCents),
            $actualCurrency,
            self::format($actualCents),
            $actualCurrency
        ));
    }

    /**
     * @param array{cents: int, currency: string} $confirmed
     */
    public function expect(int $quoteId, array $confirmed): void
    {
        $this->expected[$quoteId] = $confirmed;
    }

    public function forget(int $quoteId): void
    {
        unset($this->expected[$quoteId]);
    }

    public function hasExpectation(int $quoteId): bool
    {
        return isset($this->expected[$quoteId]);
    }

    /**
     * Checks the quote against a registered expectation. A quote with no
     * expectation (the order is not coming through the place_order tool) passes.
     *
     * @throws \InvalidArgumentException
     */
    public function assertExpected(int $quoteId, float $actualTotal, string $actualCurrency): void
    {
        if (!isset($this->expected[$quoteId])) {
            return;
        }

        $this->assertTotal($this->expected[$quoteId], $actualTotal, $actualCurrency);
    }

    public static function toCents(float $amount): int
    {
        return (int)round($amount * 100);
    }

    private static function normaliseCurrency(string $currency): string
    {
        return strtoupper(trim($currency));
    }

    private static function format(int $cents): string
    {
        return number_format($cents / 100, 2, '.', '');
    }
}
