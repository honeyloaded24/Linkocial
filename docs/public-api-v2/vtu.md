# Public API v2 — VTU

> **Status: Purchase enabled.** The unified v2 API supports airtime, data, electricity and cable TV purchases through the existing Linkocial VTU workflows.

## Shared API conventions

- Base URL: `https://linkocial.com/api/v2`
- Authentication: `Authorization: Bearer YOUR_LINKOCIAL_API_KEY`
- The API key owner must have an active, email-verified account.
- All monetary values are NGN.
- Every purchase requires an `Idempotency-Key` header containing 8–128 letters, numbers, dots, underscores, colons or hyphens.
- Reuse the same key only for the same intended purchase. A different payload with the same key returns HTTP 409.

## Enabled endpoints

| Method | Endpoint | Purpose |
|---|---|---|
| GET | `/catalog/data-plans` | Published data-plan catalogue |
| GET | `/orders/vtu` | Authenticated user's VTU order history |
| POST | `/orders/vtu` | Purchase airtime, data, electricity or cable TV |

## Purchase request

All purchase types use `POST /orders/vtu`. The required fields depend on `service_type`.

### Airtime

```json
{
  "service_type": "airtime",
  "network": 1,
  "phone": "08012345678",
  "amount": 100
}
```

- `network`: provider network ID.
- `phone`: recipient mobile number.
- `amount`: airtime face value in NGN; minimum ₦50.

### Data

```json
{
  "service_type": "data",
  "network": 1,
  "phone": "08012345678",
  "plan": 123
}
```

- `network`: network ID used by the published data catalogue.
- `phone`: recipient mobile number.
- `plan`: plan ID from `GET /catalog/data-plans`.
- The server resolves the customer price from its current plan catalogue. Client-supplied prices are not accepted.

### Electricity

```json
{
  "service_type": "electricity",
  "disco": "IBEDC",
  "meter_number": "12345678901",
  "meter_type": "Prepaid",
  "amount": 5000,
  "phone": "08012345678"
}
```

- `disco`: supported distribution company name, code or numeric ID.
- `meter_number`: customer meter number.
- `meter_type`: `Prepaid` or `Postpaid`.
- `amount`: payment amount in NGN; minimum ₦500.
- `phone`: customer contact number.

### Cable TV

```json
{
  "service_type": "cable",
  "cablename": "dstv",
  "cableplan": "plan-id",
  "smart_card_number": "1234567890"
}
```

- `cablename`: supported cable provider key/name.
- `cableplan`: package identifier from the existing server-side cable catalogue.
- `smart_card_number`: decoder/customer number.
- The server calculates the current customer price; no client price is accepted.

## Example request

```bash
curl --request POST \\
  --url https://linkocial.com/api/v2/orders/vtu \\
  --header 'Authorization: Bearer YOUR_LINKOCIAL_API_KEY' \\
  --header 'Idempotency-Key: airtime-unique-20261207-001' \\
  --header 'Accept: application/json' \\
  --header 'Content-Type: application/json' \\
  --data '{"service_type":"airtime","network":1,"phone":"08012345678","amount":100}'
```

## Response and lifecycle

A newly created purchase returns HTTP 202 with `success=true` and `data.order`. The order includes:

- `id`: Linkocial order ID
- `service_type`: airtime, data, electricity or cable
- `network`: network or provider category
- `recipient`: destination phone, meter or smart-card number
- `plan_or_amount`: selected plan or face/payment amount
- `charge`: final customer charge in NGN
- `status`: current Linkocial order status
- `created_at`: order creation time

A replay of the same request returns the same order with `idempotency_replayed=true`. Reusing the key with different purchase details returns HTTP 409.

Provider-confirmed success is represented by `completed`. Provider-confirmed failure is reconciled by the existing refund flow and returned as `PROVIDER_REJECTED`. Pending or ambiguous provider outcomes return HTTP 202 and retain the order for reconciliation. The API never automatically submits a second provider purchase or refunds an uncertain result. Poll `GET /orders/vtu` for updates.

## Financial and safety guarantees

1. The API calls the existing Linkocial VTU controller and provider adapter. It does not create a parallel wallet or provider integration.
2. Airtime and electricity markups, data-plan prices and cable package prices are calculated server-side.
3. Wallet deduction, debit ledger entry and VTU order creation remain in the existing transaction path.
4. Idempotency is persisted on the VTU order with a unique constraint per user and key. Concurrent duplicate requests cannot create a second order/debit.
5. The existing controller and webhook reconciliation remain responsible for confirmed provider failures and refunds. Ambiguous outcomes remain processing and are not blindly refunded.
6. Raw provider responses, credentials and internal provider references are not returned by the public API.
7. Order history remains scoped to the API-key owner.

## Error codes

| HTTP | Code | Meaning |
|---|---|---|
| 402 | `INSUFFICIENT_BALANCE` | Wallet balance is insufficient; no VTU order is created |
| 404 | `PRODUCT_UNAVAILABLE` | Data plan or cable package is not available in the server-side catalogue |
| 409 | `IDEMPOTENCY_KEY_REUSED` | Key was already used with different purchase details |
| 422 | `IDEMPOTENCY_KEY_REQUIRED` | Missing or invalid idempotency key |
| 422 | `INVALID_SERVICE_TYPE` | Unsupported service type |
| 422 | `VALIDATION_ERROR` | Invalid purchase fields |
| 422 | `PURCHASE_NOT_CREATED` | Purchase did not start and no order was created |
| 422 | `PROVIDER_REJECTED` | Provider confirmed failure and existing refund reconciliation completed |

## Not included

Meter/IUC validation, cancellation, status-changing actions and account/wallet mutations beyond purchase are not public VTU API operations. Use the authenticated Linkocial dashboard for those workflows.
