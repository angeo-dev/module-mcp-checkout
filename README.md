# Angeo_McpCheckout

Guest cart and checkout **MCP tools** for Magento 2 / Adobe Commerce.

Extends [`angeo/module-mcp-server`](https://packagist.org/packages/angeo/module-mcp-server) v1.1.0+ with six write tools that let an AI agent (Claude or any MCP client) complete a full **discovery → cart → checkout** flow against a real Magento store — with hard, server-side guardrails on every step.

> This is the transactional layer behind the "Watch an AI agent buy from Magento" demo at angeo.dev. The `module-mcp-server` read tools (`search_products`, `get_product`, `list_categories`, `get_store_info`) provide discovery; this module adds the cart and order tools that close the loop.

## Tools

| Tool | Purpose |
|---|---|
| `create_cart` | Create an empty guest cart, returns `cart_id` |
| `add_to_cart` | Add a product by SKU — simple, virtual, and configurable (variant SKU, or parent SKU + `options`); enforces qty / item-count / order-total caps |
| `get_cart` | Line items and totals |
| `get_shipping_methods` | Estimate shipping for a destination; enforces country whitelist |
| `set_shipping_information` | Address + email + shipping method; returns allowed payment methods and final totals |
| `place_order` | Places the order; enforces rate limits, total cap, payment whitelist; **idempotent** (a retry for the same cart returns the existing order, never a duplicate); tags and audit-logs the order |

Canonical agent flow: `search_products` → `add_to_cart` → `get_shipping_methods` → `set_shipping_information` → *user confirms total* → `place_order`. The SKU returned by the server's `search_products` / `get_product` feeds straight into `add_to_cart`.

### Tool annotations

Every tool declares MCP `ToolAnnotations` (via `ToolAnnotationsInterface` from `angeo/module-mcp-server` 1.1.0), and they honestly match runtime behavior — which is exactly what a Connectors Directory reviewer verifies:

| Tool | readOnly | destructive | idempotent |
|---|---|---|---|
| `get_cart`, `get_shipping_methods` | true | — | — |
| `create_cart` | false | false | **false** — a retry creates *another* cart |
| `add_to_cart` | false | false | **false** — a retry adds *more* quantity |
| `set_shipping_information` | false | false | true — same args converge to the same state |
| `place_order` | false | **true** | **true** — guaranteed by the quote_id claim (see below) |

`place_order` being both destructive *and* idempotent is the deliberate headline: the one irreversible action in the flow is also the one action that is safe to retry. `openWorldHint` is `false` across the board — these tools operate on a closed commerce domain. Per the MCP spec, annotations are hints for clients, not security boundaries; the guardrails above are what actually enforce behavior.

## How it plugs into module-mcp-server

Tools implement `Angeo\McpServer\Api\ToolInterface` (verified against v1.0.0):

- **Availability gating**: `isAvailable()` returns the admin enable flag, so when checkout is disabled the tools vanish from `tools/list` entirely — they never appear to agents, rather than failing at call time.
- **Error model**: business errors are thrown as `\InvalidArgumentException`, which the server maps to an `isError` **tool result** (structured, agent-readable) rather than a protocol error — exactly as the server contract requires. Internal errors are logged in full and returned as a generic actionable message; no paths or SQL ever reach the agent.
- **Registration**: `etc/di.xml` injects all six tools into `Angeo\McpServer\Model\Tool\ToolRegistry` via its `tools` array argument.

Requires `module-mcp-server` **1.1.0+** (for `ToolAnnotationsInterface` and annotation serialization in `tools/list`); no other server changes are needed.

## Security model

Disabled by default; every guardrail is enforced server-side — an agent (or a malicious MCP client) cannot bypass them regardless of prompting:

- **Guest checkout only.** Never touches customer accounts or stored payment data.
- **Payment method whitelist**, default `checkmo` (offline). Online methods must be explicitly allowed.
- **Order total cap** (default 100, store currency) — enforced at `add_to_cart` (with rollback of the offending item) and re-checked at `place_order`.
- **Qty / cart-size caps** (default 5 per item, 10 line items).
- **Rate limits**: global orders/hour (default 10) and per-IP orders/hour (default 10). **Important:** the server already rate-limits requests per client key (`REMOTE_ADDR|sha256(token)`), and cloud MCP clients like Claude connect from a *small pool of provider egress IPs* — so the **global** cap is the real safety valve here; the per-IP cap is a secondary brake for direct callers. Backed by a DB table (`angeo_mcp_order_log`), `open_basedir`-safe, doubling as an audit trail.
- **Country whitelist** for shipping (default `NL`). Note this is independent of Magento's own allowed-countries setting — both must permit the destination.
- **Idempotent `place_order`**: agent clients retry tool calls as a matter of course — a `place_order` whose response is lost to a timeout will be retried, and a naive implementation would create a second order. This module claims each cart by `quote_id` in `angeo_mcp_order_log` **before** the order is created, under a unique key, so a repeated or concurrent `place_order` for the same cart resolves to the original order and returns it (with `already_placed: true`) instead of placing a duplicate. Placement failures release the claim so a genuine retry still works.
- **Empty-cart guard**: `place_order` refuses an empty cart with an actionable message rather than producing a zero-total order.
- **Order tagging**: every agent order gets a status-history comment with the client IP.
- **Demo hygiene cron**: hourly job cancels unpaid agent orders older than 24h (configurable; disable for stores taking real agent orders).

## Installation

```bash
composer require angeo/module-mcp-checkout
bin/magento module:enable Angeo_McpCheckout
bin/magento setup:upgrade
bin/magento setup:di:compile
bin/magento cache:flush
```

Configure and enable at **Stores → Configuration → Angeo → MCP Checkout (AI Agents)**. Review every limit before enabling on a store with real payment methods.

### Store prerequisites (easy to miss)

1. **`angeo/module-mcp-server` enabled** (`angeo_mcp/general/enabled = 1`) and reachable over HTTPS.
2. **Guest checkout on**: Stores → Configuration → Sales → Checkout → *Allow Guest Checkout = Yes*. This module is guest-only.
3. **An offline payment method enabled** matching the whitelist: Sales → Payment Methods → *Check / Money Order* (`checkmo`). If none is enabled, `set_shipping_information` reports "no payment methods".
4. **A shipping method + carrier enabled** (e.g. Flat Rate) that serves your allowed countries.
5. **Cron running** (for the cleanup job).
6. **Salable products** in supported types: simple, virtual, and configurable are fully supported by `add_to_cart` since 2.0.0. Grouped products resolve to actionable guidance (add the components individually); bundle and downloadable products are out of scope for this release.

## Connecting Claude

`module-mcp-server` exposes `POST /mcp` (Streamable HTTP, single request/response — no SSE, which keeps Varnish/shared-hosting compatibility trivial). Two connection paths:

**Public demo (no auth)** — leave `angeo_mcp/general/require_token = No`. In Claude: Settings → Connectors → Add custom connector → URL `https://demo.angeo.dev/mcp` → Add, then enable it per conversation via the "+" menu. This is the frictionless "Try it yourself" path for the demo page.

**Authenticated (recommended for real stores)** — set `require_token = Yes`. Create a Magento Integration (System → Extensions → Integrations) granting only the `Angeo_McpServer::agent_access` resource, activate it, and use its **Access Token** as a Bearer token. Revoking the integration instantly cuts agent access. Note: the claude.ai custom-connector UI negotiates OAuth, not static bearer tokens; for static-token testing use the MCP Inspector or Claude Code (`claude mcp add --transport http ... -H "Authorization: Bearer <token>"`). For current connector steps see https://support.claude.com.

Deployment note: the server sets `Cache-Control: no-store` on `/mcp`, but add a Varnish VCL bypass for the route — full-page cache in front of `/mcp` is the #1 Magento-specific pitfall.

Example demo prompt:

> "I need a gift — a ceramic vase under €60, neutral colours, shipped to the Netherlands. Find options, compare them, and place the order to [address]."

## Design decisions

- **Magento service contracts, not HTTP self-calls**: `GuestCartManagementInterface`, `GuestCartItemRepositoryInterface`, `GuestShipmentEstimationInterface`, `GuestShippingInformationManagementInterface`, `GuestPaymentInformationManagementInterface`. Same code paths as core REST, no extra hop, compatible with checkout extensions on those contracts.
- **Compact tool outputs** with a `next_step` hint on each — verbose payloads measurably degrade agent decisions and waste context.
- **Fail-closed everywhere**: missing config, empty payment whitelist, or a breached cap block the order rather than falling back to something permissive.

## Idempotency & retries

MCP clients retry `tools/call` on transport errors, and `place_order` mutates real state, so idempotency is a correctness requirement, not a nicety. The guarantee here is keyed on the cart's `quote_id`:

1. On `place_order`, before doing anything, the tool checks `angeo_mcp_order_log` for an order already recorded against this `quote_id`. If found, it returns that order immediately with `already_placed: true`.
2. Otherwise it *claims* the quote by inserting a row (with a null `order_id`) under a **unique key on `quote_id`**. Two concurrent retries race on this insert; exactly one wins and proceeds, the loser resolves the winner's order.
3. Only after a successful claim is the order placed via `savePaymentInformationAndPlaceOrder`; the real `order_id` is then written back to the claimed row.
4. If placement throws, the claim is released so a legitimate later retry is not blocked.

Net effect: a given cart yields at most one order, regardless of how many times an agent calls `place_order`. The response shape is identical on the first call and on replays (aside from the `already_placed` flag), so agents that re-issue the call still get a clean success to report to the user.

> Scope note: idempotency is per **cart**. A brand-new cart is a new order by definition — if an agent creates a second cart with the same items and calls `place_order`, that is a second, intentional order. The guard protects against *retrying the same operation*, not against an agent deliberately ordering twice.

## Pay by Link (Stripe / Mollie / Adyen) — v2.0.0

The structural problem with agentic payments is simple: **no card number may ever appear in a chat transcript** — not for PCI DSS, not for GDPR, not for basic sanity. Pay by Link resolves it by splitting the flow:

1. The agent places the order with the `angeo_mcp_paylink` payment method; the order lands in **pending payment**.
2. The module calls the configured PSP and gets back an opaque, hosted payment link, which `place_order` returns as `payment_url` (with `payment_link_expires_at`).
3. The agent shows the link to the customer, who pays **directly on the PSP page** — Stripe, Mollie, or Adyen. Magento, the MCP transport, and the conversation never see payment credentials.
4. The PSP webhook confirms the payment and the module flips the order to **processing** (signature-verified, idempotent, gated to paylink orders in pending state only).
5. If the link is never paid, the existing cleanup cron cancels the order after the configured age — align the cron age with the link validity.

Setup:

1. Enable the **Pay by secure payment link** method (Sales > Payment Methods) and add `angeo_mcp_paylink` to *Allowed Payment Methods* in the module config.
2. In **Pay by Link** config, pick a provider and paste its API credentials (stored encrypted).
3. Register the webhook with the PSP:
   - Stripe: endpoint `https://<store>/angeo-mcp-checkout/webhook/stripe`, event `checkout.session.completed`; paste the signing secret into config.
   - Mollie: nothing to register — the webhook URL is attached to every link automatically.
   - Adyen: standard webhook to `https://<store>/angeo-mcp-checkout/webhook/adyen` with an HMAC key; paste the key (hex) into config.
4. Test with the PSP's test credentials before going live (Adyen additionally needs the live URL prefix for live mode).

Scope: the webhook marks orders paid; invoices, captures, and refunds are deliberately out of scope — pair with the PSP's official Magento integration if you need the full payment lifecycle. Zero-decimal currencies (JPY, KRW, ...) are rejected fail-closed by the Stripe/Adyen adapters in this release. PSP REST APIs evolve; the endpoints used are long-stable, but re-verify against the provider docs referenced in each adapter's docblock when upgrading.

Extensibility: additional PSPs can be added from any module by implementing `Angeo\McpCheckout\Api\PaymentLinkProviderInterface` and registering the adapter in the `ProviderPool` via `di.xml` — the same pattern as the MCP tool registry.

## GDPR notes

This module is built data-minimal by default; here is the processing map a merchant needs for their records (Art. 30) and privacy policy:

- **What the PSP receives**: amount, currency, and the order increment id (as reference/description). The customer email is forwarded **only** if the merchant enables the explicit opt-in (for the PSP's receipt flow; Mollie payment links take no email at all). Name, address, and cart contents are never sent.
- **What the chat/agent sees**: the opaque payment URL and the order number — no payment credentials, ever. The tool description instructs the agent to refuse card data in conversation.
- **Roles**: the merchant is the controller; Stripe/Mollie/Adyen act per their own DPAs (processor or independent controller depending on the service — link their DPAs from your privacy policy).
- **Audit log**: `angeo_mcp_order_log` stores the client IP for rate limiting and fraud prevention (legitimate interest, Art. 6(1)(f)); rows are pruned after 7 days by cron. Note that for cloud-hosted agents the IP identifies the AI provider's egress pool, not the person.
- **Order status history** comments contain no personal data beyond what the sales order itself already holds; erasure requests are handled through standard Magento order anonymization procedures.
- **Retention alignment**: unpaid pay-by-link orders are cancelled by the cleanup cron, so abandoned agent checkouts don't accumulate personal data indefinitely.

This is engineering documentation, not legal advice — have your DPO or counsel review the privacy-policy wording.

## Requirements

- PHP 8.1–8.4 (matches `module-mcp-server`)
- Magento Open Source / Adobe Commerce 2.4.6+
- `angeo/module-mcp-server` ^1.1

## License

MIT — see [LICENSE](LICENSE).
