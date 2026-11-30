<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use App\Models\VirtualNumberOrder;
use App\Models\Transaction;
use App\Services\SmsPoolService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class CheckExpiredVirtualNumbers extends Command
{
    protected $signature = 'vn:check-expired';
    protected $description = 'Check and refund expired or completed virtual number orders that users abandoned';

    public function handle(SmsPoolService $smspool, \App\Services\GrizzlySmsService $grizzly, \App\Services\SmsBowerService $smsbower, \App\Services\DaisySmsService $daisysms)
    {
        // Crash Recovery: Check for orders stuck in 'processing' state for > 5 minutes (indicating a process crash before provider response)
        $staleProcessing = VirtualNumberOrder::where('status', 'processing')
            ->where('created_at', '<', now()->subMinutes(5))
            ->get();

        foreach ($staleProcessing as $stale) {
            DB::transaction(function () use ($stale) {
                $locked = VirtualNumberOrder::where('id', $stale->id)->lockForUpdate()->first();
                if ($locked && $locked->status === 'processing') {
                    // Provider purchase may have succeeded before the process crashed.
                    // Keep this order unresolved until provider reconciliation confirms its outcome.
                    $locked->update([
                        'status' => 'unresolved',
                        'sms_text' => 'Crash recovery: provider purchase outcome unknown. Retained for reconciliation; no automatic refund issued.',
                    ]);
                    Log::warning("Stale processing virtual number order {$locked->id} moved to unresolved without refund.");
                }
            });
        }

        // ─────────────────────────────────────────────────────────────────────
        // Reconcile 'unresolved' orders: orders where a provider timeout occurred.
        // We only attempt to auto-refund unresolved orders after 20 minutes (well
        // beyond the SMSPool 1-minute activation window).
        //
        // Multi-stage verification to protect business finances:
        // 1. Inspect /request/active
        // 2. Inspect /request/history
        // 3. Inspect /sms/check if a candidate provider order ID is known
        // 4. Distinguish active, expired, provider-refunded, and genuinely absent orders
        // 5. If provider API calls fail or time out, keep unresolved (NEVER refund on error)
        // 6. Only refund if BOTH active and history confirm zero matching order was created
        // 7. If matching order exists on provider:
        //    - If provider refunded or expired with no code -> safe to refund customer
        //    - If completed / received -> adopt and fulfill without refund
        //    - If still ambiguous or active -> preserve for manual admin review
        // ─────────────────────────────────────────────────────────────────────
        // SMSPool reconciliation must never inspect or refund Grizzly orders.
        // Legacy rows with a null server are treated as Server 1 for compatibility.
        $unresolvedOrders = VirtualNumberOrder::where('status', 'unresolved')
            ->where(function ($query) {
                $query->where('server', 'server1')->orWhereNull('server');
            })
            ->where('created_at', '<', now()->subMinutes(20))
            ->get();

        if ($unresolvedOrders->isNotEmpty()) {
            $activeOrdersFetched = false;
            $historyOrdersFetched = false;
            $smspoolActive = [];
            $smspoolHistory = [];

            try {
                $smspoolActive = $smspool->getActiveOrders();
                $activeOrdersFetched = is_array($smspoolActive);
            } catch (\Throwable $e) {
                Log::warning("Could not fetch active orders for unresolved reconciliation: " . $e->getMessage());
            }

            try {
                $smspoolHistory = $smspool->getOrderHistory();
                $historyOrdersFetched = is_array($smspoolHistory);
            } catch (\Throwable $e) {
                Log::warning("Could not fetch history orders for unresolved reconciliation: " . $e->getMessage());
            }

            foreach ($unresolvedOrders as $unresolved) {
                DB::transaction(function () use (
                    $unresolved,
                    $smspoolActive,
                    $smspoolHistory,
                    $activeOrdersFetched,
                    $historyOrdersFetched,
                    $smspool
                ) {
                    $locked = VirtualNumberOrder::where('id', $unresolved->id)->lockForUpdate()->first();
                    if (!$locked || $locked->status !== 'unresolved') {
                        return;
                    }

                    // FINANCIAL SAFETY RULE 1:
                    // If either active or history endpoint failed (e.g. API timeout, connectivity loss),
                    // we CANNOT guarantee absence of order. Preserve unresolved!
                    if (!$activeOrdersFetched || !$historyOrdersFetched) {
                        Log::warning("Reconciliation API timeout or failure occurred while checking unresolved order {$locked->id}. Retaining unresolved status.");
                        return;
                    }

                    // Helper to match provider order item with local order
                    $matchesLocal = function ($item) use ($locked) {
                        $c = (string)($item['country_id'] ?? $item['country'] ?? $item['short_name'] ?? '');
                        $s = (string)($item['service_id'] ?? $item['service'] ?? '');
                        // Missing identifiers are not evidence of a match or absence.
                        if ($c === '' || $s === '') {
                            return false;
                        }
                        $countryMatch = $c === (string)$locked->country;
                        $serviceMatch = $s === (string)$locked->product || strcasecmp($s, (string)$locked->product) === 0;
                        return $countryMatch && $serviceMatch;
                    };

                    // Provider records without sufficient identifiers make absence ambiguous.
                    $hasAmbiguousActive = collect($smspoolActive)->contains(function ($item) {
                        return !is_array($item)
                            || empty($item['country_id'] ?? $item['country'] ?? $item['short_name'] ?? '')
                            || empty($item['service_id'] ?? $item['service'] ?? '');
                    });
                    $hasAmbiguousHistory = collect($smspoolHistory)->contains(function ($item) {
                        return !is_array($item)
                            || empty($item['country_id'] ?? $item['country'] ?? $item['short_name'] ?? '')
                            || empty($item['service_id'] ?? $item['service'] ?? '');
                    });

                    // Check active orders for matching order
                    $matchingActive = null;
                    foreach ($smspoolActive as $ao) {
                        $aoId = (string)($ao['order_id'] ?? $ao['orderid'] ?? $ao['order_code'] ?? '');
                        if (!empty($aoId) && !VirtualNumberOrder::where('api_order_id', $aoId)->where('id', '!=', $locked->id)->exists()) {
                            if ($matchesLocal($ao)) {
                                $matchingActive = $ao;
                                break;
                            }
                        }
                    }

                    // Check history orders for matching order
                    $matchingHistory = null;
                    foreach ($smspoolHistory as $ho) {
                        $hoId = (string)($ho['order_code'] ?? $ho['order_id'] ?? $ho['orderid'] ?? '');
                        if (!empty($hoId) && !VirtualNumberOrder::where('api_order_id', $hoId)->where('id', '!=', $locked->id)->exists()) {
                            if ($matchesLocal($ho)) {
                                $matchingHistory = $ho;
                                break;
                            }
                        }
                    }

                    // Scenario A: Order exists in active orders on SMSPool
                    if ($matchingActive !== null) {
                        $matchedId = (string)($matchingActive['order_id'] ?? $matchingActive['orderid'] ?? $matchingActive['order_code'] ?? '');
                        Log::alert("Unresolved order {$locked->id} matches active provider order {$matchedId}. Preserving for administrative review to prevent cross-assignment.");
                        $locked->update([
                            'sms_text' => "Active order {$matchedId} detected on provider. Preserved for admin review.",
                        ]);
                        return;
                    }

                    // Scenario B: Order exists in history on SMSPool
                    if ($matchingHistory !== null) {
                        $histId = (string)($matchingHistory['order_code'] ?? $matchingHistory['order_id'] ?? $matchingHistory['orderid'] ?? '');
                        $histStatus = (int)($matchingHistory['status'] ?? 0);

                        // If individual status can be queried via /sms/check, do so for confirmation
                        if (!empty($histId)) {
                            try {
                                $checkData = $smspool->checkOrder($histId);
                                if (isset($checkData['status'])) {
                                    $histStatus = (int)$checkData['status'];
                                }
                            } catch (\Throwable $checkEx) {
                                Log::warning("Could not check individual status for provider order {$histId}: " . $checkEx->getMessage());
                            }
                        }

                        // Status values in SMSPool:
                        // 1 = pending, 2 = expired, 3 = completed (SMS received), 5/6 = refunded/canceled
                        if ($histStatus === 3) {
                            // Completed / SMS received: fulfill order, do NOT refund!
                            $locked->update([
                                'api_order_id' => $histId,
                                'phone_number' => $matchingHistory['phonenumber'] ?? $locked->phone_number,
                                'status' => 'received',
                                'sms_code' => $matchingHistory['code'] ?? '',
                                'sms_text' => $matchingHistory['full_code'] ?? 'SMS verified from history.',
                            ]);
                            $this->info("Unresolved order {$locked->id} fulfilled from provider history ({$histId}).");
                            return;
                        } elseif ($histStatus === 2 || $histStatus === 5 || $histStatus === 6) {
                            // Provider expired or refunded: safe to refund user idempotently
                            $this->executeIdempotentRefund(
                                $locked,
                                "Automatic Refund: Provider marked order {$histId} as " . ($histStatus === 2 ? 'expired' : 'refunded')
                            );
                            $this->info("Unresolved order {$locked->id} refunded because provider history status is {$histStatus}.");
                            return;
                        } else {
                            // Still pending or ambiguous: preserve for admin review
                            Log::warning("Unresolved order {$locked->id} has ambiguous history order {$histId} (status {$histStatus}). Preserving.");
                            return;
                        }
                    }

                    // Incomplete provider records mean absence cannot be established safely.
                    if ($hasAmbiguousActive || $hasAmbiguousHistory) {
                        Log::warning("Unresolved order {$locked->id} retained because provider reconciliation data contains records without reliable country/service identifiers.");
                        return;
                    }

                    // Scenario C: Genuinely absent on both active and history endpoints after > 20 minutes
                    $this->executeIdempotentRefund(
                        $locked,
                        "Automatic Refund: Virtual number order unconfirmed on provider (absent from active and history)"
                    );
                    $this->info("Unresolved order {$locked->id} refunded safely: verified absent on active and history endpoints.");
                });
            }
        }

        // DaisySMS unresolved activations have a provider activation ID even when
        // Linkocial could not complete the local purchase finalization. Reconcile
        // these directly through getStatus; never try an ATT_ local attempt token,
        // because it is not a DaisySMS activation ID and cannot prove absence.
        $daisyUnresolved = VirtualNumberOrder::where('status', 'unresolved')
            ->where('server', 'server4')
            ->where('provider_key', 'daisysms')
            ->whereNotNull('api_order_id')
            ->whereRaw('substr(api_order_id, 1, 4) <> ?', ['ATT_'])
            ->where('api_order_id', '!=', '')
            ->where('created_at', '<', now()->subMinutes(20))
            ->get();

        foreach ($daisyUnresolved as $daisyOrder) {
            $actionLock = Cache::lock("vn_order_action_{$daisyOrder->id}", 60);
            if (!$actionLock->get()) {
                continue;
            }

            try {
                $lockedSnapshot = $daisyOrder->fresh();
                if (!$lockedSnapshot || $lockedSnapshot->status !== 'unresolved'
                    || ($lockedSnapshot->provider_key ?? null) !== 'daisysms'
                    || str_starts_with((string) $lockedSnapshot->api_order_id, 'ATT_')) {
                    continue;
                }

                $providerStatus = $daisysms->checkOrder((string) $lockedSnapshot->api_order_id);
                $status = (int) ($providerStatus['status'] ?? 1);

                if ($status === 2 || $status === 6) {
                    DB::transaction(function () use ($lockedSnapshot, $status) {
                        $this->executeIdempotentRefund(
                            $lockedSnapshot,
                            $status === 2
                                ? 'Automatic DaisySMS refund: provider confirms activation is no longer active (NO_ACTIVATION).'
                                : 'Automatic DaisySMS refund: provider confirms activation was canceled.'
                        );
                    });
                    $this->info("Unresolved DaisySMS order {$lockedSnapshot->id} refunded after provider confirmation.");
                    continue;
                }

                if ($status === 3) {
                    $code = trim((string) ($providerStatus['sms'] ?? $providerStatus['sms_code'] ?? ''));
                    $phone = trim((string) $lockedSnapshot->phone_number);

                    if ($code !== '' && $phone !== '' && strtoupper($phone) !== 'PENDING') {
                        DB::transaction(function () use ($lockedSnapshot, $providerStatus, $code) {
                            $locked = VirtualNumberOrder::whereKey($lockedSnapshot->id)->lockForUpdate()->first();
                            if ($locked && $locked->status === 'unresolved' && empty($locked->sms_code)) {
                                $locked->update([
                                    'status' => 'received',
                                    'sms_code' => $code,
                                    'sms_text' => $providerStatus['full_sms'] ?? $code,
                                ]);
                            }
                        });
                        $this->info("Unresolved DaisySMS order {$lockedSnapshot->id} recovered as received; no refund issued.");
                    } else {
                        Log::warning('DaisySMS unresolved activation has received SMS but cannot be auto-recovered safely.', [
                            'order_id' => $lockedSnapshot->id,
                            'activation_id' => $lockedSnapshot->api_order_id,
                            'has_code' => $code !== '',
                            'has_phone' => $phone !== '' && strtoupper($phone) !== 'PENDING',
                        ]);
                    }
                    continue;
                }

                if ($status === 1) {
                    try {
                        $cancel = $daisysms->cancelOrder((string) $lockedSnapshot->api_order_id);
                        if (!empty($cancel['success']) && in_array($cancel['status'] ?? '', ['canceled', 'expired'], true)) {
                            DB::transaction(function () use ($lockedSnapshot) {
                                $this->executeIdempotentRefund(
                                    $lockedSnapshot,
                                    'Automatic DaisySMS refund: provider confirmed cancellation of unresolved activation.'
                                );
                            });
                            $this->info("Unresolved DaisySMS order {$lockedSnapshot->id} canceled and refunded after provider confirmation.");
                        }
                    } catch (\Throwable $cancelError) {
                        Log::warning('DaisySMS unresolved activation could not be safely canceled; refund withheld.', [
                            'order_id' => $lockedSnapshot->id,
                            'activation_id' => $lockedSnapshot->api_order_id,
                            'error' => $cancelError->getMessage(),
                        ]);
                    }
                    continue;
                }

                Log::warning('DaisySMS unresolved activation returned an unrecognized status; refund withheld.', [
                    'order_id' => $lockedSnapshot->id,
                    'activation_id' => $lockedSnapshot->api_order_id,
                    'provider_status' => $status,
                ]);
            } catch (\Throwable $e) {
                Log::warning('DaisySMS unresolved activation reconciliation failed; refund withheld.', [
                    'order_id' => $daisyOrder->id,
                    'activation_id' => $daisyOrder->api_order_id,
                    'error' => $e->getMessage(),
                ]);
            } finally {
                $actionLock->release();
            }
        }

        // Find orders that are pending and past their expiration time
        // We add a 2-minute buffer to ensure provider has already processed the expiry
        $orders = VirtualNumberOrder::where('status', 'pending')
            ->where('expires_at', '<', now()->subMinutes(2))
            ->get();

        foreach ($orders as $order) {
            // Serialize scheduled reconciliation with user status/cancel/resend actions.
            $actionLock = Cache::lock("vn_order_action_{$order->id}", 60);
            if (!$actionLock->get()) {
                continue;
            }

            try {
                $order = $order->fresh();
                if (!$order || $order->status !== 'pending') {
                    continue;
                }

                // If the number already received an SMS code previously (e.g. user requested resend and abandoned), do NOT refund
                if (!empty($order->sms_code)) {
                    DB::transaction(function () use ($order) {
                        $locked = VirtualNumberOrder::where('id', $order->id)->lockForUpdate()->first();
                        if ($locked && $locked->status === 'pending' && !empty($locked->sms_code)) {
                            $locked->update(['status' => 'received']);
                        }
                    });
                    $this->info("Order {$order->id} already received SMS previously. Marked received without refund.");
                    continue;
                }

                $provider = match ($order->provider_key ?? null) {
                    'daisysms' => $daisysms,
                    'smsbower' => $smsbower,
                    default => match ($order->server) {
                        'server2' => $grizzly,
                        'server3' => $smsbower,
                        default => $smspool,
                    },
                };
                $checkData = $provider->checkOrder($order->api_order_id);
                $status = isset($checkData['status']) ? (int)$checkData['status'] : 1;

                if ($status === 3) {
                    // SMS was received but user never saw it
                    DB::transaction(function () use ($order, $checkData) {
                        $locked = VirtualNumberOrder::where('id', $order->id)->lockForUpdate()->first();
                        if ($locked && $locked->status === 'pending') {
                            $locked->update([
                                'status' => 'received',
                                'sms_text' => $checkData['full_sms'] ?? $checkData['sms'] ?? '',
                                'sms_code' => $checkData['sms'] ?? ''
                            ]);
                        }
                    });
                    $this->info("Order {$order->id} was received. Updated.");
                } elseif ($status === 2 || $status === 5 || $status === 6) {
                    // Provider marked expired (2), canceled (5), or refunded (6)
                    $this->refundOrder($order);
                    $this->info("Order {$order->id} was refunded/expired by provider (status {$status}). Processed local refund.");
                } else {
                    // Still pending on provider: refund only after cancellation is confirmed.
                    try {
                        $provider->cancelOrder($order->api_order_id);
                        $this->refundOrder($order);
                        $this->info("Order {$order->id} cancellation confirmed and locally refunded.");
                    } catch (\Throwable $cancelEx) {
                        Log::warning("Cancellation was not confirmed for order {$order->api_order_id}; refund withheld: " . $cancelEx->getMessage());
                        $order->update([
                            'sms_text' => 'Cancellation not confirmed by provider. Refund withheld pending reconciliation.',
                        ]);
                    }
                }
            } catch (\Throwable $e) {
                Log::error('Background VN check failed', ['order_id' => $order->id, 'error' => $e->getMessage()]);
            } finally {
                $actionLock->release();
            }
        }
    }

    protected function refundOrder(VirtualNumberOrder $order)
    {
        DB::transaction(function () use ($order) {
            $lockedOrder = VirtualNumberOrder::where('id', $order->id)
                ->lockForUpdate()
                ->first();

            // Recheck SMS receipt while holding the row lock. A code can arrive
            // between the earlier provider status check and this refund attempt.
            if (!$lockedOrder || $lockedOrder->status !== 'pending' || !empty($lockedOrder->sms_code)) {
                return;
            }

            $lockedOrder->update(['status' => 'canceled']);

            $lockedUser = \App\Models\User::where('id', $lockedOrder->user_id)
                ->lockForUpdate()
                ->first();

            if ($lockedUser) {
                $lockedUser->addBalance($lockedOrder->cost);

                if ($lockedOrder->cost > 0) {
                    Transaction::add(
                        $lockedUser->id,
                        $lockedOrder->cost,
                        'credit',
                        'refund',
                        "Refund for Virtual Number Purchase ({$lockedOrder->product} - {$lockedOrder->country})",
                        'REF-VN-' . $lockedOrder->id,
                        $lockedOrder->created_at
                    );
                }
            }
        });
    }

    /**
     * Idempotently refund an unresolved order.
     * Ensures an order is never refunded twice and only if status is strictly 'unresolved'.
     */
    protected function executeIdempotentRefund(VirtualNumberOrder $order, string $reason): void
    {
        $lockedOrder = VirtualNumberOrder::where('id', $order->id)
            ->lockForUpdate()
            ->first();

        if (!$lockedOrder || $lockedOrder->status !== 'unresolved') {
            return;
        }

        $lockedOrder->update([
            'status' => 'failed',
            'sms_text' => $reason,
        ]);

        $lockedUser = \App\Models\User::where('id', $lockedOrder->user_id)
            ->lockForUpdate()
            ->first();

        if ($lockedUser && $lockedOrder->cost > 0) {
            $lockedUser->addBalance($lockedOrder->cost);
            Transaction::add(
                $lockedUser->id,
                $lockedOrder->cost,
                'credit',
                'refund',
                $reason,
                'REF-VN-' . $lockedOrder->id,
                $lockedOrder->created_at
            );
        }
    }
}
