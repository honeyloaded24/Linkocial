# Public API v2 — AI Tools

> **Status: Purchase enabled.** The API exposes purchases from the existing AI Tools marketplace, using the configured Alaric or PixelSub provider for each product.

## Shared API conventions

- Base URL: `https://linkocial.com/api/v2`
- Authentication: `Authorization: Bearer YOUR_LINKOCIAL_API_KEY`
- The API-key owner must have an active, email-verified account.
- Success and error envelopes follow the [main v2 reference](../public-api-v2.md).
- All customer prices and wallet charges are in NGN.
- Every purchase requires a unique `Idempotency-Key` header containing 8–128 letters, numbers, dots, underscores, colons or hyphens.

## Enabled endpoints

| Method | Endpoint | Purpose |
|---|---|---|
| GET | `/catalog/ai-tools` | Active AI-tool products and current displayed NGN prices |
| GET | `/orders/ai-tools` | The authenticated user's AI-tool order history |
| POST | `/orders/ai-tools` | Purchase an AI-tool product |

## Purchase request

```http
POST /api/v2/orders/ai-tools
Authorization: Bearer YOUR_LINKOCIAL_API_KEY
Idempotency-Key: ai-tool-order-20261207-unique-001
Accept: application/json
Content-Type: application/json
```

```json
{
  "product_id": 123,
  "quantity": 1
}
```

- `product_id`: product ID returned by `GET /catalog/ai-tools`.
- `quantity`: integer from 1 to 9,999, further limited by the product's configured `max_quantity`.
- The server checks product activation and availability before charging.
- The server calculates the customer price using Linkocial's existing AI Tools pricing rules. Client-supplied prices are not accepted.
- Provider selection is taken from the product's configured provider (`alaric` or `pixelsub`); callers cannot choose or override the provider.

## Example request

```bash
curl --request POST \\
  --url https://linkocial.com/api/v2/orders/ai-tools \\
  --header 'Authorization: Bearer YOUR_LINKOCIAL_API_KEY' \\
  --header 'Idempotency-Key: ai-tool-order-20261207-unique-001' \\
  --header 'Accept: application/json' \\
  --header 'Content-Type: application/json' \\
  --data '{"product_id":123,"quantity":1}'
```

## Successful response

A newly submitted purchase returns HTTP 202. The response contains the Linkocial order summary. When credentials are delivered immediately, `data.delivered_items` contains them. If fulfilment is asynchronous, poll `GET /orders/ai-tools`; the completed order then includes its delivered credentials:

```json
{
  "success": true,
  "data": {
    "order": {
      "id": 456,
      "order_number": "AIT-ABC1234567",
      "product_id": 123,
      "product_name": "Example AI Tool",
      "provider": "pixelsub",
      "quantity": 1,
      "unit_price": "3000.00",
      "total_paid": "3000.00",
      "currency": "NGN",
      "status": "completed",
      "created_at": "2026-12-07T16:00:00.000000Z",
      "completed_at": "2026-12-07T16:00:02.000000Z"
    },
    "idempotency_replayed": false,
    "delivered_items": [
      {
        "item_index": 0,
        "credential": "EXAMPLE-CREDENTIAL"
      }
    ]
  }
}
```

The sample order and credential are illustrative. A purchase that remains in progress returns HTTP 202 with `provider_outcome=processing`. An ambiguous provider submission returns HTTP 202 with `provider_outcome=verification_required` and the order in `under_review`.

## Idempotency and retry behavior

- The client key is hashed together with the API-key owner's user ID and stored in the existing unique `ai_tool_orders.idempotency_key` column. The raw client key is not stored.
- The request fingerprint for `product_id` and `quantity` is stored separately.
- Retrying the same key and same payload returns the original order. A completed replay returns HTTP 200 and its delivered credentials; a pending or processing order returns HTTP 202.
- Reusing a key with a different product or quantity returns HTTP 409 (`IDEMPOTENCY_KEY_REUSED`).
- Account-level database locking serializes API purchases for the same user before the existing order key is checked and a provider submission is attempted.
- The same stable key is passed to the configured upstream provider as its idempotency key. If the first HTTP response is lost, retry with the exact same key and payload. Do not generate a new key for an uncertain purchase.

## Fulfilment and financial guarantees

1. The API delegates to the existing `AiToolsController::purchase` marketplace workflow. It does not create a second provider or wallet implementation.
2. The configured product provider determines whether Alaric or PixelSub receives the purchase. API callers cannot override provider routing or provider product identifiers.
3. The server calculates NGN retail pricing from the product's USDT cost, quantity tiers, exchange rate and configured AI Tools markup.
4. The existing atomic wallet debit and `ai_tools` debit ledger entry are used.
5. A confirmed provider success stores the delivered credentials using the existing encrypted-at-rest order-item model. Credentials are returned only for completed orders owned by the authenticated API account.
6. An explicit rejection during initial provider submission uses the existing AI Tools refund path and records the `ai_tools_refund` ledger credit. The API does not issue a second refund.
7. Provider timeouts and ambiguous transport outcomes are not treated as confirmed failures. The existing flow marks the order `under_review`, retains the debit and requires reconciliation. Do not retry with a new key or assume that a refund has occurred.
8. Orders that require asynchronous fulfilment continue through the existing polling job. Check `GET /orders/ai-tools` for status updates and delivered credentials. A later provider `FAILED` status is marked failed for investigation and is not automatically refunded by the polling job; the API reports `ORDER_FAILED_REVIEW_REQUIRED`. A provider-confirmed `REFUNDED` status is reconciled through the existing refund method. All order and delivery data remains scoped to the authenticated account.

## Error codes

| HTTP | Code | Meaning |
|---|---|---|
| 401 | `API_KEY_REQUIRED` / `INVALID_API_KEY` | Missing or invalid API key |
| 402 | `INSUFFICIENT_BALANCE` | Wallet balance is insufficient; no order or debit is created |
| 404 | `PRODUCT_UNAVAILABLE` | Product is missing or inactive |
| 409 | `IDEMPOTENCY_KEY_REUSED` | Key was already used with different purchase details |
| 409 | `PRODUCT_UNAVAILABLE` | Product is out of stock or otherwise unavailable |
| 422 | `IDEMPOTENCY_KEY_REQUIRED` | Missing or invalid idempotency key |
| 422 | `QUANTITY_OUT_OF_RANGE` | Quantity exceeds the product's configured maximum |
| 422 | `VALIDATION_ERROR` | Invalid product ID or quantity |
| 422 | `PROVIDER_REJECTED` | Provider explicitly rejected the initial purchase and the existing refund ledger entry is recorded |
| 422 | `ORDER_FAILED_REVIEW_REQUIRED` | A later provider status marked the order failed; no automatic refund was issued |
| 422 | `PROVIDER_REFUNDED` | Provider confirmed a refund and the existing refund workflow reconciled it |
| 500 | `PURCHASE_OUTCOME_UNRESOLVED` | Local purchase outcome could not be confirmed; check order history and retry only with the same idempotency key |

## Sensitive delivery data

AI-tool credentials may grant access to paid accounts or services. The API returns them only after completion and only to the authenticated owner. Responses use `Cache-Control: no-store`. Integrators must use HTTPS, avoid logging response bodies, and store credentials securely. Never share a user's order response with another account.
