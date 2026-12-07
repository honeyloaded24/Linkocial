# Linkocial Public API v2

Base URL: `https://linkocial.com/api/v2`

Linkocial v2 is the **single public integration API**. The legacy SMM reseller protocol and its aliases have been retired. All integrations must use the versioned v2 contract.

## Authentication

Send the existing API key from the Linkocial profile in the HTTP Authorization header:

```http
Authorization: Bearer YOUR_LINKOCIAL_API_KEY
Accept: application/json
```

The account must be active and its email verified. Never put API keys in URLs, browser code, source control, or logs. Rotate the key from the Linkocial profile if it is exposed.

## Response format

Successful responses:

```json
{ "success": true, "data": {} }
```

Errors:

```json
{
  "success": false,
  "error": {
    "code": "INVALID_API_KEY",
    "message": "The supplied API key is invalid."
  }
}
```

All monetary amounts are NGN unless a field explicitly says otherwise. Paginated endpoints accept `per_page` from 1 to 100.

## Available endpoints

| Method | Endpoint | Description |
|---|---|---|
| GET | `/` | API version and resource index |
| GET | `/account` | Authenticated account summary |
| GET | `/wallet` | Current NGN wallet balance |
| GET | `/wallet/transactions` | Wallet ledger history |
| GET | `/catalog/smm` | Active SMM service catalogue |
| GET | `/catalog/digital-logs` | Digital log categories and active products |
| GET | `/catalog/ai-tools` | AI tool products and current displayed NGN prices |
| GET | `/catalog/data-plans` | Published VTU data-plan catalogue |
| POST | `/orders/smm` | Place an SMM order (idempotency key required) |
| GET | `/orders/smm` | The authenticated user's SMM orders |
| GET | `/orders/virtual-numbers` | The authenticated user's virtual-number orders |
| GET | `/orders/vtu` | The authenticated user's VTU orders |
| GET | `/orders/digital-logs` | The authenticated user's digital-log orders |
| GET | `/orders/ai-tools` | The authenticated user's AI-tool orders |

Every order-history endpoint is scoped to the API key owner. Pagination metadata is returned inside `data`.

## Product coverage and write operations

This release enables authenticated SMM purchases in addition to account, wallet, transaction, catalogue and order-history reads. Virtual-number purchases/cancellations/resends, VTU purchases, digital-log purchases and AI-tool purchases are not enabled yet.

Do not treat a catalogue entry as a guarantee of live provider stock. The SMM purchase endpoint uses Linkocial's server-side pricing, wallet debit and ledger, and existing asynchronous provider router/refund job. Other write endpoints will only be enabled after they preserve the same protections. Until an operation is documented here as enabled, use the authenticated Linkocial dashboard.

### Planned integration specifications (not enabled)

These documents prepare the next product integrations. They describe design requirements only; proposed write routes and schemas are not live API contracts. Do not call them until the corresponding endpoint is implemented, tested and listed as enabled.

- [Virtual Numbers](public-api-v2/virtual-numbers.md)
- [VTU](public-api-v2/vtu.md)
- [Digital Logs](public-api-v2/digital-logs.md)
- [AI Tools](public-api-v2/ai-tools.md)

eSIM, gift cards, brand promotion and residential proxies are not represented as purchasable API products until their production integrations are available.

## Place an SMM order

Send the service ID, destination link and quantity. The service must be active and have an active provider mapping. Quantity must satisfy the service's minimum and maximum.

The Idempotency-Key header is required. Use a new unique key for each intended purchase and reuse the same key only when retrying that exact request after a timeout or uncertain network result. Reusing a key with different order details returns HTTP 409. A replay returns the original order and does not debit the wallet or dispatch another provider submission.

```http
POST /api/v2/orders/smm
Authorization: Bearer YOUR_LINKOCIAL_API_KEY
Idempotency-Key: your-unique-order-key-001
Accept: application/json
Content-Type: application/json
```

```json
{ "service_id": 123, "link": "https://instagram.com/example", "quantity": 1000 }
```

A successful new request returns HTTP 202 Accepted with the Linkocial order ID, charge in NGN and initial pending status. Provider processing happens asynchronously. Check GET /orders/smm for later status updates.

```bash
curl --request POST \
  --url https://linkocial.com/api/v2/orders/smm \
  --header 'Authorization: Bearer YOUR_LINKOCIAL_API_KEY' \
  --header 'Idempotency-Key: your-unique-order-key-001' \
  --header 'Accept: application/json' \
  --header 'Content-Type: application/json' \
  --data '{"service_id":123,"link":"https://instagram.com/example","quantity":1000}'
```

### SMM purchase errors

| HTTP | Error code | Meaning |
|---|---|---|
| 402 | INSUFFICIENT_BALANCE | Wallet balance is below the calculated charge; no order or ledger entry is created |
| 404 | SERVICE_UNAVAILABLE | Service is inactive or has no active provider mapping |
| 409 | IDEMPOTENCY_KEY_REUSED | The key was already used for different order details |
| 422 | IDEMPOTENCY_KEY_REQUIRED | Missing or invalid Idempotency-Key header |
| 422 | QUANTITY_OUT_OF_RANGE | Quantity is outside the service limits |
| 422 | VALIDATION_ERROR | Required order fields are invalid |

## Example

```bash
curl --request GET \
  --url https://linkocial.com/api/v2/wallet \
  --header 'Authorization: Bearer YOUR_LINKOCIAL_API_KEY' \
  --header 'Accept: application/json'
```

## Legacy endpoint retirement

The former SMM reseller API no longer accepts requests:

- `/api/v1` returns HTTP `410 Gone`.
- `/api` (the former root alias) returns HTTP `410 Gone`.
- `/v1` (the former direct alias) returns HTTP `410 Gone`.

The separate `/api/v1/public-stats` marketing statistics endpoint is not part of the reseller API and remains available.
