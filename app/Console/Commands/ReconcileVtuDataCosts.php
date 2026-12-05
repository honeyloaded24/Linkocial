<?php

namespace App\Console\Commands;

use App\Models\VtuOrder;
use App\Services\GongozconceptApi;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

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
        $reasons = [];
        $reportRows = [];

        $recordOutcome = function (string $providerId, string $outcome, string $reason, ?int $orderId = null) use (&$reasons, &$reportRows): void {
            $key = $outcome . '.' . $reason;
            $reasons[$key] = ($reasons[$key] ?? 0) + 1;
            $reportRows[] = [$providerId, $outcome, $reason, $orderId ?? ''];
        };

        foreach ($records as $record) {
            if (!is_array($record)) {
                $skipped++;
                $recordOutcome('', 'skipped', 'invalid_record');
                continue;
            }

            $providerId = $record['id'] ?? null;
            $providerStatus = strtolower(trim((string) ($record['Status'] ?? $record['status'] ?? '')));
            $planAmount = $record['plan_amount'] ?? null;

            if ($providerId === null) {
                $skipped++;
                $recordOutcome('', 'skipped', 'missing_provider_id');
                continue;
            }
            if (!in_array($providerStatus, ['successful', 'success', 'completed'], true)) {
                $skipped++;
                $recordOutcome((string) $providerId, 'skipped', 'provider_status_not_successful');
                continue;
            }
            if (!is_numeric($planAmount) || (float) $planAmount <= 0) {
                $skipped++;
                $recordOutcome((string) $providerId, 'skipped', 'invalid_provider_cost');
                continue;
            }

            // Prefer the actual provider wallet debit when history exposes both balances.
            $providerCost = round((float) $planAmount, 2);
            if (is_numeric($record['balance_before'] ?? null) && is_numeric($record['balance_after'] ?? null)) {
                $balanceDebit = round((float) $record['balance_before'] - (float) $record['balance_after'], 2);
                if ($balanceDebit <= 0 || abs($balanceDebit - $providerCost) > 0.02) {
                    $skipped++;
                    $recordOutcome((string) $providerId, 'skipped', 'balance_movement_mismatch');
                    continue;
                }
                $providerCost = $balanceDebit;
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
                $recordOutcome($providerId, 'skipped', 'provider_id_matches_multiple_orders');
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
                    $recordOutcome($providerId, 'unmatched', 'missing_composite_match_fields');
                    continue;
                }

                try {
                    $providerCreatedAt = Carbon::parse($createdAt);
                } catch (\Throwable $e) {
                    $skipped++;
                    $recordOutcome($providerId, 'skipped', 'invalid_provider_timestamp');
                    continue;
                }

                $fallbackMatches = $orders->filter(function (VtuOrder $candidate) use ($phone, $network, $plan, $providerCreatedAt) {
                    if ($candidate->provider_transaction_id !== null
                        || !empty($candidate->provider_cost_recorded_at)
                        || ((float) ($candidate->provider_cost ?? 0) > 0)) {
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
                        $recordOutcome($providerId, 'skipped', 'ambiguous_composite_match');
                    } else {
                        $unmatched++;
                        $recordOutcome($providerId, 'unmatched', 'no_composite_match');
                    }
                    continue;
                }

                $order = $fallbackMatches->first();
            }

            if ($order->provider_cost_recorded_at !== null || (float) ($order->provider_cost ?? 0) > 0) {
                // Idempotent: preserve existing costs, including legacy values without a timestamp.
                $skipped++;
                $recordOutcome($providerId, 'skipped', 'cost_already_recorded', (int) $order->id);
                continue;
            }

            if ($order->provider_transaction_id !== null
                && (string) $order->provider_transaction_id !== $providerId) {
                $skipped++;
                $recordOutcome($providerId, 'skipped', 'order_has_different_provider_id', (int) $order->id);
                continue;
            }

            $alreadyUsed = VtuOrder::where('provider_transaction_id', $providerId)
                ->where('id', '!=', $order->id)
                ->exists();

            if ($alreadyUsed) {
                $skipped++;
                $recordOutcome($providerId, 'skipped', 'provider_id_already_assigned', (int) $order->id);
                continue;
            }

            // Recheck under a row lock so concurrent runs cannot overwrite an existing cost.
            $recorded = DB::transaction(function () use ($order, $providerId, $providerCost) {
                $lockedOrder = VtuOrder::whereKey($order->id)->lockForUpdate()->first();
                if (!$lockedOrder
                    || $lockedOrder->status !== 'completed'
                    || $lockedOrder->service_type !== 'data'
                    || $lockedOrder->provider_cost_recorded_at !== null
                    || (float) ($lockedOrder->provider_cost ?? 0) > 0
                    || ($lockedOrder->provider_transaction_id !== null
                        && (string) $lockedOrder->provider_transaction_id !== $providerId)
                    || VtuOrder::where('provider_transaction_id', $providerId)
                        ->where('id', '!=', $order->id)
                        ->exists()) {
                    return false;
                }

                $lockedOrder->provider_cost = $providerCost;
                $lockedOrder->provider_transaction_id = $providerId;
                $lockedOrder->provider_cost_recorded_at = now();
                $lockedOrder->save();
                return true;
            });

            if (!$recorded) {
                $skipped++;
                $recordOutcome($providerId, 'skipped', 'order_changed_or_cost_already_recorded', (int) $order->id);
                continue;
            }

            $matched++;
            $recordOutcome($providerId, 'matched', 'provider_cost_recorded', (int) $order->id);
        }

        $reportPath = 'vtu-reconciliation/reconciliation-' . now()->format('Ymd-His') . '.csv';
        $csv = fopen('php://temp', 'r+');
        fputcsv($csv, ['provider_transaction_id', 'outcome', 'reason', 'linkocial_order_id']);
        foreach ($reportRows as $row) {
            fputcsv($csv, $row);
        }
        rewind($csv);
        $reportContents = stream_get_contents($csv);
        fclose($csv);
        Storage::disk('local')->put($reportPath, $reportContents);

        $this->info("Gongoz Data reconciliation finished. Matched: {$matched}; unmatched: {$unmatched}; skipped: {$skipped}.");
        $this->line('Reason breakdown:');
        foreach ($reasons as $reason => $count) {
            $this->line(" - {$reason}: {$count}");
        }
        $this->info('Private report saved to storage/app/private/' . $reportPath);
        Log::info('Gongoz Data reconciliation completed.', [
            'matched' => $matched,
            'unmatched' => $unmatched,
            'skipped' => $skipped,
            'reason_counts' => $reasons,
            'report_path' => $reportPath,
        ]);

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
