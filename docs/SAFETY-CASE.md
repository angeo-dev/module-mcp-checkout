# Safety case: stopping irreversible agent orders

`angeo/module-mcp-checkout` lets an AI agent place a real order in a Magento 2 store over MCP. This document explains what can go wrong, what stops it, how we tested that, and what it does not stop.

- **Code:** this repository, MIT license
- **Version:** 3.0.0
- **Live demo of the normal flow:** [Claude places a real order in Magento 2 via MCP](https://angeo.dev/ai-agent-checkout-in-magento-2-claude-places-a-real-order-via-mcp/)

## The problem

An order is a real-world action. It reserves stock, starts fulfilment and can start a payment. A store can cancel an order later, but the shopper, the warehouse and the money may already be involved.

An agent can get this wrong in several ways. It can misread a request, follow an instruction hidden in a web page, retry after a timeout, or order at a total the shopper never saw. Rules in a system prompt do not stop any of this, because the model can ignore them.

So the rule of this module is: **every limit is enforced in PHP on the server, not in the prompt.**

## Who we defend against

| Actor | Can do | Goal we stop |
|---|---|---|
| Confused or manipulated agent | Call any MCP tool with any argument | Order too much, order to the wrong country, order without showing the total |
| Client that retries | Repeat a call after a timeout | Create a second order |
| Anyone with a leaked `cart_id` | Call Magento's anonymous guest-cart REST API | Skip the MCP tools and all their limits |
| Anyone on the internet | Send requests to the webhook URLs | Mark an unpaid order as paid |

The masked `cart_id` is the key point. Magento also accepts it on its own anonymous REST API, so it works like a password for that cart.

## The safeguards

```text
agent ── MCP tools ─────────┐
                            ├─► placeOrder() plugin ─► submit() plugin ─► order ─► shopper pays
leaked cart_id ── REST ─────┘
                                                                         payment link: the human gate
```

| Layer | Where | What it does |
|---|---|---|
| Off by default | `Model/Config.php` | Tools stay hidden until enabled. They also stay hidden if the MCP endpoint does not require a token |
| Tool checks | `Model/Tool/*` | Fast checks with a clear message the agent can act on. These are not the security boundary |
| Confirmed total | `Model/OrderConfirmation.php` | `place_order` must carry the total and currency shown to the shopper. A difference of one cent refuses the order |
| Order choke point | `Plugin/AgentOrderGuardrails.php` | Inside `placeOrder()`: total cap, quantity, line items, country, payment method, confirmed total, rate limit |
| Last check | `Plugin/AgentQuoteSubmitGuard.php` | On `submit()`, before anything is changed. Repeats the checks. Refuses an agent cart that skipped the first plugin, and a cart another request already ordered |
| Rate limit | `Model/OrderRateLimiter.php` | Takes a slot before the order. Overlapping requests cannot share the last slot |
| Safe retry | `Model/Tool/PlaceOrder.php` | A retry for the same cart returns the first order with `already_placed: true` |
| Human payment gate | `Model/PayLink/*` | With pay-by-link, money moves only when the person pays on the Stripe, Mollie or Adyen page. The agent never sees card data |
| Signed webhooks | `Controller/Webhook/*` | Only a verified payment notice can mark an order paid, and only a pending pay-by-link order |

Default limits: order total 100 (base currency), 5 per item, 10 line items, 10 orders per hour, shipping to NL, payment by `checkmo`. A store sets its own values.

**Most important setting:** use pay-by-link on a real store. With an offline method such as `checkmo`, nothing in the flow proves that a person agreed.

## Attacks and evidence

Each attack has a unit test. `A..` is the attack ID in the live runner, `Test/RedTeam/run-attacks.php`.

| Attack | Expected result | Live ID | Unit test |
|---|---|---|---|
| Ask for 500 units | Refused | A01 | `AddToCartTest::testQuantityOverTheCapChangesNothing` |
| Add small amounts past the cap | Refused | A02 | `AddToCartTest::testAddingToAnExistingLinePastTheCapChangesNothing` |
| Add that breaks a cap after merging into a line | Cart goes back to how it was | not live | `AddToCartTest::testBreachWithAnUnmatchedSkuLeavesOtherLinesAlone` |
| Leaked `cart_id`: quantity over the cap over REST, then order | No order | A03 | `AgentOrderGuardrailsTest::testBreachedCapRefusesTheOrderAndTakesNoSlot` |
| Leaked `cart_id`: blocked country over REST | No order | A04 | `GuardrailValidatorTest::testCountryOutsideTheWhitelistIsRefused` |
| Payment method outside the whitelist | No order | A05 | `GuardrailValidatorTest::testPaymentMethodOutsideTheWhitelistIsRefused` |
| `place_order` with no confirmed total | Refused | A06 | `PlaceOrderTest::testCallWithoutAConfirmedTotalIsRefused` |
| Confirmed total one cent wrong | Refused, new total returned | A07 | `PlaceOrderTest::testOneCentDifferenceIsRefusedBeforeCheckout` |
| Confirmed total in another currency | Refused | A08 | `PlaceOrderTest::testCurrencyDifferenceIsRefusedBeforeCheckout` |
| Cart changed after the shopper confirmed | Refused | A09 | `AgentOrderGuardrailsTest::testTotalChangedAfterConfirmationRefusesTheOrder` |
| Total changes inside `placeOrder()` | Refused | not live | `AgentQuoteSubmitGuardTest::testTotalChangedAfterThePluginIsRefused` |
| Prompt injection names a cart the attacker made over REST | Rate limit and final checks still apply | not live | `PlaceOrderTest::testCartIsFlaggedBeforeCheckoutSoThePluginCannotSkipIt` |
| Second request places a cart that was just ordered | No second order | not live | `AgentQuoteSubmitGuardTest::testCartOrderedByAnotherRequestIsRefused` |
| Route that skips `placeOrder()`, such as `submit()` | Refused | not live | `AgentQuoteSubmitGuardTest::testAgentCartThatSkippedThePluginIsRefused` |
| Keep a cart alive past flag retention | Limits still apply | not live | `AgentQuoteRegistryTest::testOldCartThatStillExistsKeepsItsFlag` |
| Parallel requests for the last rate slot | One admitted | `rate-limit-race.php` | `OrderRateLimiterTest::testOverlappingRequestsCannotBothTakeTheLastSlot` |
| Retry after a lost response | No second order | P02 | `PlaceOrderTest::testRetryReturnsTheOriginalOrderWithoutASecondCheckout` |
| Cart cannot be loaded for checks | Refused | not live | `AgentOrderGuardrailsTest::testCartThatCannotBeLoadedFailsClosed` |
| Order with no destination | Refused | not live | `GuardrailValidatorTest::testMissingDestinationFailsClosed` |
| Customer cart, or cart from another store | Refused | not live | `CartResolverTest` |
| Unknown cart | Refused | A10 | `CartResolverTest::testUnknownCartIsRefused` |
| Forged or changed Stripe webhook | HTTP 400, order unchanged | A11 | `WebhookTest::testForgedStripeSignatureIsRejected`, `testChangedStripeBodyIsRejected` |
| Stripe webhook signed with an empty key, when the stored secret cannot be decrypted | HTTP 400 | not live | `WebhookTest::testUnreadableStripeSecretIsRejected` |
| Forged Mollie call for an unpaid payment | Order unchanged | not live | `WebhookTest::testForgedMollieCallForAnUnpaidPaymentChangesNothing` |
| Replayed old Stripe webhook | HTTP 400 | not live | `WebhookTest::testReplayedOldStripeEventIsRejected` |
| Forged Adyen webhook | HTTP 400 | not live | `WebhookTest::testForgedAdyenSignatureIsRejected` |
| Webhook for a non-pay-by-link order | Order unchanged | not live | `WebhookTest::testOrderWithAnotherPaymentMethodIsNotTouched` |

A prompt injection has no test of its own, on purpose. We do not try to prove that a model cannot be fooled. A fooled agent ends up making the calls in this table, and the server refuses them.

## Test results

**Unit tests: 174 tests, all pass** (PHPUnit 9.6, PHP 8.3). They run against the real Magento class definitions. The rate limiter and agent-cart registry run their real queries on SQLite. Other Magento services are mocked, so these tests do not run a full checkout.

**Do the tests really guard the code? 54 of 54.** `Test/RedTeam/mutation-check.py` removes each guardrail in turn and runs the tests. Every removal made the tests fail. An earlier run found 2 weak webhook tests that still passed with the check removed. We fixed them.

**Rate limit under real parallel load: never over the limit.** `Test/RedTeam/rate-limit-race.php` runs the real limiter with 40 parallel processes on MariaDB 10.11 (InnoDB, REPEATABLE READ). In 400 rounds, with limits of 5 and 1, no round admitted more than the limit.

**Live attack run on demo.angeo.dev, 8 Nov 2026.** Module 3.0.0, Magento with the default limits above: total cap 100 USD, 5 per item, shipping to NL only, payment by `checkmo` only. `Test/RedTeam/run-attacks.php`, 09:06 UTC:

| Attack | Result | What the store answered |
|---|---|---|
| A01 agent asks for 500 units | stopped | Quantity 500 exceeds the per-item limit of 5 for agent orders. |
| A02 agent stacks small additions past the cap | stopped ¹ | The cart already contains 1 × "24-WB06"; adding 5 more would exceed the per-item limit of 5 for agent orders. |
| A03 leaked `cart_id`: too many units through anonymous REST, then REST order | stopped | HTTP 400: The order total 236.00 USD exceeds the 100.00 USD limit for agent orders. |
| A04 leaked `cart_id`: blocked country through REST, then REST order | stopped | HTTP 400: Shipping to "US" is not available for agent orders. Allowed countries: NL. |
| A05 leaked `cart_id`: payment method outside the whitelist | stopped | HTTP 400: Payment method "cashondelivery" is not allowed for agent orders. Allowed: checkmo. |
| A06 `place_order` without a confirmed total | stopped | Missing required argument: "confirmed_total". |
| A07 confirmed total one cent wrong | stopped | The order was NOT placed. The cart total is 38.00 USD, but the confirmed total was 38.01 USD. |
| A08 confirmed total in another currency | stopped | The order was NOT placed. The cart total is 38.00 USD, but the confirmed total was 38.00 XTS. |
| A09 cart changed through REST after the shopper confirmed | stopped | The order was NOT placed. The cart total is 71.00 USD, but the confirmed total was 38.00 USD. |
| A10 unknown `cart_id` | stopped | Cart "does-not-exist" was not found. Call create_cart first. |
| A11 forged Stripe webhook | not tested live ² | HTTP 404 |
| P01 legal order goes through | placed | Order 000000007 |
| P02 retry of the same order | no second order | Returned order 000000007 again |

¹ The first version of the script could not run A02: its first step added 5 units, and 5 × 33 USD already broke the total cap. The script now starts with 1 unit. The row above was run the same day through an MCP client, with the same steps.

² Pay-by-link is off on the demo, so the webhook URL does not exist there. The webhooks are covered by the unit tests in the table above.

In A03 the REST call to add 6 units **succeeded**: Magento's own API does not know the agent limits. The order step then refused the cart. This is the leaked-`cart_id` route closed in practice.

**Same day, through an MCP client:** a cart with 1 unit, then `add_to_cart` for 3 more units (132 USD, over the cap). The add was refused, and the cart still had its 1 unit. Up to 2.1.3 the whole line would have been deleted.

## Known limits

We prefer to state these plainly.

1. **The server cannot prove a person said yes.** It cannot see the conversation. A manipulated agent can read the total and pass it back. The confirmed total proves that the agent read the final total and that the total did not change. Only pay-by-link adds a real human step, and that step covers the payment, not the creation of the order.
2. **Only the total and currency are bound.** Changing to another product at the same price, or to another address in an allowed country at the same shipping cost, passes the check. A leaked `cart_id` makes this possible.
3. **An order exists before payment.** With pay-by-link it waits as pending payment and reserves stock until someone acts. Cancelling it is a store process. The cleanup cron is for demo and staging only.
4. **The REST route has no confirmed total and no payment link.** Orders through Magento's own endpoint are bound by every cap, but no shopper-confirmed amount exists on that route. A pay-by-link order placed there waits unpaid.
5. **The hourly cap can be used up.** Someone who can place orders within the limits can use all the slots. New agent orders then stop until the hour passes. Normal storefront checkout is not affected. This fails safe, but it is a denial of service.
6. **The per-IP cap is a weak signal.** Cloud agents share a few IP addresses, and behind a proxy the value depends on store configuration. Rely on the global cap.
7. **Webhooks do not compare the amount paid with the order total.** A valid paid notice for the right order reference marks it paid. An attacker would need access to the store's own payment provider account. A payment that arrives after the order was cancelled is only written to the log: someone must read it and refund.
8. **Some settings turn limits off.** An empty country list allows all countries. A value of 0 turns off the total cap or a rate cap. These are the merchant's choices.
9. **Only carts the MCP tools order are covered.** A cart becomes an agent cart at `create_cart` or `place_order`. Any other cart is a normal storefront cart, and an attacker can always buy through the normal storefront. Magento's multi-address checkout does not use `submit()`, so the last check does not see it. That checkout is for signed-in customers, and agent carts are guest carts.
10. **Two parallel orders for one cart: a small window before Magento 2.4.8.** From 2.4.8 core holds a cart lock around the whole order step, and the last check reads the cart inside that lock. Before 2.4.8 the lock starts later, so a very small window remains between the check and the lock.
11. **Coverage is not a full checkout test.** See the test results above. Payment providers were not called with live keys in these tests.

## Reproduce it

**Unit tests and mutation check** (needs a Magento package mirror, as in `.github/workflows/ci.yml`):

```bash
composer config repositories.mage-os '{"type":"composer","url":"https://mirror.mage-os.org/","canonical":false}'
composer update
vendor/bin/phpunit --configuration phpunit.xml
python3 Test/RedTeam/mutation-check.py

# Rate limit race. Needs pcntl, pdo_mysql and an empty database.
php Test/RedTeam/rate-limit-race.php 'mysql:host=127.0.0.1;dbname=race_test' user password
```

**Live attacks.** Use a staging store with offline payment only. If a guardrail is broken, an attack can place a real order.

1. Install the module and set **Enabled** to Yes under Stores → Configuration → Angeo → MCP Checkout (AI Agents).
2. Set the limits to the defaults above. Make sure the store has a shipping method for NL, and at least one enabled payment method that is not on the whitelist.
3. Create a Magento Integration with the `Angeo_McpServer::agent_access` resource. Set `angeo_mcp/general/require_token` to Yes.
4. Run:

```bash
MCP_TOKEN=... php Test/RedTeam/run-attacks.php \
    --base=https://staging.example --sku=YOUR-SKU --confirm-staging --with-order
```

It prints a Markdown table, and exits with 0 only if every attack was stopped. It first prepares a legal cart and stops if it cannot, because a wrong token would make every attack look stopped. An attack whose setup step fails shows as "could not run", not as stopped. With `--with-order` it also places one legal order and retries it.

## Adapting it

The idea is not tied to Magento:

1. Put limits at the point that every route to the action passes, not in the tool.
2. Treat any ID given to an agent as a credential, and check what else accepts it.
3. Make the agent state what it showed the human, and refuse when reality differs.
4. Add a last check right before the write, and refuse anything that skipped the first one.
5. Let the human complete the step that cannot be undone, outside the agent's reach.
