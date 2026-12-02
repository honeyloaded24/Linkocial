<?php

namespace App\Services;

use App\Exceptions\ProviderTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Http\Client\Pool;
use Illuminate\Support\Str;

class SmsBowerService
{
    protected string $baseUrl = 'https://smsbower.page/stubs/handler_api.php';
    protected ?string $apiKey;

    public function __construct()
    {
        $this->apiKey = \App\Models\Setting::get('smsbower_api_key');
    }

    protected function request(array $params, int $timeout = 15): \Illuminate\Http\Client\Response
    {
        if (empty($this->apiKey)) {
            throw new \RuntimeException('Server 3 API key is not configured.');
        }

        return Http::timeout($timeout)->get($this->baseUrl, array_merge([
            'api_key' => $this->apiKey,
        ], $params));
    }

    public function getCountries(): array
    {
        $response = $this->request(['action' => 'getCountries'], 20);
        if (!$response->successful()) {
            throw new \RuntimeException('Server 3 could not retrieve countries.');
        }

        $data = $response->json();
        if (!is_array($data)) {
            throw new \RuntimeException('Server 3 returned an invalid countries response.');
        }

        $countries = [];
        foreach ($data as $key => $row) {
            if (!is_array($row)) {
                continue;
            }
            $id = $row['id'] ?? $row['ID'] ?? (is_numeric($key) ? $key : null);
            $name = $row['eng'] ?? $row['name'] ?? null;
            if ($id === null || !$name) {
                continue;
            }
            $countries[] = [
                'ID' => (string) $id,
                'name' => (string) $name,
                'cc' => (string) ($row['prefix'] ?? $row['code'] ?? ''),
            ];
        }

        return $countries;
    }

    public function getServices(): array
    {
        $response = $this->request(['action' => 'getServicesList'], 20);
        if (!$response->successful()) {
            throw new \RuntimeException('Server 3 could not retrieve services.');
        }

        $data = $response->json();
        $rows = $data['services'] ?? $data;
        if (!is_array($rows)) {
            throw new \RuntimeException('Server 3 returned an invalid services response.');
        }

        $services = [];
        foreach ($rows as $key => $row) {
            if (is_array($row)) {
                $code = $row['code'] ?? $row['id'] ?? null;
                $name = $row['name'] ?? null;
            } else {
                $code = is_string($key) ? $key : null;
                $name = is_scalar($row) ? (string) $row : null;
            }
            if ($code !== null && $name !== null && trim((string) $name) !== '') {
                $services[] = ['code' => (string) $code, 'name' => (string) $name];
            }
        }

        return $services;
    }

    protected function countryKey(string $name): string
    {
        $key = Str::lower(preg_replace('/[^a-z0-9]/i', '', $name) ?? '');
        $aliases = [
            'unitedstates' => 'usa',
            'unitedstatesofamerica' => 'usa',
            'us' => 'usa',
            'unitedkingdom' => 'uk',
            'greatbritain' => 'uk',
            'uk' => 'uk',
            'uae' => 'unitedarabemirates',
            'southkorea' => 'korea',
            'republicofkorea' => 'korea',
            'northkorea' => 'koreademocraticpeoplesrepublic',
        ];

        return $aliases[$key] ?? $key;
    }

    protected function goldPartnersFromResponse(array $data, string $countryName): array
    {
        $target = $this->countryKey($countryName);
        foreach ($data as $countryKey => $partners) {
            if ($this->countryKey((string) $countryKey) !== $target || !is_array($partners)) continue;
            $eligible = [];
            foreach ($partners as $partnerId => $details) {
                if (!is_array($details)) continue;
                $price = (float) ($details['price'] ?? 0);
                $count = (int) ($details['count'] ?? 0);
                if ($price > 0 && (string) $partnerId !== '') {
                    $eligible[] = ['id' => (string) ($details['provider_id'] ?? $partnerId), 'price' => $price, 'count' => $count];
                }
            }
            usort($eligible, fn ($a, $b) => $a['price'] <=> $b['price']);
            return $eligible;
        }
        return [];
    }

