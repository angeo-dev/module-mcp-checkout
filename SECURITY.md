# Security Policy

## Supported versions

| Version | Supported |
| --- | --- |
| 3.0.x | ✅ |
| 2.1.x | ❌ — has guardrail gaps fixed in 3.0.0 (see CHANGELOG), upgrade to 3.0.0 |
| 2.0.x | ❌ — branched before the 1.1.0 security work and does not contain it; upgrade to 3.0.0 |
| 1.1.x | ❌ — has guardrail gaps fixed in 3.0.0, upgrade to 3.0.0 |
| 1.0.x | ❌ — contains a rate-limiter concurrency bypass, upgrade to 3.0.0 |

## Reporting a vulnerability

**Please do not open a public GitHub issue for security problems.**

Email <info@angeo.dev> with:

- the version of `angeo/module-mcp-checkout` affected (and of `angeo/module-mcp-server`)
- what an attacker can do, and what access they need to start
- reproduction steps or a proof of concept
- your assessment of impact

You will get an acknowledgement within 3 working days and an assessment within 10. If the report is valid you will be credited in the release notes unless you prefer otherwise.

If you would rather use GitHub's private channel, [report it there](../../security/advisories/new) instead.

## Scope

In scope:

- Authentication or authorisation bypass
- Any path by which an AI agent, or a client impersonating one, exceeds a configured server-side limit
- Exposure of data an anonymous storefront visitor could not otherwise see
- Injection, SSRF, or path traversal through tool arguments, webhook bodies, or configuration values
- Forging or replaying a PSP webhook so an unpaid order is marked paid, or moving an order this module did not place
- Leaking PSP API keys, webhook secrets, or internal paths and SQL through error responses, tool results, or logs
- Information disclosure in error responses or logs

Out of scope:

- Misconfiguration of the merchant's own store — guest checkout left on with an unlimited order cap is a configuration decision, not a module vulnerability
- Vulnerabilities in Magento core or third-party extensions, which belong with those vendors
- Denial of service through request volume against an endpoint with rate limiting disabled
- Findings that require admin access to exploit
- The absence of invoice, capture and refund handling in the pay-by-link webhook — that lifecycle is deliberately out of scope, see README

## Where the boundary is

Since 1.1.0 the guardrails are enforced in `Plugin\AgentOrderGuardrails`, on
`Magento\Quote\Model\CartManagementInterface::placeOrder()` — not only inside the MCP
tools. That matters because the masked `cart_id` given to an agent is also a
valid credential for Magento's own anonymous guest-cart REST endpoints. Treat
`cart_id` as a bearer token: anything holding it can act on that cart, and the
caps are what limit the damage.

## A note on agentic modules

Modules in this suite deliberately expose functionality to AI agents, and one of them can place orders. The security boundary is that **every constraint is enforced server-side, in PHP** — not in a prompt, a tool description, or client configuration.

A report showing that a model can be persuaded to *attempt* something forbidden is expected behaviour and not a vulnerability. A report showing that an attempt *succeeds* past a server-side guardrail is a vulnerability, and we want to hear about it.

## Payment data

The pay-by-link flow exists so that card and bank details never reach Magento, the MCP transport, or the chat transcript. If you find any path by which payment credentials enter this module, the agent conversation, the order record, or the logs, treat it as critical and report it immediately.
