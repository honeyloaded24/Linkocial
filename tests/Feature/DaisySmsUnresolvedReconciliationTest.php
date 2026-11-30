<?php

namespace Tests\Feature;

use App\Models\Setting;
use App\Models\Transaction;
use App\Models\User;
use App\Models\VirtualNumberOrder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class DaisySmsUnresolvedReconciliationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Setting::clearCache();
        Setting::set('daisysms_api_key', 'test-daisy-key');
        Cache::flush();
    }

    protected function makeOrder(string $activationId, string $phone = '+12025550123'): array
    {
        $user = new User();
        $user->first_name = 'Daisy';
        $user->last_name = 'Reconcile';
        $user->username = 'daisy_reconcile_' . uniqid();
        $user->email = 'daisy-reconcile-' . uniqid() . '@example.test';
        $user->password = bcrypt('password');
        $user->balance = 0;
        $user->save();

        $order = VirtualNumberOrder::create([
            'user_id' => $user->id,
            'api_order_id' => $activationId,
            'phone_number' => $phone,
            'country' => '187',
            'operator' => 'Server 4',
            'server' => 'server4',
            'provider_key' => 'daisysms',
            'product' => 'WhatsApp',
            'cost' => 1250,
            'provider_cost' => 1.25,
            'status' => 'unresolved',
            'sms_text' => 'DaisySMS purchase requires reconciliation.',
        ]);
        // created_at is guarded from mass assignment on this model.
        $order->created_at = now()->subMinutes(30);
        $order->save();

        Transaction::create([
            'user_id' => $user->id,
            'amount' => 1250,
            'type' => 'debit',
            'transaction_type' => 'virtual_number',
            'balance_before' => 1250,
            'balance_after' => 0,
            'description' => 'Virtual number purchase',
            'reference' => 'VN-DEBIT-' . $order->id,
        ]);

        return [$user, $order];
    }

    public function test_unresolved_daisy_activation_is_refunded_when_provider_confirms_no_activation(): void
    {
        [$user, $order] = $this->makeOrder('daisy-expired-activation-2001');

        Http::fake([
            'daisysms.io/*' => Http::response('NO_ACTIVATION', 200),
        ]);

        Artisan::call('vn:check-expired');

        $this->assertSame('failed', $order->fresh()->status);
        $this->assertSame(1250.0, (float) $user->fresh()->balance);
        $this->assertSame(1, Transaction::where('reference', 'REF-VN-' . $order->id)->count());

        // A subsequent scheduled run cannot refund the same order again.
        Artisan::call('vn:check-expired');
        $this->assertSame(1250.0, (float) $user->fresh()->balance);
        $this->assertSame(1, Transaction::where('reference', 'REF-VN-' . $order->id)->count());
    }

    public function test_unresolved_daisy_activation_with_received_sms_is_never_refunded(): void
    {
        [$user, $order] = $this->makeOrder('daisy-received-activation-2002');

        Http::fake([
            'daisysms.io/*' => Http::response('STATUS_OK:654321', 200, [
                'X-Text' => 'Your WhatsApp verification code is 654321',
            ]),
        ]);

        Artisan::call('vn:check-expired');

        $this->assertSame('received', $order->fresh()->status);
        $this->assertSame('654321', $order->fresh()->sms_code);
        $this->assertSame(0.0, (float) $user->fresh()->balance);
        $this->assertSame(0, Transaction::where('reference', 'REF-VN-' . $order->id)->count());
    }

    public function test_local_att_attempt_reference_is_not_sent_to_daisysms_as_activation_id(): void
    {
        [$user, $order] = $this->makeOrder('ATT_123_456_abcd', 'PENDING');

        Http::fake([
            'daisysms.io/*' => Http::response('NO_ACTIVATION', 200),
        ]);

        Artisan::call('vn:check-expired');

        Http::assertNothingSent();
        $this->assertSame('unresolved', $order->fresh()->status);
        $this->assertSame(0.0, (float) $user->fresh()->balance);
    }
}
