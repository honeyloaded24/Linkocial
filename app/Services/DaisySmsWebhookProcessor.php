<?php

namespace App\Services;

use App\Models\VirtualNumberOrder;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class DaisySmsWebhookProcessor
{
    /**
     * Apply any webhook events that arrived before the purchase response was
     * persisted locally. DaisySMS sends receivedAt in UTC.
     */
    public function processForActivation(string $activationId): void
    {
        $events = DB::table('daisy_sms_webhook_events')
            ->where('activation_id', $activationId)
            ->whereNull('processed_at')
            ->orderBy('id')
            ->pluck('id');

        foreach ($events as $eventId) {
            $this->processEvent((int) $eventId);
        }
    }

    public function processEvent(int $eventId): void
    {
        DB::transaction(function () use ($eventId) {
            $event = DB::table('daisy_sms_webhook_events')->where('id', $eventId)->lockForUpdate()->first();
            if (!$event || $event->processed_at) {
                return;
            }

            $order = VirtualNumberOrder::where('provider_key', 'daisysms')
                ->where(function ($query) use ($event) {
                    $query->where('api_order_id', $event->activation_id)
                        ->orWhere('daisy_extra_activation_id', $event->activation_id);
                })
                ->lockForUpdate()
                ->first();

            // Keep unmatched events for the short race where DaisySMS delivers
            // the SMS before the purchase response has saved its activation ID.
            if (!$order) {
                return;
            }

            $receivedAt = Carbon::parse($event->received_at, 'UTC');
            $isExtraActivation = (string) $order->daisy_extra_activation_id === (string) $event->activation_id;

            if ($isExtraActivation) {
                $baseline = $order->daisy_extra_activation_requested_at;
                if (!$baseline || $receivedAt->lt(Carbon::parse($baseline, 'UTC'))) {
                    $this->mark($event->id, $order->id, 'stale');
                    return;
                }

                if (empty($event->sms_code) || !empty($order->daisy_extra_sms_code)) {
                    $this->mark($event->id, $order->id, 'duplicate_or_empty');
                    return;
                }

                $order->update([
                    'daisy_extra_sms_code' => $event->sms_code,
                    'daisy_extra_sms_text' => $event->sms_text ?: $event->sms_code,
                    'daisy_extra_activation_status' => 'received',
                ]);
                $this->mark($event->id, $order->id, 'accepted');
                return;
            }

            // created_at is recorded before the provider is contacted, so it is
            // the purchase-start boundary, not the later response-save time.
            if ($receivedAt->lt(Carbon::parse($order->created_at, 'UTC'))) {
                $this->mark($event->id, $order->id, 'stale');
                return;
            }

            if (empty($event->sms_code) || !empty($order->sms_code)
                || !in_array($order->status, ['pending', 'received'], true)) {
                $this->mark($event->id, $order->id, 'duplicate_or_empty');
                return;
            }

            $order->update([
                'status' => 'received',
                'sms_code' => $event->sms_code,
                'sms_text' => $event->sms_text ?: $event->sms_code,
            ]);
            $this->mark($event->id, $order->id, 'accepted');
        }, 3);
    }

    protected function mark(int $eventId, int $orderId, string $result): void
    {
        DB::table('daisy_sms_webhook_events')->where('id', $eventId)->update([
            'virtual_number_order_id' => $orderId,
            'processed_at' => now(),
            'processing_result' => $result,
            'updated_at' => now(),
        ]);
    }
}
