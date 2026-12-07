# Public API v2 — AI Tools (Planned)

> **Status: Design document only. Not enabled.** The current v2 API exposes the AI-tools catalogue and order history. No public AI-tool purchase/execution endpoint is available yet.

## Shared API conventions

- Base URL: `https://linkocial.com/api/v2`
- Authentication: `Authorization: Bearer YOUR_LINKOCIAL_API_KEY`
- The API key owner must have an active, email-verified account.
- JSON success and error envelopes follow [the v2 reference](../public-api-v2.md).
- Monetary values are NGN unless a field explicitly states another currency.
- Proposed purchase/execution requests should require an `Idempotency-Key`; retry the same key only for the exact same intended operation.

## Existing read endpoints

| Method | Endpoint | Status |
|---|---|---|
| GET | `/catalog/ai-tools` | Implemented read endpoint |
| GET | `/orders/ai-tools` | Implemented read endpoint; returns only the authenticated user's orders |

## Planned write operation

| Proposed method | Proposed endpoint | Purpose |
|---|---|---|
| POST | `/orders/ai-tools` | Submit an eligible AI-tool job or purchase |

This is a design target, not an active route. The request shape must reflect the actual input requirements and execution model of each AI tool; a single assumed payload must not be imposed on tools with different input types.

## Contract requirements before enabling

1. Validate the tool is active, available to the account and correctly configured before charging.
2. Calculate the customer charge on the server using the existing Linkocial pricing rules.
3. Use idempotency to prevent duplicate jobs and duplicate wallet debits when clients retry.
4. Define whether each tool executes synchronously or asynchronously from its real provider behavior. For asynchronous work, return a stable Linkocial job/order identifier and document how status/results are retrieved.
5. Distinguish confirmed provider failures from ambiguous timeouts. Reconcile uncertain submissions before retrying or refunding.
6. Apply wallet debits and any confirmed-failure refunds through existing atomic wallet/ledger paths. Prevent duplicate refunds under retries or concurrent processing.
7. Validate and bound user-supplied inputs, and avoid returning internal prompts, provider credentials, private upstream diagnostics or other users' data.
8. Scope job status and result retrieval to the authenticated API-key owner.

## Request/response schema

**Not finalized.** Tool identifiers, per-tool input schemas, file/input constraints, output formats, execution states, usage limits and pricing fields must be derived from each existing AI-tool implementation. Document tool-specific schemas rather than guessing a universal request body.

## Error contract to define during implementation

Document stable codes for unavailable tool, invalid tool input, input too large/unsupported, insufficient balance, duplicate idempotency key with mismatched payload, confirmed provider failure and unresolved provider outcome. Exact HTTP statuses and retryability must match tested behavior.

## Enablement checklist

- [ ] Inventory AI tools and their actual input/output contracts.
- [ ] Define per-tool schemas and execution lifecycle.
- [ ] Implement idempotent job creation and atomic wallet/ledger handling.
- [ ] Test valid/invalid inputs, successful execution, confirmed failure, ambiguous timeout, retry, duplicate refund and cross-user result access.
- [ ] Verify limits, sensitive-data handling and provider-secret redaction.
- [ ] Update the main v2 reference and in-app docs only after implementation and tests pass.
