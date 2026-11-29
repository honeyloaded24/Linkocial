<?php

namespace Tests\Feature;

use App\Models\Setting;
use App\Models\User;
use App\Models\VirtualNumberOrder;
use Illuminate\Auth\Middleware\EnsureEmailIsVerified;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class DaisySmsPollingFallbackTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(EnsureEmailIsVerified::class);
        Setting::clearCache();
        Setting::set('daisysms_api_key', 'test-daisy-key');
    }

    protected function makeCustomer(): User
    {
        $user = new User();
        $user->first_name = 'Daisy';
        $user->last_name = 'Polling';
        $user->username = 'daisy_polling_' . uniqid();
        $user->email = 'daisy-polling-' . uniqid() . '@example.test';
        $user->password = bcrypt('password');
        $user->email_verified_at = now();
        $user->balance = 0;
        $user->save();

        return $user;
    }

    public function test_original_daisy_sms_code_is_delivered_from_status_poll_without_webhook(): void
    {
        $customer = $this->makeCustomer();
        $order = VirtualNumberOrder::create([
            'user_id' => $customer->id,
            'api_order_id' => 'daisy-poll-activation-1001',
            'phone_number' => '+12025550123',
            'country' => '187',
            'operator' => 'Server 4',
            'server' => 'server4',
            'provider_key' => 'daisysms',
            'product' => 'WhatsApp',
            'cost' => 100,
            'provider_cost' => 1.60,
            'status' => 'pending',
        ]);

        Http::fake([
            'daisysms.io/*' => Http::response('STATUS_OK:654321', 200, [
                'X-Text' => 'Your WhatsApp verification code is 654321',
            ]),
        ]);

        $this->actingAs($customer)
            ->getJson('/api/virtual-numbers/' . $order->id . '/check')
            ->assertOk()
            ->assertJsonPath('order.status', 'received')
            ->assertJsonPath('order.sms_code', '654321')
            ->assertJsonPath('order.sms_text', 'Your WhatsApp verification code is 654321');

        Http::assertSent(fn ($request) =>
            $request['action'] === 'getStatus'
            && (string) $request['id'] === 'daisy-poll-activation-1001'
            && (string) $request['text'] === '1'
        );
        $this->assertSame('654321', $order->fresh()->sms_code);
    }

    public function test_daisy_extra_activation_code_is_delivered_from_status_poll_without_webhook(): void
    {
        $customer = $this->makeCustomer();
        $order = VirtualNumberOrder::create([
            'user_id' => $customer->id,
            'api_order_id' => 'daisy-original-activation-1002',
            'phone_number' => '+12025550124',
            'country' => '187',
            'operator' => 'Server 4',
            'server' => 'server4',
            'provider_key' => 'daisysms',
            'product' => 'WhatsApp',
            'cost' => 100,
            'provider_cost' => 1.60,
            'status' => 'received',
            'sms_code' => '111111',
            'sms_text' => 'First code 111111',
            'daisy_extra_activation_id' => 'daisy-extra-activation-1002',
            'daisy_extra_activation_status' => 'waiting',
            'daisy_extra_activation_requested_at' => now()->subMinute(),
        ]);

        Http::fake([
            'daisysms.io/*' => Http::response('STATUS_OK:222222', 200, [
                'X-Text' => 'Your second verification code is 222222',
            ]),
        ]);

        $this->actingAs($customer)
            ->getJson('/api/virtual-numbers/' . $order->id . '/check')
            ->assertOk()
            ->assertJsonPath('order.sms_code', '111111')
            ->assertJsonPath('order.daisy_extra_sms_code', '222222')
            ->assertJsonPath('order.daisy_extra_activation_status', 'received');

        $fresh = $order->fresh();
        $this->assertSame('111111', $fresh->sms_code);
        $this->assertSame('222222', $fresh->daisy_extra_sms_code);
        $this->assertSame('Your second verification code is 222222', $fresh->daisy_extra_sms_text);
    }
}
