# Public API v2 — Virtual Numbers

> **Status: Purchase enabled.** Public v2 now supports country/product discovery, live quotes and idempotent virtual-number purchase. Cancellation and resend/reuse remain dashboard-only.

## Shared API conventions

- Base URL: `https://linkocial.com/api/v2`
- Authentication: `Authorization: Bearer YOUR_LINKOCIAL_API_KEY`
- The API key owner must have an active, email-verified account.
- JSON success and error envelopes follow [the v2 reference](../public-api-v2.md).
- Monetary values are NGN unless a field explicitly states another currency.
- Every purchase request requires an `Idempotency-Key`; retry the same key only for the exact same intended purchase.

## Enabled catalogue and purchase endpoints

| Method | Endpoint | Status |
|---|---|---|
| GET | `/catalog/virtual-numbers/countries` | Enabled |
| GET | `/catalog/virtual-numbers/products` | Enabled |
| GET | `/catalog/virtual-numbers/quote` | Enabled; live quote, not a stock reservation |
| POST | `/orders/virtual-numbers` | Enabled; requires `Idempotency-Key` |

The purchase body accepts `country` and `product`, optional `server` (`server1`–`server4`, default `server1`), and optional `expected_price` in NGN. The request must include `Idempotency-Key`. See the [main v2 API reference](../public-api-v2.md) for request examples and response/error behavior.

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

## Purchase guarantees

1. The API calls the existing virtual-number purchase workflow. It validates provider service, country, live stock and current price server-side; a catalogue or quote is not a stock reservation.
2. The existing workflow records a provisional wallet debit and purchase attempt atomically before contacting the provider. If the provider confirms that no purchase occurred, the existing no-purchase path restores the balance and removes the provisional attempt and debit ledger row; it does not create a customer refund credit.
3. If the provider outcome is ambiguous (timeout, connection loss, incomplete activation response or uncertain server result), the attempt remains recoverable as `unresolved`. Funds are retained for reconciliation; the API does not automatically refund or submit a second provider purchase.
4. API idempotency is persisted against the virtual-number order and tied to a hash of the request details. An identical retry replays the existing order; reusing the key with different details returns HTTP 409.
5. Order responses are scoped to the API-key owner. Provider credentials and internal provider diagnostics are not returned.
6. Cancellation, resend/reuse and expiry refund actions continue to use the existing dashboard workflow and are not public v2 write operations yet. Existing provider verification, SMS-arrival race protection and duplicate-refund controls remain unchanged.

## Request schema

| Field | Required | Description |
|---|---|---|
| `country` | Yes | Country ID from the selected provider's country catalogue |
| `product` | Yes | Service ID/name from the selected provider's product catalogue |
| `server` | No | `server1`, `server2`, `server3` or `server4`; defaults to `server1` |
| `expected_price` | No | Previously displayed customer price in NGN; the server still recalculates the live price |

## Purchase response

A new request returns HTTP 202 with `data.order`, containing `id`, `phone_number`, `country`, `operator`, `server`, `product`, `charge`, `currency`, `status`, `sms_code`, `sms_text`, `expires_at` and `created_at`. The response also includes `idempotency_replayed`. An ambiguous provider result is returned as HTTP 202 with `provider_outcome=verification_required` and order status `unresolved`. An identical replay returns HTTP 200.

## Purchase error codes

| HTTP | Error code / response | Meaning |
|---|---|---|
| 400 | `VIRTUAL_NUMBER_PURCHASE_FAILED` | Purchase rejected before provider fulfilment, for example when a safe customer price cannot be offered; the API reports the workflow's customer-facing message |
| 402 | `INSUFFICIENT_BALANCE` | Wallet balance is insufficient |
| 409 | `NUMBER_UNAVAILABLE_OR_CONFLICT` | Stock is unavailable, the live quote changed, or provider/order state conflicts |
| 422 | `IDEMPOTENCY_KEY_REQUIRED` | Missing or invalid idempotency key |
| 422 | `VALIDATION_ERROR` | Invalid purchase input |
| 429 | `PURCHASE_IN_PROGRESS` or rate-limit response | Another purchase is already processing, or the API's 300-requests-per-minute limit was reached; rate-limit responses use Laravel's `message` envelope |
| 500 | `VIRTUAL_NUMBER_PURCHASE_FAILED` | The purchase could not be finalized or confirmed; check order history before retrying |
| 503 | `PROVIDER_UNAVAILABLE` | Live availability/provider service could not be confirmed |
| 504 | `PROVIDER_OUTCOME_UNRESOLVED` | Provider request timed out; check order history and do not retry with a new idempotency key |

## Remaining work

- [ ] Add public API cancellation only after its provider verification and refund behavior is contract-tested.
- [ ] Add public API resend/reuse only after its provider-specific fee, idempotency and SMS-delivery behavior is contract-tested.
- [ ] Keep the existing dashboard cancellation, resend, expiry and refund protections unchanged.
