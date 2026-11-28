<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\VirtualNumberOrder;
use App\Services\DaisySmsWebhookProcessor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class DaisySmsWebhookTest extends TestCase
{
    use RefreshDatabase;

    protected function makeOrder(string $activationId, string $createdAt): VirtualNumberOrder
    {
        $user = User::factory()->create();

        return VirtualNumberOrder::create([
            'user_id' => $user->id,
            'api_order_id' => $activationId,
            'phone_number' => '+17579996569',
            'country' => '187',
            'operator' => 'Server 4',
            'server' => 'server4',
            'provider_key' => 'daisysms',
            'product' => 'WhatsApp',
            'cost' => 100,
            'provider_cost' => 1.60,
            'status' => 'pending',
            'created_at' => $createdAt,
            'updated_at' => $createdAt,
        ]);
    }

    protected function makeEvent(string $activationId, string $messageId, string $receivedAt, string $code = '671961'): int
    {
        return DB::table('daisy_sms_webhook_events')->insertGetId([
            'activation_id' => $activationId,
            'message_id' => $messageId,
            'sms_text' => 'Your verification code is ' . $code,
            'sms_code' => $code,
            'received_at' => $receivedAt,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_sms_received_before_purchase_is_ignored(): void
    {
        $order = $this->makeOrder('daisy-old-activation', '2026-11-28 14:30:00');
        $eventId = $this->makeEvent('daisy-old-activation', 'message-old', '2026-11-28 14:29:59');

        app(DaisySmsWebhookProcessor::class)->processEvent($eventId);

        $this->assertSame('pending', $order->fresh()->status);
        $this->assertNull($order->fresh()->sms_code);
        $this->assertSame('stale', DB::table('daisy_sms_webhook_events')->where('id', $eventId)->value('processing_result'));
    }

    public function test_sms_received_after_purchase_is_accepted(): void
    {
        $order = $this->makeOrder('daisy-new-activation', '2026-11-28 14:30:00');
        $eventId = $this->makeEvent('daisy-new-activation', 'message-new', '2026-11-28 14:30:01');

        app(DaisySmsWebhookProcessor::class)->processEvent($eventId);

        $this->assertSame('received', $order->fresh()->status);
        $this->assertSame('671961', $order->fresh()->sms_code);
        $this->assertSame('accepted', DB::table('daisy_sms_webhook_events')->where('id', $eventId)->value('processing_result'));
    }


    public function test_public_webhook_requires_secret_and_accepts_daisysms_payload(): void
    {
        $order = $this->makeOrder('123456', '2026-11-28 14:30:00');
        $token = hash_hmac('sha256', 'linkocial-daisysms-webhook', (string) config('app.key'));

        $this->postJson('/api/webhooks/daisysms/wrong-token', [
            'activationId' => 123456,
            'messageId' => 999,
            'code' => '333333',
            'text' => 'Your code is 333333',
            'receivedAt' => '2026-11-28 14:30:01',
        ])->assertNotFound();

        $this->postJson('/api/webhooks/daisysms/' . $token, [
            'activationId' => 123456,
            'messageId' => 999,
            'service' => 'go',
            'code' => '333333',
            'text' => 'Your code is 333333',
            'country' => 0,
            'receivedAt' => '2026-11-28 14:30:01',
        ])->assertOk()->assertJson(['success' => true]);

        $this->assertSame('333333', $order->fresh()->sms_code);
    }

    public function test_webhook_arriving_before_activation_id_is_saved_is_processed_afterward(): void
    {
        $eventId = $this->makeEvent('789012', 'message-early', '2026-11-28 14:30:01', '444444');
        app(DaisySmsWebhookProcessor::class)->processEvent($eventId);

        $this->assertNull(DB::table('daisy_sms_webhook_events')->where('id', $eventId)->value('processed_at'));

        $order = $this->makeOrder('789012', '2026-11-28 14:30:00');
        app(DaisySmsWebhookProcessor::class)->processForActivation('789012');

        $this->assertSame('444444', $order->fresh()->sms_code);
        $this->assertSame('accepted', DB::table('daisy_sms_webhook_events')->where('id', $eventId)->value('processing_result'));
    }

    public function test_webhook_event_is_idempotent_and_does_not_replace_first_code(): void
    {
        $order = $this->makeOrder('daisy-duplicate-activation', '2026-11-28 14:30:00');
        $firstEvent = $this->makeEvent('daisy-duplicate-activation', 'message-first', '2026-11-28 14:30:01', '111111');
        $secondEvent = $this->makeEvent('daisy-duplicate-activation', 'message-second', '2026-11-28 14:30:02', '222222');

        $processor = app(DaisySmsWebhookProcessor::class);
        $processor->processEvent($firstEvent);
        $processor->processEvent($secondEvent);

        $this->assertSame('111111', $order->fresh()->sms_code);
        $this->assertSame('duplicate_or_empty', DB::table('daisy_sms_webhook_events')->where('id', $secondEvent)->value('processing_result'));
    }
}