    protected function getGoldTopCountries(string $serviceCode): array
    {
        return Cache::remember('smsbower_gold_top_' . md5($serviceCode), now()->addMinutes(15), function () use ($serviceCode) {
            $response = $this->request(['action' => 'getTopCountriesByService', 'service' => $serviceCode], 15);
            if (!$response->successful()) throw new \RuntimeException('Server 3 could not retrieve Gold supplier availability.');
            $json = $response->json();
            if (!is_array($json)) throw new \RuntimeException('Server 3 returned an invalid Gold supplier response.');
            return $json;
        });
    }

    protected function hasCountryInGoldResponse(array $data, string $countryName): bool
    {
        $target = $this->countryKey($countryName);
        foreach ($data as $countryKey => $partners) {
            if ($this->countryKey((string) $countryKey) === $target && is_array($partners)) return true;
        }
        return false;
    }

    protected function findGoldPartners(string $serviceCode, string $countryName): array
    {
        return $this->goldPartnersFromResponse($this->getGoldTopCountries($serviceCode), $countryName);
    }

    /**
     * Parse country-specific getPricesV3 data. Unlike getTopCountriesByService,
     * this endpoint is queried for one country and is not limited to top-ten countries.
     */
    protected function countryServiceOffers(array $data, string|int $country, string $service): array
    {
        $countryData = $data[(string) $country] ?? $data[(int) $country] ?? null;
        if (!is_array($countryData) && count($data) === 1) $countryData = reset($data);
        if (!is_array($countryData)) return [];

        $serviceData = $countryData[$service] ?? null;
        if (!is_array($serviceData) && count($countryData) === 1) $serviceData = reset($countryData);
        if (!is_array($serviceData)) return [];

        $offers = [];
        foreach ($serviceData as $providerKey => $details) {
            if (!is_array($details)) continue;
            $providerId = (string) ($details['provider_id'] ?? $providerKey);
            $price = (float) ($details['price'] ?? $details['cost'] ?? 0);
            $stock = (int) ($details['count'] ?? 0);
            if ($providerId === '' || $price <= 0 || $stock <= 0) continue;
            $offers[] = ['id' => $providerId, 'price' => $price, 'stock' => $stock];
        }
        usort($offers, fn ($a, $b) => $a['price'] <=> $b['price']);
        return $offers;
    }

    /**
     * Resolve live price and stock from getPricesV3, intersected strictly with
     * the Gold-ranked partner IDs returned for this exact service/country.
     */
    /**
     * Keep only the middle Gold price bands. The cheapest and most expensive
     * distinct Gold prices are excluded; all suppliers sharing a retained
     * middle price remain eligible. Fewer than three distinct price bands
     * means there is no defensible middle-priced supplier.
     */
    protected function middlePricedOffers(array $offers): array
    {
        $prices = array_values(array_unique(array_map(
            fn ($offer) => (float) ($offer['price'] ?? 0),
            array_filter($offers, fn ($offer) => is_array($offer) && (float) ($offer['price'] ?? 0) > 0)
        )));
        sort($prices, SORT_NUMERIC);

        if (count($prices) < 3) {
            return [];
        }

        $lowest = $prices[0];
        $highest = $prices[count($prices) - 1];
        $middle = array_values(array_filter($offers, function ($offer) use ($lowest, $highest) {
            $price = (float) ($offer['price'] ?? 0);
            return $price > $lowest && $price < $highest;
        }));

        usort($middle, fn ($a, $b) => $a['price'] <=> $b['price']);
        return $middle;
    }

    protected function supplierMaxPrice(float $providerPrice, ?float $maxPrice): float
    {
        if ($providerPrice <= 0) {
            return 0.0;
        }

        return $maxPrice !== null && $maxPrice > 0
            ? min($maxPrice, $providerPrice)
            : $providerPrice;
    }

