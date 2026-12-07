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
| GET | `/orders/smm` | The authenticated user's SMM orders |
| GET | `/orders/virtual-numbers` | The authenticated user's virtual-number orders |
| GET | `/orders/vtu` | The authenticated user's VTU orders |
| GET | `/orders/digital-logs` | The authenticated user's digital-log orders |
| GET | `/orders/ai-tools` | The authenticated user's AI-tool orders |

Every order-history endpoint is scoped to the API key owner. Pagination metadata is returned inside `data`.

## Product coverage and write operations

This release provides authenticated account, wallet, transaction, catalogue and order-history reads for the products listed above. **Purchase and account-changing operations are not enabled yet.** This includes SMM purchases, virtual-number purchases/cancellations/resends, VTU purchases, digital-log purchases and AI-tool purchases.

Do not treat a catalogue entry as a guarantee of live provider stock. Write endpoints will only be enabled after they reuse the existing Linkocial purchase services and preserve server-side pricing, wallet debit and ledger integrity, idempotency, provider outcome verification, and refund/concurrency protections. Until an operation is documented here as enabled, use the authenticated Linkocial dashboard.

eSIM, gift cards, brand promotion and residential proxies are not represented as purchasable API products until their production integrations are available.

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
