<?php

namespace Tests\Feature;

use App\Models\LogOrder;
use App\Models\LogProduct;
use App\Models\ProductPricingSetting;
use App\Models\Setting;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class RakibMarketplacePurchaseTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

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
    }

    protected function rakibProduct(int $stock = 5): LogProduct
    {
        return LogProduct::create([
            'type' => 'api',
            'api_product_id' => 123,
            'api_product_key' => 'rakibsocials:123',
            'name' => 'Rakib Test Product',
            'base_api_price' => 1000,
            'unit_price' => 1000,
            'our_price' => 0,
            'in_stock' => $stock,
            'is_active' => true,
        ]);
    }

    protected function customer(float $balance = 5000): User
    {
        return User::factory()->create([
            'balance' => $balance,
            'email_verified_at' => now(),
        ]);
    }

    public function test_rakib_success_delivers_credentials_records_provider_metadata_and_decrements_stock_once(): void
    {
        $user = $this->customer();
        $product = $this->rakibProduct();

        Http::fake([
            'rakibsocials.com/api/v1/buy' => Http::response([
                'order_id' => 77213,
                'product' => 'Rakib Test Product',
                'quantity' => 1,
                'charge' => '700.00',
                'keys' => ['LOGIN|PASSWORD'],
            ], 201),
        ]);

        $response = $this->actingAs($user)->post(route('logs.purchase'), [
            'product_id' => $product->id,
            'quantity' => 1,
        ]);

        $order = LogOrder::where('user_id', $user->id)->latest('id')->first();

        $this->assertNotNull($order);
        $response->assertRedirect(route('logs.order', $order->id));
        $this->assertSame('completed', $order->status);
        $this->assertSame('77213', $order->provider_order_id);
        $this->assertEquals(700.00, (float) $order->provider_charge);
        $this->assertSame([[
            'content' => 'LOGIN|PASSWORD',
            'details' => 'LOGIN|PASSWORD',
        ]], json_decode($order->delivered_items, true));
        $this->assertSame(4, (int) $product->fresh()->in_stock);
        $this->assertEquals(4000.00, (float) $user->fresh()->balance);
        $this->assertSame(1, Transaction::where('user_id', $user->id)->where('type', 'debit')->count());
        $this->assertSame(0, Transaction::where('user_id', $user->id)->where('type', 'credit')->count());
    }

    public function test_ambiguous_rakib_outcome_keeps_debit_and_stock_unchanged(): void
    {
        $user = $this->customer();
        $product = $this->rakibProduct();

        Http::fake([
            'rakibsocials.com/api/v1/buy' => Http::response([
                'error' => 'gateway_timeout',
                'detail' => 'Provider outcome cannot be confirmed.',
            ], 500),
        ]);

        $response = $this->actingAs($user)->from(route('logs.show', $product->id))->post(route('logs.purchase'), [
            'product_id' => $product->id,
            'quantity' => 1,
        ]);

        $order = LogOrder::where('user_id', $user->id)->latest('id')->first();

        $this->assertNotNull($order);
        $response->assertRedirect(route('logs.show', $product->id));
        $this->assertSame('processing', $order->status);
        $this->assertSame(5, (int) $product->fresh()->in_stock);
        $this->assertEquals(4000.00, (float) $user->fresh()->balance);
        $this->assertSame(1, Transaction::where('user_id', $user->id)->where('type', 'debit')->count());
        $this->assertSame(0, Transaction::where('user_id', $user->id)->where('type', 'credit')->count());
    }

    public function test_definitive_rakib_rejection_refunds_once_and_marks_order_failed(): void
    {
        $user = $this->customer();
        $product = $this->rakibProduct();

        Http::fake([
            'rakibsocials.com/api/v1/buy' => Http::response([
                'error' => 'insufficient_balance',
                'detail' => 'Provider balance is insufficient.',
            ], 402),
        ]);

        $response = $this->actingAs($user)->from(route('logs.show', $product->id))->post(route('logs.purchase'), [
            'product_id' => $product->id,
            'quantity' => 1,
        ]);

        $order = LogOrder::where('user_id', $user->id)->latest('id')->first();

        $this->assertNotNull($order);
        $response->assertRedirect(route('logs.show', $product->id));
        $this->assertSame('failed', $order->status);
        $this->assertSame(5, (int) $product->fresh()->in_stock);
        $this->assertEquals(5000.00, (float) $user->fresh()->balance);
        $this->assertSame(1, Transaction::where('user_id', $user->id)->where('type', 'debit')->count());
        $this->assertSame(1, Transaction::where('user_id', $user->id)->where('type', 'credit')->count());
        $this->assertSame('REF-LOG-' . $order->id, Transaction::where('user_id', $user->id)->where('type', 'credit')->value('reference'));
    }
}
