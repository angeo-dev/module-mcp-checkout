# Changelog

All notable changes to `angeo/module-mcp-checkout` are documented here.
The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/)
and the project adheres to [Semantic Versioning](https://semver.org/).

## [2.0.0] - 2026-07-11

### Added
- **Tool annotations** (MCP `ToolAnnotations`) on all six checkout tools via
  the new `ToolAnnotationsInterface` from `angeo/module-mcp-server` 1.1.0 —
  honestly describing behavior for clients and directory review:
  - `get_cart`, `get_shipping_methods`: `readOnlyHint: true`;
  - `create_cart`, `add_to_cart`: mutating, non-destructive, **not**
    idempotent (a retried `create_cart` makes another cart; a retried
    `add_to_cart` adds more quantity);
  - `set_shipping_information`: mutating, non-destructive, idempotent;
  - `place_order`: `destructiveHint: true` **and** `idempotentHint: true` —
    the quote_id claim makes repeat calls return the original order;
  - `openWorldHint: false` everywhere (closed commerce domain).
- **Product type support in `add_to_cart`** beyond simple:
  - virtual products;
  - configurable products, two ways: pass the exact **variant SKU** (resolved
    to the parent + `super_attribute` buy request, so the cart line shows the
    proper configurable selection), or pass the **parent SKU + `options`**
    map (attribute code to option label or id). Missing/invalid selections
    fail with the full list of required attributes and available values, so
    the agent self-corrects in one round-trip;
  - grouped products fail with an actionable message listing the component
    SKUs to add individually;
  - bundle and downloadable products are declared out of scope with a clear
    error.
- **Pay by Link** (Stripe, Mollie, Adyen): agent orders can now be paid on a
  PSP-hosted page behind a secure link returned by `place_order`
  (`payment_url` in the tool response). Card and bank data never pass through
  Magento, the MCP transport, or the chat conversation — the GDPR/PCI-clean
  path for agentic checkout.
- New offline payment method `angeo_mcp_paylink` (pending-payment order state;
  cancelled by the existing cleanup cron if never paid).
- `PaymentLinkProviderInterface` + DI-extensible `ProviderPool` (same pattern
  as the MCP tool registry) with three built-in adapters calling PSP REST APIs
  directly — zero new composer dependencies:
  - Mollie Payment Links (`/v2/payment-links`),
  - Stripe Checkout Sessions (`/v1/checkout/sessions`, expiry clamped to 24h),
  - Adyen Pay by Link (`/paymentLinks`, Checkout API v70).
- Webhook endpoints flipping paid orders to `processing`:
  - `POST /angeo-mcp-checkout/webhook/stripe` — Stripe-Signature HMAC-SHA256
    verification with timestamp tolerance,
  - `POST /angeo-mcp-checkout/webhook/mollie` — fetch-back verification over
    the authenticated Mollie API,
  - `POST /angeo-mcp-checkout/webhook/adyen` — canonical HMAC verification of
    notification items; responds `[accepted]`.
- Admin configuration group **Pay by Link** with encrypted credential storage
  (`Magento\Config\Model\Config\Backend\Encrypted`) and per-provider field
  visibility.
- GDPR data minimization defaults: only amount, currency, and order reference
  are sent to the PSP; forwarding the customer email (for PSP receipts) is an
  explicit opt-in, OFF by default.

### Changed
- Requires `angeo/module-mcp-server` **^1.1** (ToolAnnotationsInterface and
  annotation serialization in `tools/list`).
- New Magento module dependencies: `module-payment`, `module-catalog`,
  `module-configurable-product`, `module-grouped-product`.
- `place_order` response: adds `payment_url` / `payment_link_expires_at` for
  paylink orders and instructs the agent to never collect card data in chat.
  Link generation is fail-soft: a PSP failure never fails an already-placed
  order.
- `place_order` idempotent replays now also return the previously generated
  payment link (persisted on the order payment `additional_information`).
- Tool description updated (safe-to-retry semantics, pay-by-link handling).

### Notes
- BREAKING (semver-major rationale): new required constructor dependency in
  the `PlaceOrder` tool and a changed `formatSuccess` payload shape
  (`payment_url` key may be present/null); integrations asserting the exact
  response shape should re-validate.
- The webhook deliberately does not create invoices or handle captures and
  refunds — pair with the PSP's official Magento module if the full payment
  lifecycle is required.

## [1.0.0] - 2026-07-10

### Added
- Six-tool MCP guest checkout lifecycle: `create_cart`, `add_to_cart`,
  `get_cart`, `get_shipping_methods`, `set_shipping_information`,
  `place_order`.
- Idempotent `place_order` keyed on `quote_id` (claim/finalize/release with a
  unique DB constraint; replays return the original order with
  `already_placed: true`).
- Empty-cart guard on `place_order`.
- Hard guardrails: order total cap, per-item and per-cart quantity limits,
  payment-method whitelist, destination-country whitelist, global and per-IP
  hourly rate limits.
- Order audit log, order tagging via status history, hourly cleanup cron for
  stale unpaid agent orders and orphaned idempotency claims.
- Pinned Magento dependency version ranges (2.4.6+).