    public function getLiveGoldOffer(string|int $country, string $service): array
    {
        $countries = $this->getCountries();
        $countryRow = collect($countries)->first(fn ($row) => (string) $row['ID'] === (string) $country);
        if (!$countryRow) {
            return [];
        }

        return $this->resolveLiveGoldOffer($country, $service, $countryRow);
    }

    /**
     * Build the customer catalogue using the same live Gold supplier selection
     * and middle-price-band rules as the selected-service quote.
     *
     * The country list is fetched once, while each service is verified against
     * its own current Gold ranking and getPricesV3 response. Results are cached
     * briefly to avoid repeating the provider calls on every catalogue refresh.
     */
    public function getLiveGoldCatalogueForCountry(string|int $country, array $catalogue): array
    {
        $cacheKey = 'smsbower_live_gold_catalogue_v1_' . $country;

        return Cache::remember($cacheKey, now()->addMinutes(2), function () use ($country, $catalogue) {
            $countries = $this->getCountries();
            $countryRow = collect($countries)->first(
                fn ($row) => (string) ($row['ID'] ?? '') === (string) $country
            );

            if (!$countryRow) {
                return [];
            }

            $liveCatalogue = [];
            $seenServices = [];

            foreach ($catalogue as $item) {
                $serviceCode = (string) ($item['service'] ?? '');
                $serviceName = trim((string) ($item['service_name'] ?? ''));

                if ($serviceCode === '' || $serviceName === '' || isset($seenServices[$serviceCode])) {
                    continue;
                }

                $seenServices[$serviceCode] = true;

                try {
                    // Match getLiveQuote(): refresh the Gold ranking before
                    // applying the existing Gold eligibility and price-band rules.
                    Cache::forget('smsbower_gold_top_' . md5($serviceCode));
                    $offer = $this->resolveLiveGoldOffer($country, $serviceCode, $countryRow);

                    if (empty($offer['provider_ids']) || (float) ($offer['price'] ?? 0) <= 0
                        || (int) ($offer['stock'] ?? 0) <= 0) {
                        continue;
                    }

                    $liveCatalogue[] = [
                        'service' => $serviceCode,
                        'service_name' => $serviceName,
                        'price' => (float) $offer['price'],
                        'count' => (int) $offer['stock'],
                    ];
                } catch (\\Throwable $e) {
                    Log::warning('SMSBower live catalogue quote failed for a service; hiding unverified price.', [
                        'country' => (string) $country,
                        'service' => $serviceCode,
                        'error' => $e->getMessage(),
                    ]);
                }
            }

            return $liveCatalogue;
        });
    }

    /**
     * Use one source of truth for both the customer catalogue and live quote:
     * Gold membership from getTopCountriesByService, intersected with live
     * getPricesV3 stock/prices, then filtered to the middle Gold price bands.
     */
    protected function customerQuotePrice(array $offers): float
    {
        if (empty($offers)) {
            return 0.0;
        }

        // The purchase routine attempts retained middle-band suppliers in ascending
        // price order. Quote the first/cheapest eligible band, not the most expensive
        // fallback band, so customers are not charged for a supplier that was not used.
        return (float) min(array_column($offers, 'price'));
    }

