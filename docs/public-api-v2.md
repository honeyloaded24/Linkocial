# Linkocial Public API v2

Base URL: `https://linkocial.com/api/v2`

Machine-readable contract: [OpenAPI 3.1 specification](openapi/public-api-v2.yaml). The specification documents the v2 routes, authentication scheme, request parameters and payloads, and principal response status codes. The endpoint-specific guides below remain the source for detailed fulfilment and reconciliation behavior.

Linkocial v2 is the **single public integration API**. The legacy SMM reseller protocol and its aliases have been retired. All integrations must use the versioned v2 contract.

## Authentication

Generate an API key from the Linkocial profile and send it in the HTTP Authorization header:

```http
Authorization: Bearer YOUR_LINKOCIAL_API_KEY
Accept: application/json
```

The account must be active and its email verified. A newly generated key is displayed only once, so copy it to a secure secret store immediately; Linkocial cannot reveal it again. Generating a replacement invalidates the previous key, and deleting it revokes API access. Keys are stored as one-way hashes. Never put API keys in URLs, browser code, source control, or logs.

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

The API is rate-limited to 300 requests per minute per Bearer API key. Requests without a Bearer token are limited by client IP. If you receive HTTP `429`, pause and retry with backoff; do not rotate API keys or request parameters to work around the limit.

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
| GET | `/catalog/virtual-numbers/countries` | Virtual-number country catalogue (server query parameter) |
| GET | `/catalog/virtual-numbers/products` | Country-specific virtual-number services |
| GET | `/catalog/virtual-numbers/quote` | Live price and availability quote |
| POST | `/orders/virtual-numbers` | Purchase a virtual number (idempotency key required) |
| POST | `/orders/vtu` | Purchase airtime, data, electricity or cable TV (idempotency key required) |
| POST | `/orders/digital-logs` | Purchase a digital-log product (idempotency key required) |
| POST | `/orders/ai-tools` | Purchase an AI-tool product (idempotency key required) |
| POST | `/orders/smm` | Place an SMM order (idempotency key required) |
| GET | `/orders/smm` | The authenticated user's SMM orders |
| GET | `/orders/virtual-numbers` | The authenticated user's virtual-number orders |
| GET | `/orders/vtu` | The authenticated user's VTU orders |
| GET | `/orders/digital-logs` | The authenticated user's digital-log orders |
| GET | `/orders/ai-tools` | The authenticated user's AI-tool orders |

Every order-history endpoint is scoped to the API key owner. Pagination metadata is returned inside `data`.

## Product coverage and write operations

This release enables authenticated SMM, virtual-number, VTU, digital-log and AI-tool purchases in addition to account, wallet, transaction, catalogue and order-history reads. Virtual-number cancellation/resend are not enabled yet.

Do not treat a catalogue entry as a guarantee of live provider stock. The SMM purchase endpoint uses Linkocial's server-side pricing, wallet debit and ledger, and existing asynchronous provider router/refund job. The virtual-number purchase endpoint reuses the existing provider purchase workflow, including its stock checks, live quote validation, wallet/ledger handling, and unresolved-outcome protections. The VTU purchase endpoint reuses the existing airtime, data, electricity and cable workflows, including server-side plan pricing, existing wallet/ledger mutations and provider-outcome reconciliation. The digital-log purchase endpoint reuses the existing local-inventory and Rakib Socials marketplace workflows, including wallet/ledger mutations, stock handling, supplier reconciliation and refund protection. The AI-tool purchase endpoint delegates to the existing AI Tools marketplace workflow, including Alaric/PixelSub routing, server-side NGN pricing, wallet/ledger mutations, encrypted credential delivery, provider polling and refund/reconciliation protections. Other write endpoints will only be enabled after they preserve the same protections. Until an operation is documented here as enabled, use the authenticated Linkocial dashboard.

### Product-specific integration specifications

These documents describe the active product contracts or clearly label integrations that are still planned. Only call purchase operations explicitly listed above as enabled.

