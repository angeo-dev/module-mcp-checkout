#!/usr/bin/env python3
"""Proves that the tests guard the guardrails.

Removes each guardrail in turn, runs PHPUnit, and restores the file. A guardrail
whose removal leaves the tests green is not really tested. Run it from the module
root after `composer update`. The files are restored after every step, but run it
on a clean git checkout anyway.

    python3 Test/RedTeam/mutation-check.py
"""
import subprocess
import sys

NEVER = "if (false) {"
TOTAL_CHECK = (
    "$this->orderConfirmation->assertExpected(\n                $quoteId,\n"
    "                (float)$quote->getGrandTotal(),\n"
    "                (string)$quote->getQuoteCurrencyCode()\n            );"
)
G = "Model/GuardrailValidator.php"
L = "Model/OrderRateLimiter.php"
P = "Plugin/AgentOrderGuardrails.php"
O = "Plugin/AgentQuoteSubmitGuard.php"
A = "Model/Tool/AddToCart.php"
T = "Model/Tool/PlaceOrder.php"
R = "Model/CartResolver.php"
MUTATIONS = [
    ("total cap", G, "if ($baseTotal > $maxTotal) {", NEVER),
    ("cap uses base currency", G, "$baseTotal = (float)$quote->getBaseGrandTotal();", "$baseTotal = (float)$quote->getGrandTotal();"),
    ("line item cap", G, "if (count($items) > $maxItems) {", NEVER),
    ("quantity cap", G, "if ($qty > $maxQty) {", NEVER),
    ("country whitelist", G, "if (!$this->config->isCountryAllowed($countryId, $storeId)) {", NEVER),
    ("missing destination refused", G, "if ($countryId === '') {", NEVER),
    ("payment whitelist", G, "if (!in_array($methodCode, $allowed, true)) {", NEVER),
    ("empty payment whitelist refused", G, "if ($allowed === []) {", NEVER),
    ("global rate cap", L, "if ($rank > $globalLimit) {", NEVER),
    ("per-IP rate cap", L, "if ($rank > $ipLimit) {", NEVER),
    ("only pending rows are released", L, "['entity_id = ?' => $reservationId, 'order_id = ?' => self::PENDING]", "['entity_id = ?' => $reservationId]"),
    ("one-hour window", L, "time() - 3600", "time() - 360000"),
    ("agent flag kept while the cart exists", "Model/AgentQuoteRegistry.php", "->where('quote.entity_id IS NULL')", "->where('1 = 1')"),
    ("plugin fails closed", P, "throw new LocalizedException(\n                __('The order was not placed because the cart could not be checked. Please try again.'),\n                $e\n            );", "return $proceed($cartId, $paymentMethod);"),
    ("plugin checks caps", P, "$this->guardrailValidator->validate($quote, $storeId, (string)$methodCode);", ""),
    ("plugin checks confirmed total", P, TOTAL_CHECK, ""),
    ("plugin takes a rate slot", P, "$reservationId = $this->rateLimiter->reserve($remoteIp, $storeId);", "$reservationId = 9;"),
    ("plugin gives the slot back", P, "$this->rateLimiter->release($reservationId);", ""),
    ("plugin marks the guarded order", P, "$this->agentQuoteRegistry->beginGuardedOrder($quoteId);", ""),
    ("submit guard refuses a skipped plugin", O, "if (!$this->agentQuoteRegistry->isGuardedOrder($quoteId)) {", NEVER),
    ("submit guard checks caps", O, "$this->guardrailValidator->validate(\n                $quote,\n                (int)$quote->getStoreId(),\n                (string)$quote->getPayment()->getMethod()\n            );", ""),
    ("submit guard checks confirmed total", O, TOTAL_CHECK, ""),
    ("submit guard refuses an already ordered cart", O, "if (!$this->agentQuoteRegistry->isQuoteActiveInDatabase($quoteId)) {", NEVER),
    ("place_order flags the cart for the plugin", T, "$this->agentQuoteRegistry->mark($quoteId, $storeId);", ""),
    ("pay-by-link order refused when it is off", T, "if ($methodCode === PayLinkMethod::CODE && !$this->config->isPayLinkEnabled($storeId)) {", NEVER),
    ("add_to_cart checks the requested quantity", A, "if ($qty > $maxQty) {", NEVER),
    ("add_to_cart checks the resulting line", A, "if ($existingQty + $qty > $maxQty) {", NEVER),
    ("add_to_cart checks the resulting cart", A, "$this->guardrailValidator->assertOrderTotal($quote, $storeId);", ""),
    ("add_to_cart restores a changed line", A, "$item->setQty($linesBefore[$itemId]);", ""),
    ("add_to_cart removes only a new line", A, "$this->guestCartItemRepository->deleteById($cartId, $itemId);", ""),
    ("tool requires the confirmed total", T, "'required' => ['cart_id', OrderConfirmation::ARG_TOTAL, OrderConfirmation::ARG_CURRENCY],", "'required' => ['cart_id'],"),
    ("tool checks the confirmed total", T, "$this->orderConfirmation->assertTotal(\n            $confirmed,\n            (float)$quote->getGrandTotal(),\n            (string)$quote->getQuoteCurrencyCode()\n        );", ""),
    ("tool passes the total to the plugin", T, "$this->orderConfirmation->expect($quoteId, $confirmed);", ""),
    ("tool clears the total", T, "$this->orderConfirmation->forget($quoteId);", ""),
    ("tool checks caps", T, "$this->guardrailValidator->validate($quote, $storeId, $methodCode);", ""),
    ("retry returns the first order", T, "if ($existingOrderId !== null) {", NEVER),
    ("ordered cart is not reused", T, "if (!$quote->getIsActive()) {", NEVER),
    ("empty cart refused", T, "if ($quote->getAllVisibleItems() === []) {", NEVER),
    ("guest carts only", R, "if ((int)$quote->getCustomerId() > 0) {", NEVER),
    ("same store only", R, "if ($storeId !== null && (int)$quote->getStoreId() !== $storeId) {", NEVER),
    ("active carts only", R, "if ($requireActive && !$quote->getIsActive()) {", NEVER),
    ("total comparison", "Model/OrderConfirmation.php", "if ($confirmed['cents'] === $actualCents && $confirmed['currency'] === $actualCurrency) {", "if (true) {"),
    ("currency comparison", "Model/OrderConfirmation.php", "&& $confirmed['currency'] === $actualCurrency) {", ") {"),
    ("Stripe signature", "Controller/Webhook/Stripe.php", "$this->verifySignature($rawBody);", ""),
    ("Stripe signature age", "Controller/Webhook/Stripe.php", "if (abs(time() - $timestamp) > self::TOLERANCE_SECONDS) {", NEVER),
    ("Stripe paid status", "Controller/Webhook/Stripe.php", "if ($paymentStatus !== 'paid') {", NEVER),
    ("Stripe refuses an unreadable secret", "Controller/Webhook/Stripe.php", "if ($secret === '') {", NEVER),
    ("Mollie needs paid status", "Controller/Webhook/Mollie.php", "if ((string)($payment['status'] ?? '') !== 'paid') {", NEVER),
    ("Mollie needs an order reference", "Controller/Webhook/Mollie.php", "if (!str_starts_with($description, MollieProvider::DESCRIPTION_PREFIX)) {", NEVER),
    ("late payment is reported", "Controller/Webhook/AbstractWebhook.php", "if (in_array($order->getState(), [Order::STATE_CANCELED, Order::STATE_CLOSED], true)) {", NEVER),
    ("Adyen signature", "Controller/Webhook/Adyen.php", "if (!$this->isValidSignature($item, $hmacKey)) {", NEVER),
    ("Adyen success status", "Controller/Webhook/Adyen.php", "if ($eventCode !== 'AUTHORISATION' || $success !== 'true') {", NEVER),
    ("webhook touches paylink orders only", "Controller/Webhook/AbstractWebhook.php", "if ($method !== PayLinkMethod::CODE) {", NEVER),
    ("webhook touches pending orders only", "Controller/Webhook/AbstractWebhook.php", "if (!in_array($order->getState(), [Order::STATE_NEW, Order::STATE_PENDING_PAYMENT], true)) {", NEVER),
]

command = sys.argv[1:] or ["vendor/bin/phpunit", "--configuration", "phpunit.xml"]
if subprocess.run(command, capture_output=True).returncode != 0:
    sys.exit("The tests must pass before the check starts.")

survived = []
for name, path, old, new in MUTATIONS:
    with open(path, encoding="utf-8") as handle:
        source = handle.read()
    if old not in source:
        sys.exit(f"Guardrail code not found, update this script: {name}")
    try:
        with open(path, "w", encoding="utf-8") as handle:
            handle.write(source.replace(old, new, 1))
        failed = subprocess.run(command, capture_output=True).returncode != 0
    finally:
        with open(path, "w", encoding="utf-8") as handle:
            handle.write(source)
    print(("caught  " if failed else "MISSED  ") + name)
    if not failed:
        survived.append(name)

print(f"\n{len(MUTATIONS) - len(survived)} of {len(MUTATIONS)} removed guardrails were caught by the tests.")
sys.exit(1 if survived else 0)