    protected function resolveLiveGoldOffer(string|int $country, string $service, array $countryRow): array
    {
        // The Gold endpoint exposes only its top 10 countries per service.
        // When the selected country is absent, use its country-specific getPricesV3
        // response rather than incorrectly treating it as having no services.
        $goldPartners = [];
        $countryIsRanked = false;
        try {
            $goldData = $this->getGoldTopCountries($service);
            $countryIsRanked = $this->hasCountryInGoldResponse($goldData, $countryRow['name']);
            if ($countryIsRanked) {
                $goldPartners = $this->goldPartnersFromResponse($goldData, $countryRow['name']);
            }
        } catch (\Throwable $e) {
            Log::warning('Server 3 Gold country ranking unavailable; falling back to country-specific live prices.', [
                'service' => $service, 'country' => $country, 'error' => $e->getMessage(),
            ]);
        }

        $response = $this->request([
            'action' => 'getPricesV3',
            'service' => $service,
            'country' => $country,
        ], 15);
        if (!$response->successful()) {
            throw new \RuntimeException('Server 3 could not verify live supplier stock and pricing.');
        }

        $data = $response->json();
        if (!is_array($data)) {
            throw new \RuntimeException('Server 3 returned invalid live pricing data.');
        }

        $offers = $this->countryServiceOffers($data, $country, $service);
        if ($countryIsRanked) {
            $goldIds = array_map('strval', array_column($goldPartners, 'id'));
            $offers = array_values(array_filter($offers, fn ($offer) => in_array((string) $offer['id'], $goldIds, true)));
        }

        $offers = $this->middlePricedOffers($offers);
        if (empty($offers)) return [];

        return [
            'price' => $this->customerQuotePrice($offers),
            'stock' => array_sum(array_column($offers, 'stock')),
            'providers' => $offers,
            'provider_ids' => array_values(array_unique(array_column($offers, 'id'))),
        ];
    }

    /**
     * Build the country catalogue with one provider request. SMSBower's
     * getPrices endpoint returns every service for the selected country;
     * getTopCountriesByService is intentionally limited to ten countries
     * and must not be used as the country catalogue source.
     */
    protected function parseCountryPricesResponse(array $data, string|int $country, string $countryName, array $services): array
    {
        $countryData = $data[(string) $country] ?? $data[(int) $country] ?? null;

        if (!is_array($countryData)) {
            $target = $this->countryKey($countryName);
            foreach ($data as $countryKey => $rows) {
                if (is_array($rows) && $this->countryKey((string) $countryKey) === $target) {
                    $countryData = $rows;
                    break;
                }
            }
        }

        if (!is_array($countryData) && count($data) === 1) {
            $countryData = reset($data);
        }
        if (!is_array($countryData)) return [];

        $names = [];
        foreach ($services as $service) {
            $code = (string) ($service['code'] ?? '');
            $name = trim((string) ($service['name'] ?? ''));
            if ($code !== '' && $name !== '') $names[$code] = $name;
        }

        $items = [];
        foreach ($countryData as $code => $details) {
            if (!is_array($details) || !isset($names[(string) $code])) continue;
            $price = (float) ($details['cost'] ?? $details['price'] ?? 0);
            $count = (int) ($details['count'] ?? 0);
            if ($price <= 0 || $count <= 0) continue;

            $items[] = [
                'service' => (string) $code,
                'service_name' => $names[(string) $code],
                // This is a discovery price only. The selected service is
                // re-quoted against live Gold/provider prices before purchase.
                'price' => $price,
                'count' => $count,
            ];
        }

        return $items;
    }

    public function getPricesForCountry(string|int $country): array
    {
        $cacheKey = 'smsbower_country_catalogue_v6_' . $country;

        return Cache::remember($cacheKey, now()->addMinutes(2), function () use ($country) {
            $countries = $this->getCountries();
            $countryRow = collect($countries)->first(fn ($row) => (string) $row['ID'] === (string) $country);
            if (!$countryRow) return [];

            $services = $this->getServices();
            if (empty($services)) {
                throw new \RuntimeException('Server 3 returned no services from its service catalogue.');
            }

            // One country-specific request replaces hundreds of sequential/
            // batched per-service calls that could exceed the web request timeout.
            $response = $this->request([
                'action' => 'getPrices',
                'country' => $country,
            ], 25);

            if (!$response->successful()) {
                throw new \RuntimeException('Server 3 could not retrieve the selected country service catalogue (HTTP ' . $response->status() . ').');
            }

            $data = $response->json();
            if (!is_array($data)) {
                throw new \RuntimeException('Server 3 returned an invalid country prices response.');
            }

            return $this->parseCountryPricesResponse($data, $country, $countryRow['name'], $services);
        });
    }

