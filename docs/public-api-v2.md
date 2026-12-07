# Linkocial Public API v2

Base URL: `https://linkocial.com/api/v2`

This is a versioned JSON API for third-party integrations. It uses the API key already available in the user's Linkocial profile. The existing SMM reseller API at `/api/v1` is retained separately and is not changed by v2.

## Authentication

Send the existing API key in the HTTP Authorization header:

```http
Authorization: Bearer YOUR_LINKOCIAL_API_KEY
Accept: application/json
```

The account must be active and its email verified. Do not put API keys in URLs, browser code, source control, or logs. Rotate the key from the Linkocial profile if it is exposed.

## Response format

Successful v2 responses use:

```json
{ "success": true, "data": {} }
```

Errors use:

```json
{
  "success": false,
  "error": {
    "code": "INVALID_API_KEY",
    "message": "The supplied API key is invalid."
  }
}
```

All amounts are in NGN unless a field explicitly says otherwise. Paginated resources accept `per_page` from 1 to 100.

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

Every order-history endpoint is scoped to the API key owner. Pagination metadata is returned by Laravel's paginator inside `data`.

## Product coverage and purchase operations

The first v2 release establishes authenticated read access to account, wallet, catalogue and order-history data. Purchase, cancellation, resend, validation, top-up, withdrawal and payment-initiation operations are **not enabled in this release**. Do not treat a catalogue entry as a guarantee of live provider stock.

These write operations are being integrated separately by product. They must use Linkocial's existing provider checks, server-side pricing, wallet debit/ledger handling, idempotency, provider outcome verification and refund/concurrency protections. In particular, virtual-number cancellation and VTU refunds must retain their provider-confirmation safeguards. Until a write endpoint appears in this document as enabled, use the existing authenticated Linkocial dashboard.

eSIM, gift cards, brand promotion and residential proxies are not represented as purchasable API products until their production integrations are available.

## Example

```bash
curl --request GET \
  --url https://linkocial.com/api/v2/wallet \
  --header 'Authorization: Bearer YOUR_LINKOCIAL_API_KEY' \
  --header 'Accept: application/json'
```

## Legacy API

The existing SMM reseller API remains available at `https://linkocial.com/api/v1` with its established protocol. Existing integrations should continue using their current endpoint and payloads.