- [Virtual Numbers](public-api-v2/virtual-numbers.md)
- [VTU](public-api-v2/vtu.md) (purchase is enabled; this specification documents the active contract)
- [Digital Logs](public-api-v2/digital-logs.md) (purchase is enabled; this specification documents the active contract)
- [AI Tools](public-api-v2/ai-tools.md) (purchase is enabled; this specification documents the active contract)

eSIM, gift cards, brand promotion and residential proxies are not represented as purchasable API products until their production integrations are available.

## Digital-log purchase

Digital-log purchases are enabled through `POST /orders/digital-logs`. Send `product_id` from `GET /catalog/digital-logs`, `quantity`, and a unique `Idempotency-Key` header. The server calculates the current customer price and reuses the existing marketplace purchase flow.

Both local inventory and products mapped to Rakib Socials are supported. Completed purchases return the customer delivery items in the authenticated owner's response. Confirmed supplier failures use the existing refund flow; uncertain supplier outcomes remain processing and are not blindly refunded or resubmitted. See the [Digital Logs contract](public-api-v2/digital-logs.md) for request examples, delivery shape, error codes and sensitive-data handling.

## AI-tool purchase

AI-tool purchases are enabled through `POST /orders/ai-tools`. Send `product_id` from `GET /catalog/ai-tools`, `quantity`, and a unique `Idempotency-Key` header. The server calculates NGN pricing and uses the provider configured on the product.

The endpoint reuses the existing AI Tools marketplace purchase flow for Alaric and PixelSub, including wallet debits, provider idempotency, polling, encrypted credential delivery and existing confirmed-failure refund handling. Completed asynchronous deliveries are returned through `GET /orders/ai-tools`. Ambiguous provider outcomes remain under review and are not automatically refunded or resubmitted. A later provider `FAILED` status requires support review and is not automatically refunded. See the [AI Tools contract](public-api-v2/ai-tools.md) for request examples, responses and error codes.

## Virtual-number catalogue and purchase

Virtual-number provider selection uses the `server` query/body value: `server1`, `server2`, `server3` or `server4`. The default is `server1`.

### Discover countries and products

```bash
curl --get \
  --url 'https://linkocial.com/api/v2/catalog/virtual-numbers/countries' \
  --data-urlencode 'server=server1' \
  --header 'Authorization: Bearer YOUR_LINKOCIAL_API_KEY'
```

```bash
curl --get \
  --url 'https://linkocial.com/api/v2/catalog/virtual-numbers/products' \
  --data-urlencode 'country=187' \
  --data-urlencode 'server=server1' \
  --header 'Authorization: Bearer YOUR_LINKOCIAL_API_KEY'
```

Get a fresh quote immediately before purchase:

```bash
curl --get \
  --url 'https://linkocial.com/api/v2/catalog/virtual-numbers/quote' \
  --data-urlencode 'country=187' \
  --data-urlencode 'product=WhatsApp' \
  --data-urlencode 'server=server1' \
  --header 'Authorization: Bearer YOUR_LINKOCIAL_API_KEY'
```

The quote is informational and can change. The purchase flow independently revalidates live price and stock; do not rely on a cached quote as a reservation.

### Purchase a virtual number

```http
POST /api/v2/orders/virtual-numbers
Authorization: Bearer YOUR_LINKOCIAL_API_KEY
Idempotency-Key: vn-order-unique-20261207-001
Accept: application/json
Content-Type: application/json
```

```json
{
  "country": "187",
  "product": "WhatsApp",
  "server": "server1",
  "expected_price": 250.00
}
```

- `country` and `product` must match the selected provider catalogue.
- `server` is optional and defaults to `server1`.
- `expected_price` is optional. When supplied, the existing purchase flow requires reconfirmation if the live customer price has materially increased.
- A new purchase returns HTTP 202 Accepted with the Linkocial order ID, number details and status.
- An ambiguous provider timeout returns HTTP 202 with `provider_outcome=verification_required` and an `unresolved` order. Keep using the same idempotency key for retries; do not submit a new key while the provider outcome is unresolved.
- A repeated identical request replays the existing order without creating another purchase. Reusing the key with different request details returns HTTP 409.