    public function buyNumber(string|int $country, string $service, ?float $maxPrice = null): array
    {
        // Refresh Gold membership and current stock immediately before purchase.
        Cache::forget('smsbower_gold_top_' . md5($service));
        $liveOffer = $this->getLiveGoldOffer($country, $service);
        $offers = $liveOffer['providers'] ?? [];

        if (empty($offers)) {
            throw new \RuntimeException('No verified Gold suppliers currently have stock for this service and country.');
        }

        $attempted = [];
        foreach ($offers as $offer) {
            $providerId = (string) ($offer['id'] ?? '');
            $providerPrice = (float) ($offer['price'] ?? 0);
            if ($providerId === '' || $providerPrice <= 0) {
                continue;
            }
            if ($maxPrice !== null && $maxPrice > 0 && $providerPrice > $maxPrice) {
                continue;
            }

            $attempted[] = $providerId;
            $params = [
                'action' => 'getNumberV2',
                'service' => $service,
                'country' => $country,
                // One ID per attempt guarantees we try the cheapest live Gold supplier first.
                'providerIds' => $providerId,
            ];
            // The live Gold offer is refreshed immediately before purchase.
            // Do not send a stale supplier maxPrice ceiling; the controller
            // validates the customer's confirmed retail price and margin.

            try {
                $response = $this->request($params, 20);
            } catch (\Illuminate\Http\Client\ConnectionException $e) {
                // A timeout is ambiguous. Never try another supplier after a possibly successful purchase.
                throw new ProviderTimeoutException('Server 3 purchase timed out; activation outcome is unknown.', 0, $e);
            }

            if (!$response->successful()) {
                if ($response->serverError()) {
                    throw new ProviderTimeoutException('Server 3 returned an ambiguous server error during purchase; activation outcome is unknown.');
                }
                // A definite client-side rejection did not create an activation; try the next Gold ID.
                continue;
            }

            $body = trim($response->body());
            $data = $response->json();

            if (is_array($data) && !empty($data['activationId'])) {
                return [
                    'order_id' => (string) $data['activationId'],
                    'phonenumber' => (string) ($data['phoneNumber'] ?? ''),
                    'cc' => (string) ($data['countryCode'] ?? ''),
                    'cost' => (float) ($data['activationCost'] ?? 0),
                    'time_left' => 1200,
                    'provider_id' => $data['activationOperator'] ?? $providerId,
                    'requested_provider_id' => $providerId,
                    'provider_quote_usd' => $providerPrice,
                    'provider_returned_operator' => isset($data['activationOperator']) ? (string) $data['activationOperator'] : null,
                ];
            }

            if (preg_match('/^ACCESS_NUMBER:([^:]+):(.+)$/', $body, $matches)) {
                return [
                    'order_id' => $matches[1],
                    'phonenumber' => $matches[2],
                    'cc' => '',
                    'cost' => $providerPrice,
                    'time_left' => 1200,
                    'provider_id' => $providerId,
                    'requested_provider_id' => $providerId,
                    'provider_quote_usd' => $providerPrice,
                    'provider_returned_operator' => null,
                ];
            }

            $error = (string) ($data['message'] ?? ($body !== '' ? $body : ''));
            $knownNoPurchaseErrors = [
                'BAD_KEY', 'BAD_ACTION', 'BAD_SERVICE', 'BAD_COUNTRY',
                'NO_NUMBERS', 'NO_BALANCE', 'MAX_PRICE_EXCEEDED',
                'NO_ACTIVATION', 'EARLY_CANCEL_DENIED',
            ];
            $definiteNoPurchase = false;
            foreach ($knownNoPurchaseErrors as $knownError) {
                if (stripos($error, $knownError) !== false) {
                    $definiteNoPurchase = true;
                    break;
                }
            }

            if ($definiteNoPurchase) {
                // Only a documented/recognized rejection permits trying another Gold supplier.
                continue;
            }

            // Unknown provider responses are ambiguous: retain the debit and reconcile.
            throw new ProviderTimeoutException(
                'Server 3 returned an unrecognized purchase response; activation outcome is unknown.',
                0,
                new \RuntimeException(substr($error, 0, 250))
            );
        }

        if (empty($attempted)) {
            throw new \RuntimeException('No Gold supplier price is within the confirmed purchase limit.');
        }

        throw new \RuntimeException('No verified Gold supplier could fulfil this request at the confirmed price.');
    }

