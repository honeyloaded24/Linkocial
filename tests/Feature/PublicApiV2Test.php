<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\Provider;
use App\Models\ProviderServiceMapping;
use App\Models\Service;
use App\Models\Order;
use App\Models\Transaction;
use App\Models\VirtualNumberOrder;
use App\Http\Controllers\VirtualNumberController;
use App\Http\Controllers\VtuController;
use App\Services\GongozconceptApi;
use App\Models\VtuOrder;
use App\Models\LogProduct;
use App\Models\LogItem;
use App\Models\LogOrder;
use App\Models\AiToolOrder;
use App\Models\AiToolProduct;
use App\Models\Setting;
use App\Models\ProductPricingSetting;
use Illuminate\Http\Request;
use App\Jobs\ProcessSmmOrder;
use App\Services\ProviderRouter;
use App\Services\SmmProviderService;
use App\Exceptions\ProviderTimeoutException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class PublicApiV2Test extends TestCase
{
    use RefreshDatabase;

    public function test_api_rate_limit_bucket_uses_bearer_token_not_caller_controlled_key(): void
    {
        $limiter = app(\Illuminate\Cache\RateLimiter::class)->limiter('api');
        $this->assertNotNull($limiter);

        $firstRequest = Request::create('/api/v2/account?key=caller-value-one', 'GET');
        $firstRequest->headers->set('Authorization', 'Bearer stable-api-token');
        $firstRequest->merge(['key' => 'caller-value-one']);

        $secondRequest = Request::create('/api/v2/account?key=caller-value-two', 'GET');
        $secondRequest->headers->set('Authorization', 'Bearer stable-api-token');
        $secondRequest->merge(['key' => 'caller-value-two']);

        $firstLimit = $limiter($firstRequest);
        $secondLimit = $limiter($secondRequest);

        // Caller-controlled query/body values must not rotate the same token's bucket.
        $this->assertSame($firstLimit->key, $secondLimit->key);
        $this->assertStringNotContainsString('stable-api-token', $firstLimit->key);

        $otherTokenRequest = Request::create('/api/v2/account?key=caller-value-one', 'GET');
        $otherTokenRequest->headers->set('Authorization', 'Bearer another-api-token');

        $otherLimit = $limiter($otherTokenRequest);
        $this->assertNotSame($firstLimit->key, $otherLimit->key);
        $this->assertSame(300, $firstLimit->maxAttempts);
    }

    public function test_order_history_endpoints_only_return_the_authenticated_users_records(): void
    {
        $owner = $this->apiCustomer();
        $other = User::factory()->create();
        $service = $this->activeSmmService();

        $ownSmm = Order::create([
            'user_id' => $owner->id, 'service_id' => $service->id,
            'link' => 'https://example.com/own', 'quantity' => 10,
            'charge' => 10, 'status' => 'completed',
        ]);
        $otherSmm = Order::create([
            'user_id' => $other->id, 'service_id' => $service->id,
            'link' => 'https://example.com/other', 'quantity' => 10,
            'charge' => 10, 'status' => 'completed',
        ]);

        $ownVirtual = VirtualNumberOrder::create([
            'user_id' => $owner->id, 'api_order_id' => 'OWN-VN-ORDER',
            'phone_number' => '+12025550101', 'country' => 'United States',
            'operator' => 'Server 1', 'server' => 'server1', 'product' => 'WhatsApp',
            'cost' => 250, 'provider_cost' => 1, 'status' => 'received',
        ]);
        $otherVirtual = VirtualNumberOrder::create([
            'user_id' => $other->id, 'api_order_id' => 'OTHER-VN-ORDER',
            'phone_number' => '+12025550102', 'country' => 'United States',
            'operator' => 'Server 1', 'server' => 'server1', 'product' => 'WhatsApp',
            'cost' => 250, 'provider_cost' => 1, 'status' => 'received',
        ]);

        $ownVtu = VtuOrder::create([
            'user_id' => $owner->id, 'service_type' => 'airtime', 'network' => '1',
            'phone_or_meter' => '08011111111', 'plan_or_amount' => '100',
            'cost' => 100, 'status' => 'completed',
        ]);
        $otherVtu = VtuOrder::create([
            'user_id' => $other->id, 'service_type' => 'airtime', 'network' => '1',
            'phone_or_meter' => '08022222222', 'plan_or_amount' => '100',
            'cost' => 100, 'status' => 'completed',
        ]);

        $ownLog = LogOrder::create([
            'user_id' => $owner->id, 'log_product_id' => null,
            'api_product_key' => 'test:own', 'product_name' => 'Own log',
            'quantity' => 1, 'unit_cost' => 100, 'total_cost' => 100,
            'external_order_id' => 'OWN-LOG-ORDER', 'status' => 'completed',
            'delivered_items' => json_encode([['details' => 'OWN-CREDENTIAL']]),
        ]);
        $otherLog = LogOrder::create([
            'user_id' => $other->id, 'log_product_id' => null,
            'api_product_key' => 'test:other', 'product_name' => 'Other log',
            'quantity' => 1, 'unit_cost' => 100, 'total_cost' => 100,
            'external_order_id' => 'OTHER-LOG-ORDER', 'status' => 'completed',
            'delivered_items' => json_encode([['details' => 'OTHER-SECRET-CREDENTIAL']]),
        ]);

        $ownAi = AiToolOrder::create([
            'user_id' => $owner->id, 'provider_product_id' => 'test:own',
            'product_name' => 'Own AI tool', 'provider' => 'pixelsub',
            'status' => 'processing', 'quantity' => 1,
            'unit_price_usdt' => 1, 'total_price_usdt' => 1,
            'exchange_rate' => 1500, 'unit_price_ngn' => 1500,
            'total_paid_ngn' => 1500, 'provider_cost_ngn' => 1500,
            'profit_ngn' => 0, 'max_total_usdt' => 1.05,
            'idempotency_key' => hash('sha256', 'own-api-history-order'),
        ]);
        $otherAi = AiToolOrder::create([
            'user_id' => $other->id, 'provider_product_id' => 'test:other',
            'product_name' => 'Other AI tool', 'provider' => 'pixelsub',
            'status' => 'completed', 'quantity' => 1,
            'unit_price_usdt' => 1, 'total_price_usdt' => 1,
            'exchange_rate' => 1500, 'unit_price_ngn' => 1500,
            'total_paid_ngn' => 1500, 'provider_cost_ngn' => 1500,
            'profit_ngn' => 0, 'max_total_usdt' => 1.05,
            'idempotency_key' => hash('sha256', 'other-api-history-order'),
        ]);
        \App\Models\AiToolOrderItem::create([
            'ai_tool_order_id' => $otherAi->id,
            'item_index' => 1,
            'code' => 'OTHER-AI-SECRET-CREDENTIAL',
        ]);

        $headers = ['Authorization' => 'Bearer api-smm-customer-key'];

        $this->withHeaders($headers)->getJson('/api/v2/orders/smm')
            ->assertOk()->assertJsonCount(1, 'data.data')
            ->assertJsonPath('data.data.0.id', $ownSmm->id)
            ->assertJsonMissing(['id' => $otherSmm->id]);

        $this->withHeaders($headers)->getJson('/api/v2/orders/virtual-numbers')
            ->assertOk()->assertJsonCount(1, 'data.data')
            ->assertJsonPath('data.data.0.id', $ownVirtual->id)
            ->assertJsonMissing(['id' => $otherVirtual->id]);

        $this->withHeaders($headers)->getJson('/api/v2/orders/vtu')
            ->assertOk()->assertJsonCount(1, 'data.data')
            ->assertJsonPath('data.data.0.id', $ownVtu->id)
            ->assertJsonMissing(['id' => $otherVtu->id]);

        $this->withHeaders($headers)->getJson('/api/v2/orders/digital-logs')
            ->assertOk()->assertJsonCount(1, 'data.data')
            ->assertJsonPath('data.data.0.id', $ownLog->id)
            ->assertJsonMissing(['id' => $otherLog->id])
            ->assertDontSee('OTHER-SECRET-CREDENTIAL');

        $this->withHeaders($headers)->getJson('/api/v2/orders/ai-tools')
            ->assertOk()->assertJsonCount(1, 'data.data')
            ->assertJsonPath('data.data.0.id', $ownAi->id)
            ->assertJsonMissing(['id' => $otherAi->id])
            ->assertDontSee('OTHER-AI-SECRET-CREDENTIAL');
    }

    public function test_v2_requires_a_bearer_api_key(): void
    {
        $this->getJson('/api/v2/account')
            ->assertUnauthorized()
            ->assertJsonPath('error.code', 'API_KEY_REQUIRED');
    }

    public function test_v2_rejects_an_invalid_api_key(): void
    {
        $this->withHeader('Authorization', 'Bearer invalid-key')
            ->getJson('/api/v2/account')
            ->assertUnauthorized()
            ->assertJsonPath('error.code', 'INVALID_API_KEY');
    }

    public function test_v2_returns_the_authenticated_account_without_exposing_the_api_key(): void
    {
        $user = User::factory()->create();
        $user->is_active = true;
        $user->email_verified_at = now();
        $user->api_key = 'test-linkocial-api-key';
        $user->save();

        $this->withHeader('Authorization', 'Bearer test-linkocial-api-key')
            ->getJson('/api/v2/account')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.id', $user->id)
            ->assertJsonMissingPath('data.api_key');
    }

    public function test_v2_authenticates_hashed_api_keys_without_exposing_them_on_the_user_model(): void
    {
        $user = User::factory()->create([
            'is_active' => true,
            'email_verified_at' => now(),
        ]);
        $plainKey = 'new-hashed-linkocial-api-key';
        $user->forceFill([
            'api_key' => null,
            'api_key_hash' => hash('sha256', $plainKey),
        ])->save();

        $this->withHeader('Authorization', 'Bearer ' . $plainKey)
            ->getJson('/api/v2/account')
            ->assertOk()
            ->assertJsonPath('data.id', $user->id)
            ->assertJsonMissingPath('data.api_key')
            ->assertJsonMissingPath('data.api_key_hash');

        $this->assertSame(hash('sha256', $plainKey), $user->fresh()->api_key_hash);
        $this->assertNull($user->fresh()->api_key);
        $this->assertArrayNotHasKey('api_key', $user->fresh()->toArray());
        $this->assertArrayNotHasKey('api_key_hash', $user->fresh()->toArray());
    }

    public function test_v2_upgrades_a_legacy_plaintext_api_key_after_successful_authentication(): void
    {
        $user = User::factory()->create([
            'is_active' => true,
            'email_verified_at' => now(),
        ]);
        $legacyKey = 'legacy-linkocial-api-key';
        $user->forceFill([
            'api_key' => $legacyKey,
            'api_key_hash' => null,
        ])->save();

        $this->withHeader('Authorization', 'Bearer ' . $legacyKey)
            ->getJson('/api/v2/account')
            ->assertOk()
            ->assertJsonPath('data.id', $user->id);

        $this->assertSame(hash('sha256', $legacyKey), $user->fresh()->api_key_hash);
        $this->assertNull($user->fresh()->api_key);
    }

    public function test_v2_rejects_unverified_accounts(): void
    {
        $user = User::factory()->create();
        $user->is_active = true;
        $user->email_verified_at = null;
        $user->api_key = 'unverified-linkocial-api-key';
        $user->save();

        $this->withHeader('Authorization', 'Bearer unverified-linkocial-api-key')
            ->getJson('/api/v2/account')
            ->assertForbidden()
            ->assertJsonPath('error.code', 'EMAIL_NOT_VERIFIED');
    }

    public function test_v2_rejects_inactive_accounts(): void
    {
        $user = User::factory()->create();
        $user->is_active = false;
        $user->email_verified_at = now();
        $user->api_key = 'inactive-linkocial-api-key';
        $user->save();

        $this->withHeader('Authorization', 'Bearer inactive-linkocial-api-key')
            ->getJson('/api/v2/account')
            ->assertForbidden()
            ->assertJsonPath('error.code', 'ACCOUNT_INACTIVE');
    }

    private function apiCustomer(float $balance = 5000): User
    {
        $user = User::factory()->create();
        $user->balance = $balance;
        $user->is_active = true;
        $user->email_verified_at = now();
        $user->api_key = 'api-smm-customer-key';
        $user->save();

        return $user;
    }

    private function activeSmmService(): Service
    {
        $provider = Provider::create([
            'name' => 'Test SMM Provider',
            'api_url' => 'https://provider.example/api',
            'api_key' => 'test-provider-key',
            'is_active' => true,
            'currency' => 'NGN',
            'pricing_mode' => 'percentage',
            'percentage_markup' => 0,
            'fixed_markup_per_k' => 0,
        ]);

        $service = Service::create([
            'name' => 'Instagram Followers',
            'category' => 'Instagram',
            'description' => 'Test service',
            'selling_price' => 1000,
            'type' => 'Default',
            'min' => 10,
            'max' => 10000,
            'is_active' => true,
        ]);

        ProviderServiceMapping::create([
            'service_id' => $service->id,
            'provider_id' => $provider->id,
            'provider_service_id' => 'provider-service-1',
            'original_price' => 500,
            'priority' => 1,
            'is_active' => true,
        ]);

        return $service;
    }

    public function test_pending_api_smm_orders_are_recovered_by_the_scheduled_dispatch_command(): void
    {
        Queue::fake();
        $user = $this->apiCustomer();
        $service = $this->activeSmmService();

        $order = Order::create([
            'user_id' => $user->id,
            'service_id' => $service->id,
            'link' => 'https://instagram.com/recovery',
            'quantity' => 100,
            'charge' => 100,
            'status' => 'pending',
            'api_idempotency_key' => 'smm-recovery-order-2026',
            'api_dispatch_attempted_at' => null,
        ]);

        $this->artisan('smm:dispatch-pending-api-orders')->assertExitCode(0);

        Queue::assertPushed(ProcessSmmOrder::class, fn ($job) => $job->order->id === $order->id);
        $this->assertNotNull($order->fresh()->api_dispatch_attempted_at);
    }

    public function test_dispatch_recovery_retries_stale_attempts_but_skips_recently_dispatched_orders(): void
    {
        Queue::fake();
        $user = $this->apiCustomer();
        $service = $this->activeSmmService();

        $stale = Order::create([
            'user_id' => $user->id, 'service_id' => $service->id,
            'link' => 'https://instagram.com/stale', 'quantity' => 100,
            'charge' => 100, 'status' => 'pending',
            'api_idempotency_key' => 'smm-stale-recovery-2026',
            'api_dispatch_attempted_at' => now()->subMinutes(6),
        ]);
        $recent = Order::create([
            'user_id' => $user->id, 'service_id' => $service->id,
            'link' => 'https://instagram.com/recent', 'quantity' => 100,
            'charge' => 100, 'status' => 'pending',
            'api_idempotency_key' => 'smm-recent-recovery-2026',
            'api_dispatch_attempted_at' => now()->subMinute(),
        ]);

        $this->artisan('smm:dispatch-pending-api-orders')->assertExitCode(0);

        Queue::assertPushed(ProcessSmmOrder::class, 1);
        Queue::assertPushed(ProcessSmmOrder::class, fn ($job) => $job->order->id === $stale->id);
        $this->assertNotNull($recent->fresh()->api_dispatch_attempted_at);
        $this->assertSame(
            $recent->api_dispatch_attempted_at->toDateTimeString(),
            $recent->fresh()->api_dispatch_attempted_at->toDateTimeString()
        );
    }

    public function test_api_smm_purchase_debits_wallet_records_ledger_and_queues_existing_provider_job(): void
    {
        Queue::fake();
        $user = $this->apiCustomer();
        $service = $this->activeSmmService();

        $response = $this->withHeaders([
            'Authorization' => 'Bearer api-smm-customer-key',
            'Idempotency-Key' => 'smm-order-20261207-001',
        ])->postJson('/api/v2/orders/smm', [
            'service_id' => $service->id,
            'link' => 'https://instagram.com/example',
            'quantity' => 1000,
        ]);

        $response->assertStatus(202)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.order.service_id', $service->id)
            ->assertJsonPath('data.order.quantity', 1000)
            ->assertJsonPath('data.order.charge', '1000.00')
            ->assertJsonPath('data.order.status', 'pending')
            ->assertJsonPath('data.idempotency_replayed', false);

        $this->assertEquals(4000.00, (float) $user->fresh()->balance);
        $this->assertSame(1, Order::where('user_id', $user->id)->count());
        $this->assertSame(1, Transaction::where('user_id', $user->id)->where('type', 'debit')->count());
        $this->assertSame(0, Transaction::where('user_id', $user->id)->where('type', 'credit')->count());
        $this->assertCount(1, Queue::pushed(ProcessSmmOrder::class));
    }

    public function test_api_smm_idempotency_replay_does_not_debit_or_dispatch_twice(): void
    {
        Queue::fake();
        $user = $this->apiCustomer();
        $service = $this->activeSmmService();
        $headers = [
            'Authorization' => 'Bearer api-smm-customer-key',
            'Idempotency-Key' => 'smm-idempotency-20261207',
        ];
        $payload = [
            'service_id' => $service->id,
            'link' => 'https://instagram.com/example',
            'quantity' => 1000,
        ];

        $first = $this->withHeaders($headers)->postJson('/api/v2/orders/smm', $payload);
        $first->assertStatus(202);
        $orderId = $first->json('data.order.id');

        $second = $this->withHeaders($headers)->postJson('/api/v2/orders/smm', $payload);
        $second->assertOk()
            ->assertJsonPath('data.order.id', $orderId)
            ->assertJsonPath('data.idempotency_replayed', true);

        $this->assertEquals(4000.00, (float) $user->fresh()->balance);
        $this->assertSame(1, Order::where('user_id', $user->id)->count());
        $this->assertSame(1, Transaction::where('user_id', $user->id)->where('type', 'debit')->count());
        $this->assertCount(1, Queue::pushed(ProcessSmmOrder::class));
    }

    public function test_api_smm_rejects_reusing_idempotency_key_with_different_payload(): void
    {
        Queue::fake();
        $this->apiCustomer();
        $service = $this->activeSmmService();
        $headers = [
            'Authorization' => 'Bearer api-smm-customer-key',
            'Idempotency-Key' => 'smm-key-payload-check',
        ];

        $this->withHeaders($headers)->postJson('/api/v2/orders/smm', [
            'service_id' => $service->id,
            'link' => 'https://instagram.com/example',
            'quantity' => 1000,
        ])->assertStatus(202);

        $this->withHeaders($headers)->postJson('/api/v2/orders/smm', [
            'service_id' => $service->id,
            'link' => 'https://instagram.com/another',
            'quantity' => 1000,
        ])->assertStatus(409)
            ->assertJsonPath('error.code', 'IDEMPOTENCY_KEY_REUSED');

        $this->assertSame(1, Order::count());
    }

    public function test_api_smm_insufficient_balance_creates_no_order_or_ledger_entry(): void
    {
        Queue::fake();
        $user = $this->apiCustomer(500);
        $service = $this->activeSmmService();

        $this->withHeaders([
            'Authorization' => 'Bearer api-smm-customer-key',
            'Idempotency-Key' => 'smm-insufficient-20261207',
        ])->postJson('/api/v2/orders/smm', [
            'service_id' => $service->id,
            'link' => 'https://instagram.com/example',
            'quantity' => 1000,
        ])->assertStatus(402)
            ->assertJsonPath('error.code', 'INSUFFICIENT_BALANCE');

        $this->assertEquals(500.00, (float) $user->fresh()->balance);
        $this->assertSame(0, Order::count());
        $this->assertSame(0, Transaction::count());
        Queue::assertNothingPushed();
    }

    public function test_api_smm_requires_a_valid_idempotency_key_and_respects_service_quantity_limits(): void
    {
        Queue::fake();
        $this->apiCustomer();
        $service = $this->activeSmmService();

        $this->withHeader('Authorization', 'Bearer api-smm-customer-key')
            ->postJson('/api/v2/orders/smm', [
                'service_id' => $service->id,
                'link' => 'https://instagram.com/example',
                'quantity' => 1000,
            ])->assertStatus(422)
            ->assertJsonPath('error.code', 'IDEMPOTENCY_KEY_REQUIRED');

        $this->withHeaders([
            'Authorization' => 'Bearer api-smm-customer-key',
            'Idempotency-Key' => 'smm-out-of-range-2026',
        ])->postJson('/api/v2/orders/smm', [
            'service_id' => $service->id,
            'link' => 'https://instagram.com/example',
            'quantity' => 5,
        ])->assertStatus(422)
            ->assertJsonPath('error.code', 'QUANTITY_OUT_OF_RANGE');

        $this->assertSame(0, Order::count());
        $this->assertSame(0, Transaction::count());
        Queue::assertNothingPushed();
    }

    public function test_api_smm_rejects_services_without_an_active_provider_before_debiting(): void
    {
        Queue::fake();
        $user = $this->apiCustomer();

        $service = Service::create([
            'name' => 'Unavailable Service',
            'category' => 'Instagram',
            'description' => 'No active provider mapping',
            'selling_price' => 1000,
            'type' => 'Default',
            'min' => 10,
            'max' => 10000,
            'is_active' => true,
        ]);

        $this->withHeaders([
            'Authorization' => 'Bearer api-smm-customer-key',
            'Idempotency-Key' => 'smm-no-provider-2026',
        ])->postJson('/api/v2/orders/smm', [
            'service_id' => $service->id,
            'link' => 'https://instagram.com/example',
            'quantity' => 1000,
        ])->assertNotFound()
            ->assertJsonPath('error.code', 'SERVICE_UNAVAILABLE');

        $this->assertEquals(5000.00, (float) $user->fresh()->balance);
        $this->assertSame(0, Order::count());
        $this->assertSame(0, Transaction::count());
        Queue::assertNothingPushed();
    }

    public function test_api_smm_confirmed_provider_rejection_refunds_once_through_existing_job(): void
    {
        Queue::fake();
        $user = $this->apiCustomer();
        $service = $this->activeSmmService();

        Http::fake([
            'provider.example/api' => Http::sequence()
                ->push(['balance' => 10000])
                ->push(['error' => 'service rejected'], 400),
        ]);

        $this->withHeaders([
            'Authorization' => 'Bearer api-smm-customer-key',
            'Idempotency-Key' => 'smm-refund-confirmed-2026',
        ])->postJson('/api/v2/orders/smm', [
            'service_id' => $service->id,
            'link' => 'https://instagram.com/example',
            'quantity' => 1000,
        ])->assertStatus(202);

        $order = Order::where('user_id', $user->id)->firstOrFail();
        (new ProcessSmmOrder($order, $service))->handle(app(ProviderRouter::class));

        $this->assertSame('failed', $order->fresh()->status);
        $this->assertTrue((bool) $order->fresh()->is_refunded);
        $this->assertEquals(5000.00, (float) $user->fresh()->balance);
        $this->assertSame(1, Transaction::where('user_id', $user->id)->where('type', 'debit')->count());
        $this->assertSame(1, Transaction::where('user_id', $user->id)->where('type', 'credit')->count());
        $this->assertSame('REF-SMM-' . $order->id, Transaction::where('user_id', $user->id)->where('type', 'credit')->value('reference'));
    }

    public function test_api_smm_ambiguous_provider_response_keeps_debit_and_does_not_refund(): void
    {
        Queue::fake();
        $user = $this->apiCustomer();
        $service = $this->activeSmmService();

        Http::fake([
            'provider.example/api' => Http::sequence()
                ->push(['balance' => 10000])
                ->push(['error' => 'gateway timeout'], 500),
        ]);

        $this->withHeaders([
            'Authorization' => 'Bearer api-smm-customer-key',
            'Idempotency-Key' => 'smm-ambiguous-2026',
        ])->postJson('/api/v2/orders/smm', [
            'service_id' => $service->id,
            'link' => 'https://instagram.com/example',
            'quantity' => 1000,
        ])->assertStatus(202);

        $order = Order::where('user_id', $user->id)->firstOrFail();
        (new ProcessSmmOrder($order, $service))->handle(app(ProviderRouter::class));

        $this->assertSame('unresolved', $order->fresh()->status);
        $this->assertFalse((bool) $order->fresh()->is_refunded);
        $this->assertEquals(4000.00, (float) $user->fresh()->balance);
        $this->assertSame(1, Transaction::where('user_id', $user->id)->where('type', 'debit')->count());
        $this->assertSame(0, Transaction::where('user_id', $user->id)->where('type', 'credit')->count());
    }

    public function test_smm_provider_5xx_is_preserved_as_ambiguous_not_a_definitive_failure(): void
    {
        Http::fake([
            'provider.example/api' => Http::response(['error' => 'gateway timeout'], 500),
        ]);

        $provider = new Provider([
            'name' => 'Test SMM Provider',
            'api_url' => 'https://provider.example/api',
            'api_key' => 'test-provider-key',
            'is_active' => true,
        ]);

        try {
            app(SmmProviderService::class)->placeOrder($provider, 'service-1', 'https://instagram.com/example', 100);
            $this->fail('Expected an ambiguous provider outcome exception.');
        } catch (ProviderTimeoutException $exception) {
            $this->assertSame('SMM provider purchase outcome could not be confirmed.', $exception->getMessage());
        }
    }

    public function test_legacy_reseller_routes_are_retired_but_public_stats_remains(): void
    {
        $this->postJson('/api/v1', ['action' => 'services'])
            ->assertStatus(410)
            ->assertJsonPath('error.code', 'API_VERSION_RETIRED');

        $this->postJson('/api', ['action' => 'services'])
            ->assertStatus(410)
            ->assertJsonPath('error.code', 'API_VERSION_RETIRED');

        $this->postJson('/v1', ['action' => 'services'])
            ->assertStatus(410)
            ->assertJsonPath('error.code', 'API_VERSION_RETIRED');

        $this->assertTrue(Route::has('api.public-stats'));
        $this->assertFalse(Route::has('api.v1'));
        $this->assertFalse(Route::has('api.root'));
    }

    public function test_api_virtual_number_purchase_uses_existing_workflow_and_replays_idempotently(): void
    {
        $user = $this->apiCustomer();
        $activationId = 'API-VN-' . uniqid();
        $controller = \Mockery::mock(VirtualNumberController::class);
        $controller->shouldReceive('purchase')->once()->andReturnUsing(function (Request $request) use ($user, $activationId) {
            $order = VirtualNumberOrder::create([
                'user_id' => $user->id,
                'api_order_id' => $activationId,
                'api_idempotency_key' => $request->attributes->get('public_api_idempotency_key'),
                'api_request_hash' => $request->attributes->get('public_api_request_hash'),
                'phone_number' => '+12025550123',
                'country' => 'United States',
                'operator' => 'Server 1',
                'server' => 'server1',
                'product' => 'WhatsApp',
                'cost' => 250,
                'provider_cost' => 1,
                'status' => 'pending',
                'expires_at' => now()->addMinutes(20),
            ]);

            return response()->json(['success' => true, 'order' => $order]);
        });
        app()->instance(VirtualNumberController::class, $controller);

        $headers = [
            'Authorization' => 'Bearer api-smm-customer-key',
            'Idempotency-Key' => 'vn-api-order-20261207-001',
        ];
        $payload = [
            'country' => '187',
            'product' => 'WhatsApp',
            'server' => 'server1',
            'expected_price' => 250,
        ];

        $first = $this->withHeaders($headers)->postJson('/api/v2/orders/virtual-numbers', $payload);
        $first->assertStatus(202)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.order.phone_number', '+12025550123')
            ->assertJsonPath('data.order.status', 'pending')
            ->assertJsonPath('data.idempotency_replayed', false);

        $second = $this->withHeaders($headers)->postJson('/api/v2/orders/virtual-numbers', $payload);
        $second->assertOk()
            ->assertJsonPath('data.order.id', $first->json('data.order.id'))
            ->assertJsonPath('data.idempotency_replayed', true);

        $this->assertSame(1, VirtualNumberOrder::where('user_id', $user->id)->count());
    }

    public function test_api_virtual_number_idempotency_key_cannot_be_reused_with_different_purchase_details(): void
    {
        $user = $this->apiCustomer();
        $activationId = 'API-VN-' . uniqid();
        $controller = \Mockery::mock(VirtualNumberController::class);
        $controller->shouldReceive('purchase')->once()->andReturnUsing(function (Request $request) use ($user, $activationId) {
            $order = VirtualNumberOrder::create([
                'user_id' => $user->id,
                'api_order_id' => $activationId,
                'api_idempotency_key' => $request->attributes->get('public_api_idempotency_key'),
                'api_request_hash' => $request->attributes->get('public_api_request_hash'),
                'phone_number' => '+12025550123',
                'country' => 'United States',
                'operator' => 'Server 1',
                'server' => 'server1',
                'product' => 'WhatsApp',
                'cost' => 250,
                'provider_cost' => 1,
                'status' => 'pending',
            ]);

            return response()->json(['success' => true, 'order' => $order]);
        });
        app()->instance(VirtualNumberController::class, $controller);

        $headers = [
            'Authorization' => 'Bearer api-smm-customer-key',
            'Idempotency-Key' => 'vn-api-key-payload-2026',
        ];

        $this->withHeaders($headers)->postJson('/api/v2/orders/virtual-numbers', [
            'country' => '187',
            'product' => 'WhatsApp',
            'server' => 'server1',
        ])->assertStatus(202);

        $this->withHeaders($headers)->postJson('/api/v2/orders/virtual-numbers', [
            'country' => '16',
            'product' => 'WhatsApp',
            'server' => 'server1',
        ])->assertStatus(409)
            ->assertJsonPath('error.code', 'IDEMPOTENCY_KEY_REUSED');

        $this->assertSame(1, VirtualNumberOrder::where('user_id', $user->id)->count());
    }

    public function test_api_virtual_number_ambiguous_provider_outcome_is_returned_as_verification_pending(): void
    {
        $user = $this->apiCustomer();
        $activationId = 'API-VN-UNRESOLVED-' . uniqid();
        $controller = \Mockery::mock(VirtualNumberController::class);
        $controller->shouldReceive('purchase')->once()->andReturnUsing(function (Request $request) use ($user, $activationId) {
            $order = VirtualNumberOrder::create([
                'user_id' => $user->id,
                'api_order_id' => $activationId,
                'api_idempotency_key' => $request->attributes->get('public_api_idempotency_key'),
                'api_request_hash' => $request->attributes->get('public_api_request_hash'),
                'phone_number' => 'PENDING',
                'country' => '187',
                'operator' => 'Server 1',
                'server' => 'server1',
                'product' => 'WhatsApp',
                'cost' => 250,
                'provider_cost' => 0,
                'status' => 'unresolved',
            ]);

            return response()->json([
                'error' => 'Provider outcome is being verified.',
                'order_id' => $order->id,
                'status' => 'unresolved',
            ], 504);
        });
        app()->instance(VirtualNumberController::class, $controller);

        $this->withHeaders([
            'Authorization' => 'Bearer api-smm-customer-key',
            'Idempotency-Key' => 'vn-api-timeout-20261207',
        ])->postJson('/api/v2/orders/virtual-numbers', [
            'country' => '187',
            'product' => 'WhatsApp',
            'server' => 'server1',
        ])->assertStatus(202)
            ->assertJsonPath('data.order.status', 'unresolved')
            ->assertJsonPath('data.provider_outcome', 'verification_required');

        $this->assertSame(1, VirtualNumberOrder::where('user_id', $user->id)->count());
        $this->assertSame(0, Transaction::where('user_id', $user->id)->count());
    }

    public function test_api_virtual_number_purchase_requires_idempotency_key(): void
    {
        $this->apiCustomer();

        $this->withHeader('Authorization', 'Bearer api-smm-customer-key')
            ->postJson('/api/v2/orders/virtual-numbers', [
                'country' => '187',
                'product' => 'WhatsApp',
                'server' => 'server1',
            ])->assertStatus(422)
            ->assertJsonPath('error.code', 'IDEMPOTENCY_KEY_REQUIRED');
    }

    public function test_vtu_api_purchase_replays_the_same_order_without_calling_the_workflow_twice(): void
    {
        $user = $this->apiCustomer();
        $controller = \Mockery::mock(VtuController::class);
        $controller->shouldReceive('purchaseAirtime')->once()->andReturnUsing(function (Request $request) use ($user) {
            $order = VtuOrder::create([
                'user_id' => $user->id,
                'service_type' => 'airtime',
                'network' => '1',
                'phone_or_meter' => '08012345678',
                'plan_or_amount' => 100,
                'cost' => 100,
                'status' => 'completed',
                'api_idempotency_key' => $request->attributes->get('public_api_idempotency_key'),
                'api_request_hash' => $request->attributes->get('public_api_request_hash'),
            ]);

            return redirect('/vtu');
        });
        app()->instance(VtuController::class, $controller);

        $headers = [
            'Authorization' => 'Bearer api-smm-customer-key',
            'Idempotency-Key' => 'vtu-airtime-20261207-001',
        ];
        $payload = [
            'service_type' => 'airtime',
            'network' => 1,
            'phone' => '08012345678',
            'amount' => 100,
        ];

        $first = $this->withHeaders($headers)->postJson('/api/v2/orders/vtu', $payload);
        $first->assertStatus(202)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.order.service_type', 'airtime')
            ->assertJsonPath('data.order.status', 'completed')
            ->assertJsonPath('data.idempotency_replayed', false);

        $this->withHeaders($headers)->postJson('/api/v2/orders/vtu', $payload)
            ->assertStatus(202)
            ->assertJsonPath('data.order.id', $first->json('data.order.id'))
            ->assertJsonPath('data.idempotency_replayed', true);

        $this->assertSame(1, VtuOrder::where('user_id', $user->id)->count());
    }

    public function test_vtu_api_idempotency_key_cannot_be_reused_with_different_details(): void
    {
        $user = $this->apiCustomer();
        $controller = \Mockery::mock(VtuController::class);
        $controller->shouldReceive('purchaseAirtime')->once()->andReturnUsing(function (Request $request) use ($user) {
            return VtuOrder::create([
                'user_id' => $user->id,
                'service_type' => 'airtime',
                'network' => '1',
                'phone_or_meter' => '08012345678',
                'plan_or_amount' => 100,
                'cost' => 100,
                'status' => 'processing',
                'api_idempotency_key' => $request->attributes->get('public_api_idempotency_key'),
                'api_request_hash' => $request->attributes->get('public_api_request_hash'),
            ]) ? redirect('/vtu') : redirect('/vtu');
        });
        app()->instance(VtuController::class, $controller);

        $headers = [
            'Authorization' => 'Bearer api-smm-customer-key',
            'Idempotency-Key' => 'vtu-payload-key-20261207',
        ];

        $this->withHeaders($headers)->postJson('/api/v2/orders/vtu', [
            'service_type' => 'airtime',
            'network' => 1,
            'phone' => '08012345678',
            'amount' => 100,
        ])->assertStatus(202);

        $this->withHeaders($headers)->postJson('/api/v2/orders/vtu', [
            'service_type' => 'airtime',
            'network' => 1,
            'phone' => '08087654321',
            'amount' => 100,
        ])->assertStatus(409)
            ->assertJsonPath('error.code', 'IDEMPOTENCY_KEY_REUSED');

        $this->assertSame(1, VtuOrder::where('user_id', $user->id)->count());
    }

    public function test_vtu_api_purchase_requires_idempotency_key_and_valid_service_type(): void
    {
        $this->apiCustomer();

        $this->withHeader('Authorization', 'Bearer api-smm-customer-key')
            ->postJson('/api/v2/orders/vtu', [
                'service_type' => 'airtime',
                'network' => 1,
                'phone' => '08012345678',
                'amount' => 100,
            ])->assertStatus(422)
            ->assertJsonPath('error.code', 'IDEMPOTENCY_KEY_REQUIRED');

        $this->withHeaders([
            'Authorization' => 'Bearer api-smm-customer-key',
            'Idempotency-Key' => 'vtu-invalid-type-2026',
        ])->postJson('/api/v2/orders/vtu', [
            'service_type' => 'esim',
        ])->assertStatus(422)
            ->assertJsonPath('error.code', 'INVALID_SERVICE_TYPE');
    }

    public function test_vtu_api_keeps_ambiguous_provider_outcomes_pending_without_refund(): void
    {
        $user = $this->apiCustomer();
        $controller = \Mockery::mock(VtuController::class);
        $controller->shouldReceive('purchaseAirtime')->once()->andReturnUsing(function (Request $request) use ($user) {
            VtuOrder::create([
                'user_id' => $user->id,
                'service_type' => 'airtime',
                'network' => '1',
                'phone_or_meter' => '08012345678',
                'plan_or_amount' => 100,
                'cost' => 100,
                'status' => 'processing',
                'api_response' => json_encode(['ambiguous' => true]),
                'api_idempotency_key' => $request->attributes->get('public_api_idempotency_key'),
                'api_request_hash' => $request->attributes->get('public_api_request_hash'),
            ]);

            return redirect('/vtu');
        });
        app()->instance(VtuController::class, $controller);

        $this->withHeaders([
            'Authorization' => 'Bearer api-smm-customer-key',
            'Idempotency-Key' => 'vtu-ambiguous-20261207',
        ])->postJson('/api/v2/orders/vtu', [
            'service_type' => 'airtime',
            'network' => 1,
            'phone' => '08012345678',
            'amount' => 100,
        ])->assertStatus(202)
            ->assertJsonPath('data.order.status', 'processing')
            ->assertJsonPath('data.provider_outcome', 'verification_required');
    }


    public function test_vtu_api_airtime_uses_existing_wallet_and_ledger_flow_on_success(): void
    {
        $user = $this->apiCustomer(5000);
        $provider = \Mockery::mock(GongozconceptApi::class);
        $provider->shouldReceive('buyAirtime')->once()->andReturn(['status' => 'successful']);
        app()->instance(GongozconceptApi::class, $provider);

        $this->withHeaders([
            'Authorization' => 'Bearer api-smm-customer-key',
            'Idempotency-Key' => 'vtu-live-flow-success-2026',
        ])->postJson('/api/v2/orders/vtu', [
            'service_type' => 'airtime',
            'network' => 1,
            'phone' => '08012345678',
            'amount' => 100,
        ])->assertStatus(202)
            ->assertJsonPath('data.order.status', 'completed');

        $this->assertEquals(4900.00, (float) $user->fresh()->balance);
        $this->assertSame(1, Transaction::where('user_id', $user->id)->where('type', 'debit')->where('transaction_type', 'vtu_airtime')->count());
        $this->assertSame(0, Transaction::where('user_id', $user->id)->where('type', 'credit')->count());
        $this->assertSame(1, VtuOrder::where('user_id', $user->id)->count());
    }

    public function test_vtu_api_airtime_ambiguous_provider_result_keeps_debit_and_does_not_refund(): void
    {
        $user = $this->apiCustomer(5000);
        $provider = \Mockery::mock(GongozconceptApi::class);
        $provider->shouldReceive('buyAirtime')->once()->andReturn([
            'status' => false,
            'ambiguous' => true,
            'message' => 'Provider outcome could not be confirmed.',
        ]);
        app()->instance(GongozconceptApi::class, $provider);

        $this->withHeaders([
            'Authorization' => 'Bearer api-smm-customer-key',
            'Idempotency-Key' => 'vtu-live-flow-ambiguous-2026',
        ])->postJson('/api/v2/orders/vtu', [
            'service_type' => 'airtime',
            'network' => 1,
            'phone' => '08012345678',
            'amount' => 100,
        ])->assertStatus(202)
            ->assertJsonPath('data.order.status', 'processing')
            ->assertJsonPath('data.provider_outcome', 'verification_required');

        $this->assertEquals(4900.00, (float) $user->fresh()->balance);
        $this->assertSame(1, Transaction::where('user_id', $user->id)->where('type', 'debit')->count());
        $this->assertSame(0, Transaction::where('user_id', $user->id)->where('type', 'credit')->count());
    }

    public function test_vtu_api_airtime_refunds_only_after_provider_returns_a_definitive_failure(): void
    {
        $user = $this->apiCustomer(5000);
        $provider = \Mockery::mock(GongozconceptApi::class);
        $provider->shouldReceive('buyAirtime')->once()->andReturn([
            'status' => false,
            'message' => 'The requested service is unavailable.',
        ]);
        app()->instance(GongozconceptApi::class, $provider);

        $this->withHeaders([
            'Authorization' => 'Bearer api-smm-customer-key',
            'Idempotency-Key' => 'vtu-live-flow-failure-2026',
        ])->postJson('/api/v2/orders/vtu', [
            'service_type' => 'airtime',
            'network' => 1,
            'phone' => '08012345678',
            'amount' => 100,
        ])->assertStatus(422)
            ->assertJsonPath('error.code', 'PROVIDER_REJECTED')
            ->assertJsonPath('error.details.order.status', 'refunded');

        $this->assertEquals(5000.00, (float) $user->fresh()->balance);
        $this->assertSame(1, Transaction::where('user_id', $user->id)->where('type', 'debit')->count());
        $this->assertSame(1, Transaction::where('user_id', $user->id)->where('type', 'credit')->where('transaction_type', 'vtu_refund')->count());
    }


    private function localDigitalLogProduct(int $stock = 1, float $price = 1500): LogProduct
    {
        return LogProduct::create([
            'type' => 'local',
            'name' => 'Local Digital Log',
            'base_api_price' => 0,
            'unit_price' => $price,
            'our_price' => $price,
            'in_stock' => $stock,
            'is_active' => true,
        ]);
    }

    private function rakibDigitalLogProduct(int $stock = 5): LogProduct
    {
        Setting::clearCache();
        Setting::set('rakibsocials_api_key', 'test-rakib-api-key');
        ProductPricingSetting::updateOrCreate(
            ['product_key' => 'logs'],
            [
                'currency' => 'NGN',
                'fix_rate' => 1500,
                'pricing_mode' => 'percentage',
                'percentage_markup' => 0,
                'fixed_markup' => 0,
                'rounding_rule' => '2_decimal',
            ]
        );

        return LogProduct::create([
            'type' => 'api',
            'api_product_id' => 123,
            'api_product_key' => 'rakibsocials:123',
            'name' => 'Rakib Digital Log',
            'base_api_price' => 1000,
            'unit_price' => 1000,
            'our_price' => 0,
            'in_stock' => $stock,
            'is_active' => true,
        ]);
    }

    public function test_digital_log_api_local_purchase_delivers_inventory_and_replays_without_second_debit(): void
    {
        $user = $this->apiCustomer(5000);
        $product = $this->localDigitalLogProduct();
        LogItem::create([
            'log_product_id' => $product->id,
            'content' => 'LOGIN|PASSWORD|RECOVERY',
            'is_sold' => false,
        ]);

        $headers = [
            'Authorization' => 'Bearer api-smm-customer-key',
            'Idempotency-Key' => 'digital-local-order-2026',
        ];
        $payload = ['product_id' => $product->id, 'quantity' => 1];

        $first = $this->withHeaders($headers)->postJson('/api/v2/orders/digital-logs', $payload);
        $first->assertStatus(202)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.order.status', 'completed')
            ->assertJsonPath('data.idempotency_replayed', false)
            ->assertJsonPath('data.delivered_items.0.details', 'LOGIN|PASSWORD|RECOVERY');

        $orderId = $first->json('data.order.id');

        $this->withHeaders($headers)->postJson('/api/v2/orders/digital-logs', $payload)
            ->assertStatus(200)
            ->assertJsonPath('data.order.id', $orderId)
            ->assertJsonPath('data.idempotency_replayed', true)
            ->assertJsonPath('data.delivered_items.0.details', 'LOGIN|PASSWORD|RECOVERY');

        $this->assertSame(1, LogOrder::where('user_id', $user->id)->count());
        $this->assertSame(1, Transaction::where('user_id', $user->id)->where('type', 'debit')->where('transaction_type', 'log_purchase')->count());
        $this->assertSame(0, Transaction::where('user_id', $user->id)->where('type', 'credit')->count());
        $this->assertEquals(3500.00, (float) $user->fresh()->balance);
        $this->assertTrue(LogItem::where('log_product_id', $product->id)->first()->is_sold);
        $this->assertSame(0, (int) $product->fresh()->in_stock);
    }

    public function test_digital_log_api_rejects_idempotency_key_reuse_with_different_purchase_details(): void
    {
        $user = $this->apiCustomer(5000);
        $product = $this->localDigitalLogProduct(2);
        foreach (['FIRST-ITEM', 'SECOND-ITEM'] as $content) {
            LogItem::create(['log_product_id' => $product->id, 'content' => $content, 'is_sold' => false]);
        }

        $headers = [
            'Authorization' => 'Bearer api-smm-customer-key',
            'Idempotency-Key' => 'digital-key-payload-2026',
        ];

        $this->withHeaders($headers)->postJson('/api/v2/orders/digital-logs', [
            'product_id' => $product->id,
            'quantity' => 1,
        ])->assertStatus(202);

        $this->withHeaders($headers)->postJson('/api/v2/orders/digital-logs', [
            'product_id' => $product->id,
            'quantity' => 2,
        ])->assertStatus(409)
            ->assertJsonPath('error.code', 'IDEMPOTENCY_KEY_REUSED');

        $this->assertSame(1, LogOrder::where('user_id', $user->id)->count());
        $this->assertSame(1, Transaction::where('user_id', $user->id)->where('type', 'debit')->count());
    }

    public function test_digital_log_api_rakib_success_returns_credentials_and_replay_does_not_call_supplier_twice(): void
    {
        $user = $this->apiCustomer(5000);
        $product = $this->rakibDigitalLogProduct();

        Http::fake([
            'rakibsocials.com/api/v1/buy' => Http::response([
                'order_id' => 77213,
                'product' => 'Rakib Digital Log',
                'quantity' => 1,
                'charge' => '700.00',
                'keys' => ['EMAIL|PASSWORD'],
            ], 201),
        ]);

        $headers = [
            'Authorization' => 'Bearer api-smm-customer-key',
            'Idempotency-Key' => 'digital-rakib-success-2026',
        ];
        $payload = ['product_id' => $product->id, 'quantity' => 1];

        $first = $this->withHeaders($headers)->postJson('/api/v2/orders/digital-logs', $payload);
        $first->assertStatus(202)
            ->assertJsonPath('data.order.status', 'completed')
            ->assertJsonPath('data.delivered_items.0.details', 'EMAIL|PASSWORD')
            ->assertJsonMissingPath('data.order.provider_order_id');

        $this->withHeaders($headers)->postJson('/api/v2/orders/digital-logs', $payload)
            ->assertStatus(200)
            ->assertJsonPath('data.order.id', $first->json('data.order.id'))
            ->assertJsonPath('data.delivered_items.0.details', 'EMAIL|PASSWORD');

        Http::assertSentCount(1);
        $this->assertSame(1, LogOrder::where('user_id', $user->id)->count());
        $this->assertSame(1, Transaction::where('user_id', $user->id)->where('type', 'debit')->count());
        $this->assertSame(0, Transaction::where('user_id', $user->id)->where('type', 'credit')->count());
        $this->assertEquals(4000.00, (float) $user->fresh()->balance);
    }

    public function test_digital_log_api_ambiguous_rakib_result_remains_processing_without_refund(): void
    {
        $user = $this->apiCustomer(5000);
        $this->rakibDigitalLogProduct();

        Http::fake([
            'rakibsocials.com/api/v1/buy' => Http::response([
                'error' => 'gateway_timeout',
                'detail' => 'Provider outcome cannot be confirmed.',
            ], 500),
        ]);

        $this->withHeaders([
            'Authorization' => 'Bearer api-smm-customer-key',
            'Idempotency-Key' => 'digital-rakib-ambiguous-2026',
        ])->postJson('/api/v2/orders/digital-logs', [
            'product_id' => LogProduct::where('api_product_key', 'rakibsocials:123')->value('id'),
            'quantity' => 1,
        ])->assertStatus(202)
            ->assertJsonPath('data.order.status', 'processing')
            ->assertJsonPath('data.provider_outcome', 'verification_required');

        $this->assertEquals(4000.00, (float) $user->fresh()->balance);
        $this->assertSame(1, Transaction::where('user_id', $user->id)->where('type', 'debit')->count());
        $this->assertSame(0, Transaction::where('user_id', $user->id)->where('type', 'credit')->count());
    }

    public function test_digital_log_api_definitive_rakib_rejection_uses_existing_refund_once(): void
    {
        $user = $this->apiCustomer(5000);
        $product = $this->rakibDigitalLogProduct();

        Http::fake([
            'rakibsocials.com/api/v1/buy' => Http::response([
                'error' => 'insufficient_balance',
                'detail' => 'Provider balance is insufficient.',
            ], 402),
        ]);

        $this->withHeaders([
            'Authorization' => 'Bearer api-smm-customer-key',
            'Idempotency-Key' => 'digital-rakib-failure-2026',
        ])->postJson('/api/v2/orders/digital-logs', [
            'product_id' => $product->id,
            'quantity' => 1,
        ])->assertStatus(422)
            ->assertJsonPath('error.code', 'PROVIDER_REJECTED')
            ->assertJsonPath('error.details.order.status', 'failed');

        $order = LogOrder::where('user_id', $user->id)->firstOrFail();
        $this->assertEquals(5000.00, (float) $user->fresh()->balance);
        $this->assertSame(1, Transaction::where('user_id', $user->id)->where('type', 'debit')->count());
        $this->assertSame(1, Transaction::where('user_id', $user->id)->where('type', 'credit')->where('transaction_type', 'log_refund')->count());

        // A retry of the same rejected purchase replays the failed order and never refunds twice.
        $this->withHeaders([
            'Authorization' => 'Bearer api-smm-customer-key',
            'Idempotency-Key' => 'digital-rakib-failure-2026',
        ])->postJson('/api/v2/orders/digital-logs', [
            'product_id' => $product->id,
            'quantity' => 1,
        ])->assertStatus(422)
            ->assertJsonPath('error.details.order.id', $order->id);

        $this->assertSame(1, Transaction::where('user_id', $user->id)->where('type', 'credit')->where('transaction_type', 'log_refund')->count());
    }

    public function test_digital_log_api_insufficient_balance_or_missing_local_stock_creates_no_order_or_ledger_entry(): void
    {
        $poorUser = $this->apiCustomer(500);
        $product = $this->localDigitalLogProduct(1, 1500);
        $headers = [
            'Authorization' => 'Bearer api-smm-customer-key',
            'Idempotency-Key' => 'digital-insufficient-balance-2026',
        ];

        $this->withHeaders($headers)->postJson('/api/v2/orders/digital-logs', [
            'product_id' => $product->id,
            'quantity' => 1,
        ])->assertStatus(402)
            ->assertJsonPath('error.code', 'INSUFFICIENT_BALANCE');

        $this->assertSame(0, LogOrder::where('user_id', $poorUser->id)->count());
        $this->assertSame(0, Transaction::where('user_id', $poorUser->id)->count());

        $stockUser = User::factory()->create([
            'balance' => 5000,
            'is_active' => true,
            'email_verified_at' => now(),
            'api_key' => 'api-digital-stock-customer-key',
        ]);
        $this->withHeaders([
            'Authorization' => 'Bearer api-digital-stock-customer-key',
            'Idempotency-Key' => 'digital-no-local-stock-2026',
        ])->postJson('/api/v2/orders/digital-logs', [
            'product_id' => $product->id,
            'quantity' => 1,
        ])->assertStatus(409)
            ->assertJsonPath('error.code', 'INSUFFICIENT_STOCK');

        $this->assertSame(0, LogOrder::where('user_id', $stockUser->id)->count());
        $this->assertSame(0, Transaction::where('user_id', $stockUser->id)->count());
    }



    private function aiToolProduct(string $provider = 'pixelsub', float $priceUsdt = 2.0, int $maxQuantity = 2): AiToolProduct
    {
        return AiToolProduct::create([
            'provider_product_id' => $provider === 'pixelsub' ? 'pixelsub:5' : 'alaric-tool-5',
            'provider' => $provider,
            'name' => ucfirst($provider) . ' API Test Product',
            'slug' => $provider . '-api-test-product',
            'description' => 'Test product for public API purchase.',
            'price_usdt' => $priceUsdt,
            'currency' => 'USDT',
            'in_stock' => true,
            'stock' => 10,
            'max_quantity' => $maxQuantity,
            'fulfillment' => 'on_demand',
            'is_active' => true,
        ]);
    }

    private function configureAiToolPricing(string $provider = 'pixelsub'): void
    {
        Setting::set('usdt_to_ngn_rate', 1500.0);
        Setting::set('markup_ai_tools', 0.0);
        Setting::set('pixelsub_api_key', 'pixelsub-test-key');
        Setting::set('alaric_api_key', 'alaric-test-key');
    }

    public function test_ai_tool_api_purchase_uses_pixelsub_and_replay_returns_same_credentials_without_second_debit(): void
    {
        $user = $this->apiCustomer(10000);
        $this->configureAiToolPricing();
        $product = $this->aiToolProduct('pixelsub', 2.0);

        Queue::fake();
        Http::fake([
            'https://pixelsub-production-f248.up.railway.app/api/v1/orders' => Http::response([
                'success' => true,
                'data' => [
                    'id' => 'pixelsub-api-order-901',
                    'status' => 'COMPLETED',
                    'items' => [['delivered' => 'PIXELSUB-API-CREDENTIAL']],
                ],
            ], 200),
        ]);

        $headers = [
            'Authorization' => 'Bearer api-smm-customer-key',
            'Idempotency-Key' => 'ai-tool-pixelsub-order-2026',
        ];
        $payload = ['product_id' => $product->id, 'quantity' => 1];

        $first = $this->withHeaders($headers)->postJson('/api/v2/orders/ai-tools', $payload);
        $first->assertStatus(202)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.order.status', 'completed')
            ->assertJsonPath('data.order.provider', 'pixelsub')
            ->assertJsonPath('data.idempotency_replayed', false)
            ->assertJsonPath('data.delivered_items.0.credential', 'PIXELSUB-API-CREDENTIAL')
            ->assertJsonMissingPath('data.order.provider_order_id');

        $orderId = $first->json('data.order.id');
        $order = AiToolOrder::findOrFail($orderId);
        $this->assertSame(64, strlen($order->idempotency_key));
        $this->assertNotNull($order->api_request_hash);

        $this->withHeaders($headers)->postJson('/api/v2/orders/ai-tools', $payload)
            ->assertStatus(200)
            ->assertJsonPath('data.order.id', $orderId)
            ->assertJsonPath('data.idempotency_replayed', true)
            ->assertJsonPath('data.delivered_items.0.credential', 'PIXELSUB-API-CREDENTIAL');

        $this->assertSame(1, AiToolOrder::where('user_id', $user->id)->count());
        $this->assertSame(1, Transaction::where('user_id', $user->id)->where('type', 'debit')->where('transaction_type', 'ai_tools')->count());
        $this->assertSame(0, Transaction::where('user_id', $user->id)->where('type', 'credit')->count());
        $this->assertEquals(7000.00, (float) $user->fresh()->balance);

        // Later polling may complete the order; order history must then expose
        // the encrypted-at-rest credential only to the authenticated owner.
        $this->withHeader('Authorization', 'Bearer api-smm-customer-key')
            ->getJson('/api/v2/orders/ai-tools')
            ->assertOk()
            ->assertJsonPath('data.data.0.id', $orderId)
            ->assertJsonPath('data.data.0.delivered_items.0.credential', 'PIXELSUB-API-CREDENTIAL');

        $otherUser = User::factory()->create([
            'is_active' => true,
            'email_verified_at' => now(),
            'api_key' => 'another-ai-api-customer-key',
        ]);
        $this->withHeader('Authorization', 'Bearer another-ai-api-customer-key')
            ->getJson('/api/v2/orders/ai-tools')
            ->assertOk()
            ->assertJsonPath('data.data', []);

        Http::assertSentCount(1);
        Http::assertSent(function ($request) use ($order) {
            return $request->url() === 'https://pixelsub-production-f248.up.railway.app/api/v1/orders'
                && $request->hasHeader('X-API-Key', 'pixelsub-test-key')
                && $request['productId'] === 5
                && $request['quantity'] === 1
                && $request['reference'] === $order->idempotency_key;
        });
    }

    public function test_ai_tool_api_rejects_idempotency_key_reuse_with_different_payload(): void
    {
        $user = $this->apiCustomer(20000);
        $this->configureAiToolPricing();
        $product = $this->aiToolProduct('pixelsub', 2.0, 2);
        Queue::fake();

        Http::fake([
            'https://pixelsub-production-f248.up.railway.app/api/v1/orders' => Http::response([
                'success' => true,
                'data' => ['id' => 'pixelsub-api-processing', 'status' => 'PROCESSING'],
            ], 200),
        ]);

        $headers = [
            'Authorization' => 'Bearer api-smm-customer-key',
            'Idempotency-Key' => 'ai-tool-payload-conflict-2026',
        ];

        $this->withHeaders($headers)->postJson('/api/v2/orders/ai-tools', [
            'product_id' => $product->id,
            'quantity' => 1,
        ])->assertStatus(202);

        $this->withHeaders($headers)->postJson('/api/v2/orders/ai-tools', [
            'product_id' => $product->id,
            'quantity' => 2,
        ])->assertStatus(409)
            ->assertJsonPath('error.code', 'IDEMPOTENCY_KEY_REUSED');

        $this->assertSame(1, AiToolOrder::where('user_id', $user->id)->count());
        $this->assertSame(1, Transaction::where('user_id', $user->id)->where('type', 'debit')->count());
        $this->assertEquals(17000.00, (float) $user->fresh()->balance);
        Http::assertSentCount(1);
    }

    public function test_ai_tool_api_insufficient_balance_creates_no_order_or_ledger_entry(): void
    {
        $user = $this->apiCustomer(100);
        $this->configureAiToolPricing();
        $product = $this->aiToolProduct('pixelsub', 2.0);

        $this->withHeaders([
            'Authorization' => 'Bearer api-smm-customer-key',
            'Idempotency-Key' => 'ai-tool-insufficient-balance-2026',
        ])->postJson('/api/v2/orders/ai-tools', [
            'product_id' => $product->id,
            'quantity' => 1,
        ])->assertStatus(402)
            ->assertJsonPath('error.code', 'INSUFFICIENT_BALANCE');

        $this->assertSame(0, AiToolOrder::where('user_id', $user->id)->count());
        $this->assertSame(0, Transaction::where('user_id', $user->id)->count());
        $this->assertEquals(100.00, (float) $user->fresh()->balance);
    }

    public function test_ai_tool_api_confirmed_pixelsub_rejection_uses_existing_refund_once(): void
    {
        $user = $this->apiCustomer(10000);
        $this->configureAiToolPricing();
        $product = $this->aiToolProduct('pixelsub', 2.0);

        Http::fake([
            'https://pixelsub-production-f248.up.railway.app/api/v1/orders' => Http::response([
                'success' => false,
                'message' => 'Supplier stock unavailable.',
            ], 409),
        ]);

        $headers = [
            'Authorization' => 'Bearer api-smm-customer-key',
            'Idempotency-Key' => 'ai-tool-provider-rejection-2026',
        ];
        $payload = ['product_id' => $product->id, 'quantity' => 1];

        $first = $this->withHeaders($headers)->postJson('/api/v2/orders/ai-tools', $payload);
        $first->assertStatus(422)
            ->assertJsonPath('error.code', 'PROVIDER_REJECTED')
            ->assertJsonPath('error.details.order.status', 'failed');

        $order = AiToolOrder::where('user_id', $user->id)->firstOrFail();
        $this->assertEquals(10000.00, (float) $user->fresh()->balance);
        $this->assertSame(1, Transaction::where('user_id', $user->id)->where('type', 'debit')->where('transaction_type', 'ai_tools')->count());
        $this->assertSame(1, Transaction::where('user_id', $user->id)->where('type', 'credit')->where('transaction_type', 'ai_tools_refund')->count());

        $this->withHeaders($headers)->postJson('/api/v2/orders/ai-tools', $payload)
            ->assertStatus(422)
            ->assertJsonPath('error.details.order.id', $order->id);

        $this->assertSame(1, Transaction::where('user_id', $user->id)->where('type', 'credit')->where('transaction_type', 'ai_tools_refund')->count());
        Http::assertSentCount(1);
    }

    public function test_ai_tool_api_ambiguous_pixelsub_submission_stays_under_review_without_refund(): void
    {
        $user = $this->apiCustomer(10000);
        $this->configureAiToolPricing();
        $product = $this->aiToolProduct('pixelsub', 2.0);

        $providerAttempted = false;
        Http::fake([
            'https://pixelsub-production-f248.up.railway.app/api/v1/orders' => function () use (&$providerAttempted) {
                $providerAttempted = true;
                throw new \Illuminate\Http\Client\ConnectionException('Connection timed out.');
            },
        ]);

        $headers = [
            'Authorization' => 'Bearer api-smm-customer-key',
            'Idempotency-Key' => 'ai-tool-ambiguous-pixelsub-2026',
        ];
        $payload = ['product_id' => $product->id, 'quantity' => 1];

        $this->withHeaders($headers)->postJson('/api/v2/orders/ai-tools', $payload)
            ->assertStatus(202)
            ->assertJsonPath('data.order.status', 'under_review')
            ->assertJsonPath('data.provider_outcome', 'verification_required');

        $order = AiToolOrder::where('user_id', $user->id)->firstOrFail();
        $this->assertNotEmpty($order->provider_order_id);
        $this->assertEquals(7000.00, (float) $user->fresh()->balance);
        $this->assertSame(1, Transaction::where('user_id', $user->id)->where('type', 'debit')->where('transaction_type', 'ai_tools')->count());
        $this->assertSame(0, Transaction::where('user_id', $user->id)->where('type', 'credit')->count());

        $this->withHeaders($headers)->postJson('/api/v2/orders/ai-tools', $payload)
            ->assertStatus(202)
            ->assertJsonPath('data.order.id', $order->id)
            ->assertJsonPath('data.idempotency_replayed', true);

        $this->assertSame(1, AiToolOrder::where('user_id', $user->id)->count());
        $this->assertTrue($providerAttempted, 'PixelSub order submission was not attempted.');
    }

    public function test_ai_tool_api_routes_alaric_products_through_existing_provider_service(): void
    {
        $user = $this->apiCustomer(20000);
        $this->configureAiToolPricing('alaric');
        $product = $this->aiToolProduct('alaric', 2.0);

        Queue::fake();
        Http::fake([
            'https://api.alaricstore.com/api/v1/orders' => Http::response([
                'success' => true,
                'data' => ['id' => 'alaric-api-order-321', 'status' => 'PROCESSING'],
            ], 200),
        ]);

        $this->withHeaders([
            'Authorization' => 'Bearer api-smm-customer-key',
            'Idempotency-Key' => 'ai-tool-alaric-processing-2026',
        ])->postJson('/api/v2/orders/ai-tools', [
            'product_id' => $product->id,
            'quantity' => 1,
        ])->assertStatus(202)
            ->assertJsonPath('data.order.provider', 'alaric')
            ->assertJsonPath('data.order.status', 'processing')
            ->assertJsonPath('data.provider_outcome', 'processing');

        $order = AiToolOrder::where('user_id', $user->id)->firstOrFail();
        $this->assertSame('alaric-api-order-321', $order->provider_order_id);
        $this->assertEquals(17000.00, (float) $user->fresh()->balance);
        $this->assertSame(1, Transaction::where('user_id', $user->id)->where('type', 'debit')->where('transaction_type', 'ai_tools')->count());
        Queue::assertPushed(\App\Jobs\PollAiToolOrderStatus::class);
        Http::assertSentCount(1);
    }



    public function test_ai_tool_catalogue_returns_the_server_calculated_ngn_price(): void
    {
        $this->apiCustomer(5000);
        $this->configureAiToolPricing();
        $product = $this->aiToolProduct('pixelsub', 2.0);

        $this->withHeader('Authorization', 'Bearer api-smm-customer-key')
            ->getJson('/api/v2/catalog/ai-tools')
            ->assertOk()
            ->assertJsonPath('data.available', true)
            ->assertJsonPath('data.products.0.id', $product->id)
            ->assertJsonPath('data.products.0.price', '3000.00')
            ->assertJsonPath('data.products.0.currency', 'NGN');
    }


}