### Virtual-number purchase errors

| HTTP | Error code | Meaning |
|---|---|---|
| 402 | INSUFFICIENT_BALANCE | Wallet balance is insufficient |
| 409 | NUMBER_UNAVAILABLE_OR_CONFLICT | Stock is unavailable, quote changed, or the order conflicts with a provider state |
| 422 | IDEMPOTENCY_KEY_REQUIRED | Missing or invalid idempotency key |
| 422 | VALIDATION_ERROR | Invalid country, product, server or price input |
| 429 | PURCHASE_IN_PROGRESS | Another purchase for this account is already being processed |
| 503 | PROVIDER_UNAVAILABLE | Live availability or provider service could not be confirmed |

The existing purchase flow preserves ambiguous provider outcomes for reconciliation rather than blindly retrying or refunding. When the provider confirms that no purchase occurred, the existing failure path removes the provisional purchase attempt and debit ledger row rather than recording a customer refund.

Virtual-number cancellation and resend/reuse are **not yet enabled** through the public API. Use the Linkocial dashboard for those actions.

## Purchase a VTU product

The unified endpoint supports four service types. Every request requires a unique `Idempotency-Key`; reuse that key only when retrying the exact same intended purchase. A new key represents a new purchase.

### Airtime

```http
POST /api/v2/orders/vtu
Authorization: Bearer YOUR_LINKOCIAL_API_KEY
Idempotency-Key: airtime-20261207-unique-001
Content-Type: application/json
```

```json
{
  "service_type": "airtime",
  "network": 1,
  "phone": "08012345678",
  "amount": 100
}
```

### Data

```json
{
  "service_type": "data",
  "network": 1,
  "phone": "08012345678",
  "plan": 123
}
```

The data plan ID must exist in the server-side data catalogue. The server calculates the customer price; any browser/client price is ignored.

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

The DisCo must be one supported by Linkocial's existing electricity service. The meter number, meter type and amount are validated before purchase.

### Cable TV

```json
{
  "service_type": "cable",
  "cablename": "dstv",
  "cableplan": "plan-id",
  "smart_card_number": "1234567890"
}
```

The package must exist in the server-side cable catalogue. The customer price is calculated on the server.

### VTU response and retry behavior

A new purchase returns HTTP 202 with `data.order`, including the Linkocial order ID, service type, network/provider category, recipient, plan or amount, NGN charge and current status. Provider references and raw provider responses are not exposed.

An identical retry returns the same order with `idempotency_replayed=true` and does not create another order or wallet debit. Reusing a key with different purchase details returns HTTP 409. The database enforces uniqueness per API-key owner and key, so concurrent identical requests cannot create a second VTU order.

Provider-confirmed success is returned as a completed order. A provider-confirmed failure is returned as `PROVIDER_REJECTED` with the reconciled order. Pending or ambiguous outcomes return HTTP 202 and retain the order for reconciliation; the API does not automatically retry the provider call or refund an uncertain purchase. Check `GET /orders/vtu` for later status updates.

### VTU error codes

| HTTP | Error code | Meaning |
|---|---|---|
| 402 | `INSUFFICIENT_BALANCE` | Wallet balance is insufficient; no VTU order is created |
| 404 | `PRODUCT_UNAVAILABLE` | Selected data plan or cable package is not in the active server-side catalogue |
| 409 | `IDEMPOTENCY_KEY_REUSED` | Key was already used with different purchase details |
| 422 | `IDEMPOTENCY_KEY_REQUIRED` | Missing or invalid Idempotency-Key |
| 422 | `VALIDATION_ERROR` | Invalid service type, recipient or purchase fields |
| 422 | `PURCHASE_NOT_CREATED` | Purchase did not start; no order was created |
| 422 | `PROVIDER_REJECTED` | Provider confirmed failure and the existing refund flow reconciled the order |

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