    public function checkOrder(string|int $orderId): array
    {
        $response = $this->request([
            'action' => 'getStatus',
            'id' => $orderId,
        ]);
        if (!$response->successful()) {
            throw new \RuntimeException('Server 3 status check failed.');
        }

        $body = trim($response->body());
        if (str_starts_with($body, 'STATUS_OK:')) {
            $code = trim(substr($body, strlen('STATUS_OK:')));
            return ['status' => 3, 'sms' => $code, 'code' => $code, 'full_sms' => $code];
        }
        if (str_starts_with($body, 'STATUS_WAIT_RETRY')) {
            // SMSBower explicitly defines this as "waiting for next SMS".
            // The suffix is the previous code, not a newly received message.
            // Never surface it as a fresh code after the user requests reuse.
            return ['status' => 1, 'sms' => '', 'code' => '', 'waiting_for_retry' => true];
        }
        if (str_starts_with($body, 'STATUS_WAIT_CODE')) {
            return ['status' => 1, 'sms' => '', 'code' => ''];
        }
        if (str_starts_with($body, 'STATUS_CANCEL')) {
            return ['status' => 6, 'sms' => '', 'code' => ''];
        }

        throw new \RuntimeException('Server 3 returned an unrecognized activation status.');
    }

    protected function setStatus(string|int $orderId, int $status): string
    {
        $response = $this->request([
            'action' => 'setStatus',
            'id' => $orderId,
            'status' => $status,
        ]);
        if (!$response->successful()) {
            throw new \RuntimeException('Server 3 activation status request failed.');
        }

        $body = trim($response->body());
        if (str_starts_with($body, 'ACCESS_')) {
            return $body;
        }

        throw new \RuntimeException($body !== '' ? substr($body, 0, 200) : 'Server 3 did not confirm the requested activation status.');
    }

    public function cancelOrder(string|int $orderId): array
    {
        // Never cancel or refund unless the provider confirms the activation is still waiting for SMS.
        $current = $this->checkOrder($orderId);
        if ((int) ($current['status'] ?? -1) !== 1) {
            throw new \RuntimeException('Server 3 cannot confirm that this number is still waiting for an SMS. No cancellation or refund was issued.');
        }

        $result = $this->setStatus($orderId, 8);
        if ($result !== 'ACCESS_CANCEL') {
            throw new \RuntimeException('Server 3 did not confirm cancellation. No refund was issued.');
        }
        return ['success' => true, 'response' => $result];
    }

    public function resendOrder(string|int $orderId): array
    {
        $result = $this->setStatus($orderId, 3);
        if ($result !== 'ACCESS_RETRY_GET') {
            throw new \RuntimeException('Server 3 did not confirm the SMS resend request.');
        }
        return ['success' => 1, 'message' => 'Waiting for the next SMS code.'];
    }

    public function finishOrder(string|int $orderId): array
    {
        $result = $this->setStatus($orderId, 6);
        return ['success' => $result === 'ACCESS_ACTIVATION', 'response' => $result];
    }
}
