# Public API v2 — Digital Logs

> **Status: Purchase enabled.** Digital-log purchases are available through the unified v2 API. The endpoint reuses Linkocial's existing local-inventory and Rakib Socials marketplace purchase workflows.

## Shared API conventions

- Base URL: `https://linkocial.com/api/v2`
- Authentication: `Authorization: Bearer YOUR_LINKOCIAL_API_KEY`
- The API key owner must have an active, email-verified account.
- Success and error envelopes follow the [main v2 reference](../public-api-v2.md).
- Monetary values are NGN.
- Every purchase requires an `Idempotency-Key` header containing 8–128 letters, numbers, dots, underscores, colons or hyphens.

## Enabled endpoints

| Method | Endpoint | Purpose |
|---|---|---|
| GET | `/catalog/digital-logs` | Active digital-log categories and products |
| GET | `/orders/digital-logs` | The authenticated user's order history |
| POST | `/orders/digital-logs` | Purchase a digital-log product |

## Purchase request

```http
POST /api/v2/orders/digital-logs
Authorization: Bearer YOUR_LINKOCIAL_API_KEY
Idempotency-Key: logs-order-20261207-unique-001
Accept: application/json
Content-Type: application/json
```

```json
{
  "product_id": 123,
  "quantity": 1
}
```

- `product_id`: product ID returned by `GET /catalog/digital-logs`.
- `quantity`: integer from 1 to 1,000, subject to current available stock.
- The server checks product activation, supported fulfilment type, stock, customer price and wallet balance.
- The server calculates the final price using the same retail pricing method as the marketplace. Client-supplied prices are not accepted.
- Purchasable external API products must be mapped to the active Rakib Socials integration. Local products are fulfilled from Linkocial's own inventory.

## Example request

```bash
curl --request POST \\
  --url https://linkocial.com/api/v2/orders/digital-logs \\
  --header 'Authorization: Bearer YOUR_LINKOCIAL_API_KEY' \\
  --header 'Idempotency-Key: logs-order-20261207-unique-001' \\
  --header 'Accept: application/json' \\
  --header 'Content-Type: application/json' \\
  --data '{"product_id":123,"quantity":1}'
```

## Successful response

A newly completed purchase returns HTTP 202. The response contains the Linkocial order summary and the purchased credentials in `data.delivered_items`:

```json
{
  "success": true,
  "data": {
    "order": {
      "id": 456,
      "product_id": 123,
      "product_name": "Example Digital Log",
      "quantity": 1,
      "unit_price": "1500.00",
      "total_cost": "1500.00",
      "currency": "NGN",
      "status": "completed",
      "created_at": "2026-12-07T16:00:00.000000Z"
    },
    "idempotency_replayed": false,
    "delivered_items": [
      {
        "details": "customer-delivery-content",
        "content": "customer-delivery-content"
      }
    ]
  }
}
```

The example delivery text is illustrative. Actual credentials are returned exactly as stored by the existing fulfilment flow. Where a local inventory item has a safe public attachment path, the response may also include `file_name` and `download_url`.

## Idempotency and retry behavior

- The idempotency key is unique per API-key owner and is stored on the created `log_orders` record with a hash of `product_id` and `quantity`.
- Retrying the same key with the same request returns the original order. A completed order replay returns HTTP 200 and its delivery data; a still-processing order remains HTTP 202.
- Reusing a key with different product or quantity details returns HTTP 409 (`IDEMPOTENCY_KEY_REUSED`).
- Concurrent duplicate requests are serialized using the account lock and protected by a database unique constraint. They cannot trigger a second wallet debit or supplier purchase.
- If the first request's HTTP response is lost, retry with the exact same key and payload. Do not create a new key until you intend to make a new purchase.

## Fulfilment and financial guarantees

1. The API invokes the existing `LogMarketplaceController::purchase` flow; it does not create a second marketplace implementation.
2. Local inventory is locked and marked sold in the existing transaction. If the requested items are no longer available, no order or wallet ledger entry is created.
3. Supplier products are restricted to the existing Rakib Socials mapping. The existing server-side retail price is charged in NGN.
4. Wallet deduction, debit ledger entry and order creation use the existing marketplace transaction path.
5. A confirmed supplier success completes the order and returns only the customer delivery fields. Supplier API keys and raw provider metadata are not returned.
6. A definitive supplier rejection uses the existing atomic refund and failed-order workflow. The API does not issue a second refund.
7. A timeout, connection exception or incomplete supplier credential response remains `processing`. The debit is retained pending reconciliation; the API does not blindly retry the supplier or refund an uncertain outcome.
8. Order history remains scoped to the API-key owner. Delivery data is returned only for that owner's completed purchase.

## Error codes

| HTTP | Code | Meaning |
|---|---|---|
| 401 | `API_KEY_REQUIRED` / `INVALID_API_KEY` | Missing or invalid API key |
| 402 | `INSUFFICIENT_BALANCE` | Wallet balance is insufficient; no order is created |
| 404 | `PRODUCT_UNAVAILABLE` | Product is missing, inactive or not supported by the current supplier integration |
| 409 | `IDEMPOTENCY_KEY_REUSED` | Key was already used with different purchase details |
| 409 | `INSUFFICIENT_STOCK` | Requested stock is unavailable; no purchase is created |
| 422 | `IDEMPOTENCY_KEY_REQUIRED` | Missing or invalid idempotency key |
| 422 | `VALIDATION_ERROR` | Invalid product ID or quantity |
| 422 | `PROVIDER_REJECTED` | Supplier definitively rejected the order and the existing refund flow marked it failed |
| 500 | `PURCHASE_NOT_CREATED` | Unexpected failure prevented order creation; check order history before retrying |

## Sensitive delivery data

Digital-log delivery can contain login credentials or other sensitive content. The API returns delivery only after the order is completed and only in the authenticated owner's purchase response. Responses use `Cache-Control: no-store`. Integrators must use HTTPS, keep API responses out of application logs, and store credentials securely. Never share a user's order ID or delivery response with another account.
