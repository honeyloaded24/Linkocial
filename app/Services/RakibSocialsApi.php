<?php

namespace App\Services;

use App\Models\Setting;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Http\Client\ConnectionException;

class RakibSocialsApi
{
    public const DEFAULT_BASE_URL = 'https://rakibsocials.com/api/v1';

    protected string $baseUrl;
    protected ?string $apiKey;

    public function __construct()
    {
        $this->baseUrl = rtrim((string) (Setting::get('rakibsocials_api_url') ?: config('services.rakibsocials.url', self::DEFAULT_BASE_URL)), '/');
        $key = trim((string) (Setting::get('rakibsocials_api_key') ?: config('services.rakibsocials.key')));
        $this->apiKey = $key === '' ? null : preg_replace('/^Bearer\\s+/i', '', $key);
    }

    public function isConfigured(): bool
    {
        return !empty($this->apiKey);
    }

    protected function request(int $timeout = 35)
    {
        return Http::acceptJson()->withToken($this->apiKey)->connectTimeout(10)->timeout($timeout);
    }

    protected function failure(int $status, ?string $error, ?string $detail): array
    {
        $code = $error ?: ('HTTP_' . $status);
        $adminMessage = 'Rakib Socials API returned HTTP ' . $status . ' (' . $code . '): ' . ($detail ?: 'No detail supplied.');
        $customerMessage = match ($status) {
            401 => 'The marketplace is temporarily unavailable. Your wallet balance has been refunded.',
            402 => 'The provider is temporarily unable to process this purchase. Your wallet balance has been refunded.',
            404 => 'This product is no longer available. Your wallet balance has been refunded.',
            409 => 'This product is currently out of stock. Your wallet balance has been refunded.',
            429 => 'The marketplace is busy. Your wallet balance has been refunded; please try again shortly.',
            default => 'Unable to complete this purchase. Your wallet balance has been refunded. Please try again later.',
        };

        return [
            'success' => false,
            'ambiguous' => $status === 408 || $status >= 500,
            'status' => $status,
            'code' => $code,
            'admin_message' => $adminMessage,
            'customer_message' => ($status === 408 || $status >= 500)
                ? 'Your purchase is being verified. Your wallet has not been refunded because the provider outcome is uncertain.'
                : $customerMessage,
            'message' => $adminMessage,
        ];
    }

    public function getCategories(): array
    {
        return $this->getCollection('categories');
    }

    public function getProducts(int $page = 1, ?int $categoryId = null): array
    {
        if (!$this->isConfigured()) {
            return ['success' => false, 'message' => 'Rakib Socials API key is not configured.'];
        }

        $query = ['page' => max(1, $page)];
        if ($categoryId !== null) {
            $query['category'] = $categoryId;
        }

        try {
            $response = $this->request()->get($this->baseUrl . '/products', $query);
            if (!$response->successful()) {
                return $this->failure($response->status(), $response->json('error'), $response->json('detail'));
            }
            $payload = $response->json();
            return [
                'success' => true,
                'count' => (int) ($payload['count'] ?? 0),
                'results' => is_array($payload['results'] ?? null) ? $payload['results'] : [],
            ];
        } catch (ConnectionException $e) {
            Log::warning('Rakib Socials products connection failed: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Unable to connect to Rakib Socials.'];
        } catch (\Throwable $e) {
            Log::error('Rakib Socials products error: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Rakib Socials products request failed.'];
        }
    }

    protected function getCollection(string $endpoint): array
    {
        if (!$this->isConfigured()) {
            return ['success' => false, 'message' => 'Rakib Socials API key is not configured.'];
        }

        try {
            $response = $this->request()->get($this->baseUrl . '/' . ltrim($endpoint, '/'));
            if (!$response->successful()) {
                return $this->failure($response->status(), $response->json('error'), $response->json('detail'));
            }
            $payload = $response->json();
            return [
                'success' => true,
                'count' => (int) ($payload['count'] ?? 0),
                'results' => is_array($payload['results'] ?? null) ? $payload['results'] : [],
            ];
        } catch (\Throwable $e) {
            Log::error('Rakib Socials ' . $endpoint . ' error: ' . $e->getMessage());
            return ['success' => false, 'message' => 'Rakib Socials ' . $endpoint . ' request failed.'];
        }
    }

