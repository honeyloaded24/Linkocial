# Public API v2 — VTU (Planned)

> **Status: Design document only. Not enabled.** The current v2 API exposes the published data-plan catalogue and VTU order history. No public VTU purchase endpoint is available yet.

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
| GET | `/catalog/data-plans` | Implemented read endpoint |
| GET | `/orders/vtu` | Implemented read endpoint; returns only the authenticated user's orders |

## Planned write operation

| Proposed method | Proposed endpoint | Purpose |
|---|---|---|
| POST | `/orders/vtu` | Submit an eligible VTU/data/airtime transaction |

This is a design target, not an active route. Exact product types and request fields must be confirmed from the current VTU service implementation before the contract is frozen.

## Contract requirements before enabling

1. Validate the selected product, recipient, denomination/plan and current server-side price. Do not trust client-supplied prices.
2. Use the existing Linkocial pricing and wallet/ledger services; do not introduce a parallel balance mutation path.
3. Make each intended purchase idempotent so retries cannot create duplicate provider transactions or wallet debits.
4. Distinguish a confirmed provider rejection from an ambiguous timeout or lost response. An ambiguous result must remain pending/reconcilable; do not automatically refund or submit a second provider request until its outcome is known.
5. Apply a refund only when the provider outcome and existing product policy establish that the transaction failed. Prevent duplicate refunds under retries and concurrent callbacks.
6. Keep provider references and internal diagnostics private while returning a stable Linkocial order identifier and client-safe status.
7. Preserve authenticated-user scoping on all order reads.

## Request/response schema

**Not finalized.** Required recipient format, product identifiers, plan identifiers, amount/denomination fields, supported VTU transaction types and response statuses must be verified against the live code paths and provider adapters.

## Error contract to define during implementation

Document stable codes for invalid product/recipient, unavailable product, insufficient balance, duplicate idempotency key with mismatched payload, confirmed provider rejection and unresolved provider outcome. Exact HTTP statuses must match tested implementation behavior.

## Enablement checklist

- [ ] Audit all VTU purchase paths and provider callbacks.
- [ ] Confirm pricing and recipient validation rules.
- [ ] Implement idempotent purchase and atomic wallet/ledger mutation.
- [ ] Test success, confirmed rejection, ambiguous timeout, retry, duplicate callback/refund and ledger reconciliation.
- [ ] Verify API-key user scoping and redact provider secrets.
- [ ] Update the main v2 reference and in-app docs only after implementation and tests pass.
