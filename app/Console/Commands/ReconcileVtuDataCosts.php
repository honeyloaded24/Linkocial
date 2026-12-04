<?php

namespace App\Console\Commands;

use App\Models\VtuOrder;
use App\Services\GongozconceptApi;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

class ReconcileVtuDataCosts extends Command
{
    protected $signature = 'vtu:reconcile-data-costs';
    protected $description = 'Match completed Linkocial Data orders to Gongoz transaction history and record provider costs';

    public function handle(GongozconceptApi $provider): int
    {
        $response = $provider->getAllDataTransactions();

        if (!is_array($response) || (isset($response['status']) && $response['status'] === false && !isset($response['Status']))) {
            $this->error('Could not retrieve Gongoz data transaction history. No orders were changed.');
            return self::FAILURE;
        }

        $records = $this->extractRecords($response);
        if ($records === null) {
            $this->error('The provider response format was not recognized. No orders were changed.');
            Log::warning('Gongoz data reconciliation skipped: unrecognized response structure.');
            return self::FAILURE;
        }

        $orders = VtuOrder::where('service_type', 'data')
            ->where('status', 'completed')
            ->get();

        $matched = 0;
        $unmatched = 0;
        $skipped = 0;

        foreach ($records as $record) {
            if (!is_array($record)) {
                $skipped++;
                continue;
            }

            $providerId = $record['id'] ?? null;
            $providerStatus = strtolower(trim((string) ($record['Status'] ?? $record['status'] ?? '')));
            $planAmount = $record['plan_amount'] ?? null;

            if ($providerId === null || !in_array($providerStatus, ['successful', 'success', 'completed'], true)
                || !is_numeric($planAmount) || (float) $planAmount < 0) {
                $skipped++;
                continue;
            }

            // When provider wallet balances are present, use them as an independent
            // check that plan_amount agrees with the actual provider balance movement.
            if (is_numeric($record['balance_before'] ?? null) && is_numeric($record['balance_after'] ?? null)) {
                $balanceDebit = round((float) $record['balance_before'] - (float) $record['balance_after'], 2);
                if (abs($balanceDebit - (float) $planAmount) > 0.02) {
                    $skipped++;
                    continue;
                }
            }

            $providerId = (string) $providerId;

            // First preference: exact provider transaction ID already stored on the order.
            $idMatches = $orders->filter(function (VtuOrder $candidate) use ($providerId) {
                if ((string) $candidate->api_reference === $providerId) {
                    return true;
                }

                $stored = is_array($candidate->api_response)
                    ? $candidate->api_response
                    : (json_decode($candidate->api_response ?? '', true) ?: []);

                return isset($stored['id']) && (string) $stored['id'] === $providerId;
            })->values();

            if ($idMatches->count() > 1) {
                $skipped++;
                continue;
            }

            $order = $idMatches->first();

            // Safe fallback for legacy orders without a stored provider ID:
            // phone + network + plan + close transaction time must identify
            // exactly one completed, not-yet-reconciled Linkocial Data order.
            if (!$order) {
                $phone = $this->normalizeNigerianPhone($record['mobile_number'] ?? '');
                $network = $record['network'] ?? null;
                $plan = $record['plan'] ?? null;
                $createdAt = $record['create_date'] ?? null;

                if ($phone === '' || $network === null || $plan === null || empty($createdAt)) {
                    $unmatched++;
                    continue;
                }

                try {
                    $providerCreatedAt = Carbon::parse($createdAt);
                } catch (\Throwable $e) {
                    $skipped++;
                    continue;
                }

                $fallbackMatches = $orders->filter(function (VtuOrder $candidate) use ($phone, $network, $plan, $providerCreatedAt) {
                    if ($candidate->provider_transaction_id !== null || !empty($candidate->provider_cost_recorded_at)) {
                        return false;
                    }

                    $orderPhone = $this->normalizeNigerianPhone($candidate->phone_or_meter);
                    if ($orderPhone !== $phone
                        || (string) $candidate->network !== (string) $network
                        || (string) $candidate->plan_or_amount !== (string) $plan
                        || !$candidate->created_at) {
                        return false;
                    }

                    return abs($candidate->created_at->diffInSeconds($providerCreatedAt, false)) <= 900;
                })->values();

                if ($fallbackMatches->count() !== 1) {
                    if ($fallbackMatches->count() > 1) {
                        $skipped++;
                    } else {
                        $unmatched++;
                    }
                    continue;
                }

                $order = $fallbackMatches->first();
            }

            if ($order->provider_cost_recorded_at !== null) {
                // Idempotent: don't overwrite a previously reconciled cost.
                $skipped++;
                continue;
            }

            if ($order->provider_transaction_id !== null
                && (string) $order->provider_transaction_id !== $providerId) {
                $skipped++;
                continue;
            }

            $alreadyUsed = VtuOrder::where('provider_transaction_id', $providerId)
                ->where('id', '!=', $order->id)
                ->exists();

            if ($alreadyUsed) {
                $skipped++;
                continue;
            }

            $order->provider_cost = round((float) $planAmount, 2);
            $order->provider_transaction_id = $providerId;
            $order->provider_cost_recorded_at = now();
            $order->save();

            $matched++;
        }

        $this->info("Gongoz Data reconciliation finished. Matched: {$matched}; unmatched: {$unmatched}; skipped: {$skipped}.");
        return self::SUCCESS;
    }

    private function normalizeNigerianPhone($value): string
    {
        $digits = preg_replace('/\D+/', '', (string) $value);

        // Gongoz history may return +234 format while Linkocial stores 0-prefixed numbers.
        if (strlen($digits) === 13 && str_starts_with($digits, '234')) {
            return '0' . substr($digits, 3);
        }

        return $digits;
    }

    private function extractRecords(array $response): ?array
    {
        if (array_is_list($response)) {
            return $response;
        }

        foreach (['data', 'results', 'transactions', 'records'] as $key) {
            if (isset($response[$key]) && is_array($response[$key])) {
                return array_is_list($response[$key]) ? $response[$key] : null;
            }
        }

        // A single transaction object is accepted only when its provider ID is explicit.
        return isset($response['id']) ? [$response] : null;
    }
}