    public function buy(int $productId, int $quantity = 1): array
    {
        if (!$this->isConfigured()) {
            return [
                'success' => false,
                'code' => 'API_KEY_REQUIRED',
                'admin_message' => 'Rakib Socials API key is not configured.',
                'customer_message' => 'The marketplace is temporarily unavailable. Your wallet balance has been refunded.',
            ];
        }

        try {
            $response = $this->request(90)->post($this->baseUrl . '/buy', [
                'product' => $productId,
                'quantity' => max(1, $quantity),
            ]);

            if (!$response->successful()) {
                return $this->failure($response->status(), $response->json('error'), $response->json('detail'));
            }

            $payload = $response->json();

            // The credentials are the authoritative delivery signal. Rakib's order_id,
            // product, quantity and charge are useful metadata, but must not prevent
            // delivery when a successful response contains the requested credentials.
            $keys = $payload['keys'] ?? null;
            $normalizedKeys = is_array($keys)
                ? array_values(array_map(function ($key) {
                    // Rakib may return each account as an object containing
                    // "details" and a separate "link". Only details are
                    // customer credentials; the link is not part of delivery.
                    if (is_array($key)) {
                        return isset($key['details']) && is_string($key['details'])
                            ? trim($key['details'])
                            : '';
                    }

                    return is_string($key) ? trim($key) : '';
                }, $keys))
                : [];

            $validKeys = count($normalizedKeys) === $quantity
                && count(array_filter($normalizedKeys, fn ($key) => $key !== '')) === $quantity;
            $quantityMatches = !isset($payload['quantity']) || (int) $payload['quantity'] === $quantity;

            if (!$validKeys || !$quantityMatches) {
                Log::error('Rakib Socials returned a successful response without a valid credential set.', [
                    'http_status' => $response->status(),
                    'order_id_present' => isset($payload['order_id']) && (string) $payload['order_id'] !== '',
                    'quantity_matches' => $quantityMatches,
                    'expected_key_count' => $quantity,
                    'received_key_count' => count($normalizedKeys),
                ]);

                return [
                    'success' => false,
                    'ambiguous' => true,
                    'code' => 'INCOMPLETE_DELIVERY',
                    'admin_message' => 'Rakib Socials returned HTTP ' . $response->status() . ' but did not return the expected credential set.',
                    'customer_message' => 'Your purchase is being verified. Your wallet has not been refunded because the provider outcome is uncertain.',
                    'message' => 'Provider accepted the request but its credential payload could not be safely validated.',
                    'provider_order_id' => $payload['order_id'] ?? null,
                ];
            }

            return [
                'success' => true,
                'data' => ['items' => array_map(fn ($key) => ['content' => $key, 'details' => $key], $normalizedKeys)],
                'provider_order_id' => isset($payload['order_id']) ? (string) $payload['order_id'] : null,
                'provider_product' => $payload['product'] ?? null,
                'charge' => isset($payload['charge']) && is_numeric($payload['charge']) ? (float) $payload['charge'] : null,
            ];
        } catch (ConnectionException $e) {
            Log::error('Rakib Socials buy connection error; provider outcome unconfirmed: ' . $e->getMessage());
            return [
                'success' => false,
                'ambiguous' => true,
                'code' => 'CONNECTION_ERROR',
                'admin_message' => 'Rakib Socials purchase connection failed; provider outcome is unconfirmed: ' . $e->getMessage(),
                'customer_message' => 'Your purchase is being verified. Your wallet has not been refunded because the provider outcome is uncertain.',
                'message' => 'Provider outcome is uncertain.',
            ];
        } catch (\Throwable $e) {
            Log::error('Rakib Socials buy error; provider outcome unconfirmed: ' . $e->getMessage());
            return [
                'success' => false,
                'ambiguous' => true,
                'code' => 'CONNECTION_ERROR',
                'admin_message' => 'Rakib Socials purchase failed with an unconfirmed provider outcome: ' . $e->getMessage(),
                'customer_message' => 'Your purchase is being verified. Your wallet has not been refunded because the provider outcome is uncertain.',
                'message' => 'Provider outcome is uncertain.',
            ];
        }
    }
}
