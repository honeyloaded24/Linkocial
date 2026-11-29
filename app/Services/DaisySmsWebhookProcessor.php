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
                Log::warning('DaisySMS webhook event has no matching activation yet.', [
                    'event_id' => $event->id,
                    'activation_id' => $event->activation_id,
                    'message_id' => $event->message_id,
                ]);
                return;
            }

            $receivedAt = Carbon::parse($event->received_at, 'UTC');
            $isExtraActivation = (string) $order->daisy_extra_activation_id === (string) $event->activation_id;

            if ($isExtraActivation) {
                $baseline = $order->daisy_extra_activation_requested_at;
                if (!$baseline || $receivedAt->lt(Carbon::parse($baseline, 'UTC'))) {
                    $this->mark($event->id, $order->id, 'stale');
                    Log::warning('DaisySMS webhook event ignored as stale for extra activation.', [
                        'event_id' => $event->id,
                        'order_id' => $order->id,
                        'activation_id' => $event->activation_id,
                    ]);
                    return;
                }

                if (empty($event->sms_code) || !empty($order->daisy_extra_sms_code)) {
                    $this->mark($event->id, $order->id, 'duplicate_or_empty');
                    Log::warning('DaisySMS extra webhook event was empty or duplicated.', [
                        'event_id' => $event->id,
                        'order_id' => $order->id,
                        'activation_id' => $event->activation_id,
                    ]);
                    return;
                }

                $order->update([
                    'daisy_extra_sms_code' => $event->sms_code,
                    'daisy_extra_sms_text' => $event->sms_text ?: $event->sms_code,
                    'daisy_extra_activation_status' => 'received',
                ]);
                $this->mark($event->id, $order->id, 'accepted');
                Log::info('DaisySMS extra webhook code accepted.', [
                    'event_id' => $event->id,
                    'order_id' => $order->id,
                    'activation_id' => $event->activation_id,
                ]);
                return;
            }

            // created_at is recorded before the provider is contacted, so it is
            // the purchase-start boundary, not the later response-save time.
            if ($receivedAt->lt(Carbon::parse($order->created_at, 'UTC'))) {
                $this->mark($event->id, $order->id, 'stale');
                Log::warning('DaisySMS webhook event ignored as stale for original activation.', [
                    'event_id' => $event->id,
                    'order_id' => $order->id,
                    'activation_id' => $event->activation_id,
                ]);
                return;
            }

            if (empty($event->sms_code) || !empty($order->sms_code)
                || !in_array($order->status, ['pending', 'received'], true)) {
                $this->mark($event->id, $order->id, 'duplicate_or_empty');
                Log::warning('DaisySMS webhook event was empty, duplicated, or order is no longer eligible.', [
                    'event_id' => $event->id,
                    'order_id' => $order->id,
                    'activation_id' => $event->activation_id,
                    'order_status' => $order->status,
                ]);
                return;
            }

            $order->update([
                'status' => 'received',
                'sms_code' => $event->sms_code,
                'sms_text' => $event->sms_text ?: $event->sms_code,
            ]);
            $this->mark($event->id, $order->id, 'accepted');
            Log::info('DaisySMS original webhook code accepted.', [
                'event_id' => $event->id,
                'order_id' => $order->id,
                'activation_id' => $event->activation_id,
            ]);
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
