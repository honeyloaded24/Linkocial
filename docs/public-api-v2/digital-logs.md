# Public API v2 — Digital Logs (Planned)

> **Status: Design document only. Not enabled.** The current v2 API exposes the digital-logs catalogue and order history. No public digital-log purchase endpoint is available yet.

## Shared API conventions

- Base URL: `https://linkocial.com/api/v2`
- Authentication: `Authorization: Bearer YOUR_LINKOCIAL_API_KEY`
- The API key owner must have an active, email-verified account.
- JSON success and error envelopes follow [the v2 reference](../public-api-v2.md).
- Monetary values are NGN unless a field explicitly states another currency.
- Proposed purchase requests should require an `Idempotency-Key`; retry the same key only for the exact same intended purchase.

## Existing read endpoints

| Method | Endpoint | Status |
|---|---|---|
| GET | `/catalog/digital-logs` | Implemented read endpoint |
| GET | `/orders/digital-logs` | Implemented read endpoint; returns only the authenticated user's orders |

## Planned write operation

| Proposed method | Proposed endpoint | Purpose |
|---|---|---|
| POST | `/orders/digital-logs` | Purchase an eligible digital-log product |

This is a design target, not an active route. Product identifiers, required inputs, fulfilment behavior and delivery format must be confirmed from the current digital-log implementation.

## Contract requirements before enabling

1. Validate that the product is active and purchasable, and calculate the charge on the server.
2. Use the existing wallet and ledger services with atomic debit/order creation and an idempotency guarantee.
3. Define the fulfilment lifecycle from the actual supplier behavior. Distinguish accepted, processing, fulfilled and definitively failed states only where the implementation can prove them.
4. Do not refund solely because a supplier request timed out. Reconcile ambiguous supplier outcomes before retrying or refunding.
5. Prevent duplicate supplier submissions and duplicate refunds on retries, callbacks and concurrent requests.
6. Return only the customer-facing delivery fields required to use the purchased product. Never expose provider API keys, internal supplier credentials, hidden metadata or raw upstream error payloads.
7. If delivery contains credentials, tokens or other secrets, ensure they are returned only to the authenticated owner over HTTPS and are not written to application logs.
8. Keep all order history scoped to the API key owner.

## Request/response schema

**Not finalized.** Product-specific input fields, delivery payload structure, secret-handling rules, fulfilment states and retry policy must be established from the existing digital-log product code and supplier integration. Do not invent a generic payload that could misrepresent different log products.

## Error contract to define during implementation

Document stable codes for invalid/inactive product, invalid product-specific input, insufficient balance, duplicate idempotency key with mismatched payload, confirmed supplier failure and unresolved supplier outcome. Exact HTTP statuses must match tested behavior.

## Enablement checklist

- [ ] Audit product-specific validation and supplier fulfilment.
- [ ] Define a safe, documented delivery response for each product family.
- [ ] Implement idempotency, atomic wallet/ledger handling and supplier reconciliation.
- [ ] Test successful delivery, confirmed failure, ambiguous timeout, retries, duplicate callback/refund and unauthorized order access.
- [ ] Verify sensitive delivery data is not exposed to other users or logs.
- [ ] Update the main v2 reference and in-app docs only after implementation and tests pass.
