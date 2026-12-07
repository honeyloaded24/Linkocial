# Public API v2 — Virtual Numbers (Planned)

> **Status: Purchase enabled.** Public v2 now supports country/product discovery, live quotes and idempotent virtual-number purchase. Cancellation and resend/reuse remain dashboard-only.

## Shared API conventions

- Base URL: `https://linkocial.com/api/v2`
- Authentication: `Authorization: Bearer YOUR_LINKOCIAL_API_KEY`
- The API key owner must have an active, email-verified account.
- JSON success and error envelopes follow [the v2 reference](../public-api-v2.md).
- Monetary values are NGN unless a field explicitly states another currency.
- Proposed purchase requests should require an `Idempotency-Key`; retry the same key only for the exact same intended purchase.

## Enabled catalogue and purchase endpoints

| Method | Endpoint | Status |
|---|---|---|
| GET | `/catalog/virtual-numbers/countries` | Enabled |
| GET | `/catalog/virtual-numbers/products` | Enabled |
| GET | `/catalog/virtual-numbers/quote` | Enabled; live quote, not a stock reservation |
| POST | `/orders/virtual-numbers` | Enabled; requires `Idempotency-Key` |

The purchase body accepts `country`, `product`, optional `server` (server1–server4, default server1), and optional `expected_price`. See the [main v2 API reference](../public-api-v2.md) for request examples and response/error behavior.

## Existing read endpoint

| Method | Endpoint | Status |
|---|---|---|
| GET | `/orders/virtual-numbers` | Implemented read endpoint; returns only the authenticated user's orders |

## Remaining planned write operations

The following route is a design target, not an active route:

| Proposed method | Proposed endpoint | Purpose |
|---|---|---|
| POST | `/orders/virtual-numbers/{order}/cancel` | Request cancellation after provider-state verification |
| POST | `/orders/virtual-numbers/{order}/resend` | Request a resend/reuse action only when supported by the provider and order state |

Cancellation and resend/reuse remain unavailable through the public API. Do not integrate against these proposed routes yet.

## Contract requirements before enabling

1. Validate service, country, availability and displayed price server-side. A catalogue item must not be treated as guaranteed live stock.
2. Do not debit the wallet until the purchase flow has a confirmed provider purchase outcome. If the provider confirms that no number was purchased, create no debit, credit, or wallet-ledger entry.
3. If the provider outcome is ambiguous (timeout, connection loss or uncertain server response), retain a recoverable pending state and reconcile with the provider. Do not interpret an ambiguous result as a definitive failure and automatically refund or submit a second purchase.
4. On cancellation, query/verify provider state first. If an SMS/code has arrived, cancellation must not incorrectly refund the user.
5. Apply expiry and no-code refund rules only after checking the provider's authoritative state and the configured product policy.
6. Make purchase, cancellation, expiry and refund processing race-safe and idempotent. A refund must never be applied twice.
7. Preserve the existing wallet transaction/ledger invariants and expose an order status that clients can poll through the existing history endpoint.
8. Never expose provider credentials or internal provider error payloads to API clients.

## Request/response schema

**Not finalized.** Service identifiers, country identifiers, rental duration, reuse options, provider-specific fields, response status values and lifecycle timestamps must be derived from the existing Linkocial virtual-number implementation and provider adapters before this contract is frozen.

## Error contract to define during implementation

The implementation must distinguish validation errors, unavailable stock, insufficient wallet balance, invalid order state, confirmed provider rejection, and ambiguous provider outcomes. HTTP status and stable error codes must be documented from the implemented behavior; do not collapse ambiguous outcomes into ordinary purchase failures.

## Enablement checklist

- [ ] Audit existing virtual-number purchase and provider adapter flows.
- [ ] Define request/response fields from verified implementation.
- [ ] Add idempotency and concurrency protections.
- [ ] Add tests for unavailable stock, provider rejection, ambiguous timeout, code-arrival/cancel race, expiry, duplicate refund and ledger reconciliation.
- [ ] Verify API-key user scoping and ensure provider secrets are never returned.
- [ ] Update the main v2 reference and in-app docs only after the endpoint is implemented and tested.
