<?php

namespace Tests\Feature;

use App\Http\Controllers\VtuController;
use App\Models\User;
use App\Models\VtuOrder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Tests\TestCase;

class PublicApiV2VtuTest extends TestCase
{
    use RefreshDatabase;

    private function apiCustomer(float $balance = 5000): User
    {
        $user = User::factory()->create();
        $user->balance = $balance;
        $user->is_active = true;
        $user->email_verified_at = now();
        $user->api_key = 'vtu-public-api-customer-key';
        $user->save();

        return $user;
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
            'Authorization' => 'Bearer vtu-public-api-customer-key',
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
            'Authorization' => 'Bearer vtu-public-api-customer-key',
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

        $this->withHeader('Authorization', 'Bearer vtu-public-api-customer-key')
            ->postJson('/api/v2/orders/vtu', [
                'service_type' => 'airtime',
                'network' => 1,
                'phone' => '08012345678',
                'amount' => 100,
            ])->assertStatus(422)
            ->assertJsonPath('error.code', 'IDEMPOTENCY_KEY_REQUIRED');

        $this->withHeaders([
            'Authorization' => 'Bearer vtu-public-api-customer-key',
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
            'Authorization' => 'Bearer vtu-public-api-customer-key',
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
}
