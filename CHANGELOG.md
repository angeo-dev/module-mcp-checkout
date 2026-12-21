# Changelog

All notable changes to `angeo/module-mcp-checkout`.
This project follows [Semantic Versioning](https://semver.org/).

## [Unreleased]

### Added

- **`apply_coupon` and `remove_coupon`.** An agent can apply a coupon code the
  user gave and remove it again. Magento's own coupon service checks the code;
  a rejected code leaves the code already applied in place. The cart now also
  returns `coupon_code` and `discount`. `place_order` already refuses a total
  the user did not confirm, so a coupon applied after confirmation needs a new
  confirmation.

## [3.0.0] — 2026-11-07

A contract and security release. `place_order` now requires the total the user
confirmed, so the server refuses an order at a total nobody was shown. The
release also closes gaps in how the guardrails apply, and adds tests for the
guardrails themselves. 2.1.x has these gaps too: upgrade.

**Upgrading from 2.1.x.** No database changes. Run `setup:upgrade`,
`setup:di:compile` and `cache:flush`. MCP agents read the new `place_order`
schema on their own; code that calls it with only `cart_id` must add the two
new arguments.

### Changed (breaking)

- **`place_order` requires `confirmed_total` and `confirmed_currency`.** The
  agent passes the grand total and currency it showed the user, taken from
  `set_shipping_information` or `get_cart`. MCP clients read the schema on
  every session, so agents pick this up on their own. Code that calls the
  tool directly with only `cart_id` must add both arguments.

### Security

- **Guardrails could expire on a kept-alive cart.** The cron removed the agent-cart flag 30 days after the cart was created. Magento expires carts by `updated_at`, so anyone holding a `cart_id` could keep a cart alive by touching it. Once the flag was gone, no limit applied. The flag now stays until the cart no longer exists.
- **Added a check on `submit()`.** Code such as PayPal Express calls `submit()` directly and skips the `placeOrder()` plugin. `Plugin\AgentQuoteSubmitGuard` now refuses an agent cart on such a route. On the normal route it repeats the checks after Magento's final totals step. It is a plugin and not an observer on `sales_model_service_quote_submit_before`, because stock is subtracted on that event and a refusal there would not put it back.
- **A cart not made by `create_cart` skipped the plugin.** `place_order` applied its own checks, but no rate-limit slot was taken and no audit row written. A prompt injection could name such a cart. `place_order` now flags every cart it orders.
- **A second request could order a cart that was just ordered.** The quote repository caches per request, so it could still show the cart as active. The check on `submit()` now reads `is_active` directly.
- **Stripe webhooks accepted an empty key.** If the stored secret could not be decrypted, for example after a crypt key change, a signature made with an empty key passed. It is now refused.
- **The plugin now fails closed.** An agent cart that cannot be loaded for checking is refused. Before, it went on to the order step.
- **A missing destination or payment method now refuses the order.** Before, these two checks were skipped when the value was empty.

### Added

- **Confirmed-total check, at three points.** `place_order` compares the
  confirmation with the stored cart totals first, for a fast and specific
  error. `Plugin\AgentOrderGuardrails` then checks it again inside
  `CartManagementInterface::placeOrder()`, against the quote after the payment
  method is applied, and `Plugin\AgentQuoteSubmitGuard` once more on `submit()`. A price rule, shipping or tax change, or a payment
  surcharge that moves the total refuses the order before it exists. The error
  returns the current total, so the agent can show it and ask again.
- Money is compared in integer cents in the quote currency, never as floats.
- `Model\OrderConfirmation`, with `Test\Unit\Model\OrderConfirmationTest`,
  and a contract assertion that both arguments stay required.
- Tests for `GuardrailValidator`, `OrderRateLimiter`, `AgentQuoteRegistry`, `AgentOrderGuardrails`, `AgentQuoteSubmitGuard`, `PlaceOrder`, `AddToCart`, `CartResolver` and the Stripe, Adyen and Mollie webhooks.
- `Test/RedTeam/run-attacks.php`: live attacks against a staging store.
- `Test/RedTeam/rate-limit-race.php`: races the rate limiter with parallel processes on a real database.
- `Test/RedTeam/mutation-check.py`: removes each guardrail in turn and checks that the tests fail.
- `docs/SAFETY-CASE.md`: threat model, attack table, evidence and known limits.

### Fixed

- **An over-cap `add_to_cart` could damage the cart.** It deleted a whole line, with the units the shopper already had. For a configurable added by parent SKU it could delete an unrelated line. The cart now goes back to exactly how it was.
- **`place_order` could place a pay-by-link order with pay-by-link switched off.** The order had no way to be paid. It is now refused.
- **A payment for a cancelled order was silent.** It is now written to the log as an error, so that someone can refund it.

### Not changed

- The server cannot see the conversation, so it cannot prove a person said
  yes. What it proves: the agent read the final totals, and the order total
  equals what the user was shown. With `destructiveHint: true`, which makes
  clients ask the user before the call runs, that is the confirmation step.
- Orders that do not go through the `place_order` tool (Magento's own
  guest-cart REST endpoint) register no confirmation. They stay bound by every
  cap, as before.
- Retries: a retry for an already-ordered cart still returns the original
  order with `already_placed: true`.

### Documentation

- README: corrected claims about "every route" and "fail-closed everywhere", the required `module-mcp-server` version, and the connection steps. Checkout tools have needed a token since 1.2.0, so the old no-auth steps did not expose them.

## [2.1.3] — 2026-09-15

A code-quality release, paired with `angeo/module-mcp-server` 2.2.2. No change
to tools, schemas, guardrails or payment flow.

### Changed

- **PHP 8.5 allowed** in `composer.json`; requires `angeo/module-mcp-server` ^2.2.2.
- Lower bounds of `magento/module-offline-payments` and
  `magento/module-offline-shipping` fixed: Magento 2.4.6 ships 100.4.4 and
  100.4.5, so the old `>=100.4.6` blocked installs on 2.4.6.
- Adyen webhook: the HMAC key is checked as valid hex before `hex2bin()`, so the
  `@` operator is gone. An invalid key still fails verification.
- `CartResolver` resolves the masked cart ID through Magento's service
  contract `MaskedQuoteIdToQuoteIdInterface` instead of loading `QuoteIdMask`
  directly. An unknown ID still returns the same "Call create_cart first"
  error. The new dependency is an optional constructor argument, so the
  constructor stays compatible with 2.1.x.
- A unit test no longer calls `setAccessible()` (deprecated in PHP 8.5).
- `AbstractTool::execute()` stays `final` on purpose (security guardrail); the
  coding-standard rule is suppressed on that line with a comment explaining why.

- `PaymentLinkService` reads and writes the pay-link fields through
  `Magento\Payment\Model\InfoInterface` (keyed accessors). Same stored values.

### Added

- GitHub Actions CI (`.github/workflows/ci.yml`) on PHP 8.1–8.5: composer
  validate, PHP lint, Magento2 coding standard,
  PHPUnit. PHPStan runs once, in its own job on PHP 8.2, as in
  the Mage-OS modules. Magento
  packages come from the Mage-OS mirror; `angeo/module-mcp-server` from Packagist.
- `phpstan.neon` (level 5, `bitexpert/phpstan-magento`). The extension
  generates Magento factory classes during analysis, so no stub files are
  needed.
- Dev dependencies: `magento/magento-coding-standard`, `phpstan/phpstan`,
  `bitexpert/phpstan-magento`.

### Build

- A contract test now asserts even for tools without arguments
  (`create_cart`), so PHPUnit no longer marks it risky.

### Documentation

- README: one badge row across the suite — CI, Packagist version and
  downloads, PHP 8.1 – 8.5, supported Magento range, Mage-OS Extension
  Directory, license.

### Quality

- Magento2 coding standard: 0 errors. PHPStan level 5: no errors.

## [2.1.2] — 2026-09-11

### Changed

- Requires `angeo/module-mcp-server` ^2.2 (was ^1.1).

## [2.1.1] — 2026-09-05

A tool-contract release, paired with `angeo/module-mcp-server` 2.1.1. No
behavioural change to carts, checkout or payment: what changes is the schema
these tools publish, which is what a model reads before it fills an argument.

### Fixed

- **Every input schema now sets `additionalProperties: false`.** Five of the
  six tools accepted unknown properties. A schema that does so gives a caller
  no signal when it guessed an argument name wrong: the extra key is dropped
  in silence and the call proceeds on defaults. On `set_shipping_information`
  that is the distance between a mistyped field and an order shipped to the
  wrong address. `add_to_cart` had one nested inside `options` — that is the
  value schema for that map, and the root needed its own.

- **`firstname`, `lastname`, `city` and `postcode` are described.** They were
  bare `{"type": "string"}`. A type says what shape a value has, never what it
  means — whether a postcode is the destination's or the store's, in whose
  format. `postcode` now says to reuse the value already quoted through
  `get_shipping_methods`, and the two name fields carry the same instruction
  the `email` and `telephone` fields already did: ask, never invent.

### Added

- Two assertions in `Test\Unit\Model\Tool\ToolContractTest`:
  `additionalProperties` must be `false`, and every argument must carry a
  description or a meaning-bearing constraint. The existing test checked that
  required arguments appear in `properties`, which both defects passed.

### Not changed

- `place_order` keeps `openWorldHint: true`. It is deliberate and documented:
  placing an order may call an external payment provider to mint the
  pay-by-link, so the tool does reach outside the store.

## [2.1.0] — 2026-08-26

Merge release. 2.0.0 was branched from 1.0.x and shipped pay-by-link and product-type
support **without** the security work that landed in parallel as 1.1.0. Anyone on 2.0.0
is running the 1.0.x guardrail model. This release brings the two lines back together:
everything from 1.1.0, plus everything from 2.0.0, on one branch.

**If you are on 2.0.0, treat this as a security upgrade.**

### Security — everything from 1.1.0, now present in the 2.x line

- Rate limits no longer fail open under concurrent calls (reserve/confirm/release
  with rank-based admission instead of count-then-insert).
- Guardrails enforced at `CartManagementInterface::placeOrder()` via
  `Plugin\AgentOrderGuardrails`, not only in the MCP tool layer, so a leaked
  `cart_id` can no longer walk around the caps through Magento's own anonymous
  guest-cart REST endpoints. Carts are flagged in `angeo_mcp_agent_quote`.
- Per-item quantity cap applies to the resulting quantity, so repeated additions
  of the same SKU cannot stack past it.
- `CartResolver` binds the cart to the store, rejects carts carrying a
  `customer_id`, and rejects already-ordered carts for mutating tools.
- Country whitelist re-verified at order time.
- Order total cap compared in base currency (`getBaseGrandTotal()`).
- Rate-limit counters are per store (`angeo_mcp_order_log.store_id`).
- Client IP removed from order status history.
- Checkout tools stay hidden while the MCP endpoint does not require a bearer
  token, with an admin notice explaining why.
- The demo cleanup cron ships disabled; log pruning runs regardless.

### Added — everything from 2.0.0, now on top of the 1.1.0 model

- Pay by Link (Stripe, Mollie, Adyen): `place_order` returns a PSP-hosted
  `payment_url`, webhooks flip paid orders to processing, credentials stored
  encrypted, `PaymentLinkProviderInterface` + DI-extensible `ProviderPool`,
  `angeo_mcp_paylink` payment method, GDPR-minimal PSP payloads with the customer
  email behind an explicit opt-in.
- `add_to_cart` supports virtual and configurable products (variant SKU, or parent
  SKU + `options`), returns the component SKUs for grouped products, and declares
  bundle/downloadable out of scope.

### Changed — merge decisions worth knowing about

- **`place_order` retry behaviour is restored, on the new foundation.** 1.1.0
  dropped the 2.0.0 quote-claim idempotency along with its unique key; a retry
  then hit "this cart has already been ordered". The order id is now resolved
  from the audit row that `OrderRateLimiter::confirm()` writes, so a retry
  returns the original order with `already_placed: true` — including its
  previously generated payment link. A duplicate order remains impossible
  because the quote is deactivated at order time.
- **`place_order` annotations follow 1.1.0, not 2.0.0**: `idempotentHint` is
  `false` and `openWorldHint` is `true`. The hint is about arguments, not carts —
  the same items in a new cart are a second, intended order — and placing an
  order can call out to a payment provider. 2.0.0 declared the opposite on both.
- **`add_to_cart` validates the resulting cart, not just the increment.** The
  cheap pre-checks stay for a good error message, but `GuardrailValidator` now
  runs `assertItemLimits()` as well as `assertOrderTotal()` after the add, which
  closes the stacking gap on the configurable paths where the line item's SKU is
  not the SKU that was requested. An over-cap add is rolled back, and a failed
  rollback is logged rather than silent.
- `PaymentLinkService` and the `place_order` formatter accept `OrderInterface`
  rather than the concrete `Order` class, so a custom order repository cannot
  trigger a `TypeError` on the replay path.
- `PaymentLinkProviderInterface::createLink()` documents `return_url` and
  `webhook_url`, which the service has always passed and the Stripe adapter has
  always consumed.
- `composer.json`: pinned Magento version ranges from 2.0.0, `angeo/module-mcp-server`
  raised to `^1.1` (annotations), plus `homepage`, `support`, `require-dev`,
  `autoload-dev` and AEO-relevant keywords.
- Added a unit suite (`Test/Unit`) pinning the annotation matrix, the guardrail
  config parsing, and the pay-by-link amount conversion — the annotation test
  exists specifically because this release had to reconcile two branches that
  disagreed about the matrix.
- Added `.gitattributes` so tests and CI config stay out of the Composer dist archive.

### Upgrade notes

```bash
composer require angeo/module-mcp-checkout:^2.1
bin/magento setup:upgrade
bin/magento setup:di:compile
bin/magento cache:flush
```

**Upgrading from 2.0.0:** `setup:upgrade` drops the unique key
`ANGEO_MCP_ORDER_LOG_QUOTE_ID` and adds `store_id` plus the
`angeo_mcp_agent_quote` table. The key is deliberately retained in
`db_schema_whitelist.json` so declarative schema can remove it — reservations
are written with `quote_id = 0`, so leaving that unique key in place would make
the second order attempt in any hour fail on a duplicate key. Do not prune the
whitelist entry.

Also check two settings that changed default in 1.1.0 and therefore change for
you now: **Demo Cleanup** ships off, and checkout tools require
`angeo_mcp/general/require_token = Yes` on the MCP server before they appear at
all.

**Upgrading from 1.1.0:** nothing to review; this is 1.1.0 plus the pay-by-link
and product-type features, both off or inert until configured.

Carts created before the upgrade are not in `angeo_mcp_agent_quote` and remain
covered by the in-tool checks only. They expire with normal quote lifetime.

## [1.1.0] — 2026-08-01

Security-focused release. **Upgrading is recommended for every 1.0.x
installation**, in particular any deployment relying on the hourly order caps.

### Security

- **Rate limits no longer fail open under concurrent calls.**
  `OrderRateLimiter` counted orders before the order was placed and inserted the
  audit row afterwards, so overlapping requests all read the same pre-order count
  and all passed. With a cap of 5, ten concurrent `place_order` calls placed ten
  orders. MCP clients issue tool calls concurrently by default, so this was
  reachable in normal operation. Slots are now reserved *before* the order and
  admission is decided by rank against the reservation's own row id, so N
  simultaneous requests get N distinct ranks and exactly `limit` are admitted.
  Reservations are released when the order fails, so a declining payment method
  no longer drains the hourly budget — and failed attempts now consume a slot for
  the duration of the attempt instead of being free.

- **Guardrails moved to the order choke point.** All limits previously lived in
  the MCP tool layer only. The masked `cart_id` handed to an agent is equally
  valid against Magento's own anonymous guest-cart REST endpoints
  (`POST /V1/guest-carts/{id}/items`, `PUT /V1/guest-carts/{id}/order`, …), which
  knew nothing about them — so anything holding a `cart_id` could add 500 units,
  ship to an excluded country, pick an excluded payment method and place the
  order outside every cap and the audit log. Carts created through `create_cart`
  are now recorded in `angeo_mcp_agent_quote`, and `Plugin\AgentOrderGuardrails`
  enforces the full guardrail set plus the rate limit inside
  `CartManagementInterface::placeOrder()`, whichever route reaches it. Carts not created
  by an agent are untouched.

- **Per-item quantity cap can no longer be stacked.** `add_to_cart` validated the
  requested increment, but Magento merges same-SKU additions into one line item
  and sums the quantity — so ten calls of `qty=5` against a cap of 5 produced a
  line item of 50. The cap now applies to the resulting quantity, and quantity
  and line-item counts are re-verified at order time.

- **Cart resolution is bound.** `CartResolver` resolved on `masked_id` alone. It
  now rejects carts belonging to another store view (which would otherwise be
  judged against the wrong store's limits), carts that already carry a
  `customer_id` (the "guest checkout only" promise was a comment, not a check),
  and — for mutating tools — carts that have already been ordered.

- **Country whitelist re-verified at `place_order`.** It was checked only in
  `get_shipping_methods` and `set_shipping_information`, so any later address
  change that did not come back through the MCP tool bypassed it.

- **Order total cap is currency-correct.** The cap was compared against
  `getGrandTotal()`, which is expressed in the quote currency and follows the
  shopper's currency selection — on a multi-currency store the effective cap
  moved with it. It is now compared against `getBaseGrandTotal()` in the store's
  base currency.

- **Rate-limit counters are per store.** `angeo_mcp_order_log` gained `store_id`,
  and both caps now count within the store. Previously the limits were configured
  per store but counted globally, so one store view consumed another's budget.

- **Client IP removed from order status history.** It is personal data and order
  comments are retained for the life of the order; the IP remains in
  `angeo_mcp_order_log` under the existing seven-day retention. The
  "placed by an AI agent via MCP" tag is unchanged.

### Changed

- **The demo cleanup cron ships disabled** (`angeo_mcp_checkout/cleanup/enabled`
  now defaults to `0`). It cancels orders in `new` / `pending_payment`, and the
  default allowed method `checkmo` leaves legitimate orders in exactly that state
  until the merchant marks them paid — so the previous default silently cancelled
  real bank-transfer orders 24 hours after they were placed. Log pruning still
  runs regardless of the switch, and now also clears reservations abandoned by a
  fatal error.
- `Config::isCleanupEnabled()` and `getCleanupOrderAgeHours()` are store-scoped,
  consistent with every other getter.
- The item rollback in `add_to_cart` logs when it cannot undo an over-cap
  addition instead of failing silently.
- The audit row is written by the guardrail plugin and can no longer turn a
  successfully placed order into an error response.

### Added

- `Model\GuardrailValidator` — one place where every non-rate guardrail is
  expressed, shared by the tool layer and the plugin so they cannot drift.
- `Model\AgentQuoteRegistry` and the `angeo_mcp_agent_quote` table.
- `Plugin\AgentOrderGuardrails`.
- `OrderRateLimiter::reserve()`, `confirm()`, `release()`.

### Internal API changes

- `CartResolver::getQuoteByMaskedId()` takes two new optional arguments,
  `?int $storeId` and `bool $requireActive`. Existing calls keep working, but
  omitting `$storeId` skips the store binding — pass it.
- `PlaceOrder`, `AddToCart`, `CreateCart` and `SetShippingInformation`
  constructors take additional dependencies. If you have `preference` or
  constructor-argument overrides for these classes, update them and run
  `bin/magento setup:di:compile`.
- `OrderRateLimiter::record()` was removed; use `reserve()` / `confirm()`.
- `assertAllowed()` remains, now documented as an advisory pre-check rather than
  the enforcement point.

### Upgrade notes

```bash
composer require angeo/module-mcp-checkout:^1.1
bin/magento setup:upgrade          # adds store_id + angeo_mcp_agent_quote
bin/magento setup:di:compile
bin/magento cache:flush
```

Carts created before the upgrade are not in `angeo_mcp_agent_quote` and will not
be recognised by the plugin — they remain covered by the in-tool checks only.
They expire with normal quote lifetime; no action is needed.

If you had deliberately enabled the cleanup cron, re-enable it after upgrading:
**Stores → Configuration → Angeo → MCP Checkout → Demo Cleanup**.

## [2.0.0]

Pay-by-link and product-type support, branched from 1.0.x before the 1.1.0
security work. Do not use it: see 2.1.0, which merged both lines.

## [1.0.1] — 2026-07-30

Covers 1.0.0 (2026-07-29) and 1.0.1.


- Initial public release: six MCP tools (`create_cart`, `add_to_cart`,
  `get_cart`, `get_shipping_methods`, `set_shipping_information`, `place_order`),
  server-side caps, payment and country whitelists, audit log, and the fail-safe
  that hides checkout tools when the MCP endpoint does not require a bearer
  token.
