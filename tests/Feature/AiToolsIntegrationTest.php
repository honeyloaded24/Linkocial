<?php

namespace Tests\Feature;

use App\Jobs\PollAiToolOrderStatus;
use App\Models\AiToolCategory;
use App\Models\AiToolOrder;
use App\Models\AiToolOrderItem;
use App\Models\AiToolProduct;
use App\Models\Setting;
use App\Models\Transaction;
use App\Models\User;
use App\Services\AlaricApiService;
use App\Services\ProductPricingService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schedule;
use Tests\TestCase;

class AiToolsIntegrationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        \Illuminate\Support\Facades\Config::set('database.connections.sqlite.database', database_path('database.sqlite'));
        \Illuminate\Support\Facades\DB::purge('sqlite');

        // Clean up test records
        if (\Illuminate\Support\Facades\Schema::hasTable('ai_tool_order_items')) {
            AiToolOrderItem::truncate();
        }
        if (\Illuminate\Support\Facades\Schema::hasTable('ai_tool_orders')) {
            AiToolOrder::truncate();
        }
        if (\Illuminate\Support\Facades\Schema::hasTable('ai_tool_products')) {
            AiToolProduct::truncate();
        }
    }

    public function test_customer_can_open_product_details_by_clicking_product_title()
    {
        $user = User::factory()->create(['status' => 'active']);
        $product = AiToolProduct::create([
            'provider_product_id' => 'pixelsub:title-click-test',
            'provider' => 'pixelsub',
            'name' => 'Clickable AI Product',
            'slug' => 'clickable-ai-product',
            'description' => 'Full product details for customers to review before purchase.',
            'price_usdt' => 2.00,
            'currency' => 'USD',
            'in_stock' => true,
            'is_active' => true,
            'fulfillment' => 'on_demand',
        ]);

        $response = $this->actingAs($user)->get(route('ai-tools.index'));

        $response->assertOk();
        $response->assertSee(route('ai-tools.show', $product->id), false);
        $response->assertSee('Clickable AI Product');
        
        $details = $this->actingAs($user)->get(route('ai-tools.show', $product->id));
        $details->assertOk();
        $details->assertSee('Full product details for customers to review before purchase.');
        $details->assertSee('Confirm Purchase');
    }

    public function test_admin_can_manage_alaric_product_description_and_customer_can_see_it()
    {
        $admin = User::factory()->create(['role' => 'admin', 'is_admin' => true]);
        $customer = User::factory()->create(['status' => 'active']);
        $product = AiToolProduct::create([
            'provider_product_id' => 'alaric-description-admin-test',
            'provider' => 'alaric',
            'name' => 'Alaric Product Without Provider Description',
            'slug' => 'alaric-product-description-admin-test',
            'price_usdt' => 3.00,
            'currency' => 'USDT',
            'in_stock' => true,
            'is_active' => true,
            'fulfillment' => 'on_demand',
        ]);

        $description = 'A clear customer-facing explanation managed by the Linkocial admin.';
        $response = $this->withHeader('Accept', 'application/json')->actingAs($admin)->patch(route('hq.ai-tools.products.update', $product->id), [
            'description' => $description,
        ]);

        $response->assertJson(['success' => true]);
        $this->assertSame($description, $product->fresh()->description);

        $details = $this->actingAs($customer)->get(route('ai-tools.show', $product->id));
        $details->assertOk();
        $details->assertSee($description);
    }

    public function test_alaric_catalogue_sync_preserves_admin_managed_product_description()
    {
        $description = 'Admin-authored Alaric product details that must survive sync.';
        AiToolProduct::create([
            'provider_product_id' => 'alaric-preserve-description',
            'provider' => 'alaric',
            'name' => 'Alaric Description Preservation',
            'slug' => 'alaric-description-preservation',
            'description' => $description,
            'price_usdt' => 3.00,
            'currency' => 'USDT',
            'in_stock' => true,
            'is_active' => true,
            'fulfillment' => 'on_demand',
        ]);

        Setting::set('alaric_api_key', 'alaric-description-sync-key');
        Setting::set('pixelsub_api_key', 'pixelsub-description-sync-key');
        Http::fake([
            'https://api.alaricstore.com/api/v1/products*' => Http::response([
                'success' => true,
                'data' => [[
                    'id' => 'alaric-preserve-description',
                    'name' => 'Alaric Description Preservation',
                    'price' => 3.25,
                    'currency' => 'USDT',
                    'in_stock' => true,
                    'stock' => 10,
                    'max_quantity' => 5,
                    // Even if an undocumented field appears, admin content remains authoritative.
                    'description' => 'Provider text must not replace admin text.',
                ]],
            ], 200),
            'https://pixelsub-production-f248.up.railway.app/api/v1/products' => Http::response([
                'success' => true,
                'data' => [],
            ], 200),
            'https://pixelsub-production-f248.up.railway.app/api/v1/stock' => Http::response([], 200),
        ]);

        $exitCode = Artisan::call('ai-tools:sync-products', ['--force' => true]);
        $this->assertSame(0, $exitCode);
        $this->assertSame($description, AiToolProduct::where('provider_product_id', 'alaric-preserve-description')->value('description'));
    }

    public function test_product_sync_command_imports_products_from_both_alaric_and_pixelsub()
    {
        AiToolProduct::create([
            'provider_product_id' => 'alaric-101',
            'provider' => 'alaric',
            'name' => 'Previously Disabled Alaric Product',
            'slug' => 'previously-disabled-alaric-product',
            'price_usdt' => 3.00,
            'currency' => 'USDT',
            'in_stock' => false,
            'is_active' => false,
        ]);

        Setting::set('alaric_api_key', 'alaric-sync-test-key');
        Setting::set('pixelsub_api_key', 'pixelsub-sync-key');
        Http::fake([
            'https://api.alaricstore.com/api/v1/products*' => Http::response([
                'success' => true,
                'data' => [[
                    'id' => 'alaric-101',
                    'name' => 'Alaric AI Tool',
                    'price' => 3.00,
                    'currency' => 'USDT',
                    'in_stock' => true,
                    'stock' => 8,
                    'max_quantity' => 5,
                ]],
            ], 200),
            'https://pixelsub-production-f248.up.railway.app/api/v1/products' => Http::response([
                'success' => true,
                'data' => [['id' => 101, 'name' => 'PixelSub AI Tool', 'price' => 2.50, 'stock' => 10, 'inStock' => true]],
            ], 200),
            'https://pixelsub-production-f248.up.railway.app/api/v1/stock' => Http::response(['101' => 10], 200),
        ]);

        $exitCode = Artisan::call('ai-tools:sync-products', ['--force' => true]);
        $this->assertSame(0, $exitCode);

        $this->assertDatabaseHas('ai_tool_products', [
            'provider_product_id' => 'alaric-101',
            'provider' => 'alaric',
            'name' => 'Alaric AI Tool',
            'is_active' => 1,
            'in_stock' => 1,
        ]);
        $this->assertDatabaseHas('ai_tool_products', [
            'provider_product_id' => 'pixelsub:101',
            'provider' => 'pixelsub',
            'name' => 'PixelSub AI Tool',
            'is_active' => 1,
        ]);
        Http::assertSent(fn ($request) => str_contains($request->url(), 'alaricstore.com'));
    }

    public function test_customer_purchase_flow_with_idempotency_and_wallet_deduction()
    {
        Queue::fake();

        $user = User::factory()->create([
            'balance' => 20000.00,
            'status' => 'active',
        ]);

        Setting::set('pixelsub_api_key', 'pixelsub-test-key');
        Setting::set('usdt_to_ngn_rate', 1500.0);
        Setting::set('markup_ai_tools', 20.0); // 20% markup

        $product = AiToolProduct::create([
            'provider_product_id' => 'pixelsub:claude-pro-1',
            'provider' => 'pixelsub',
            'name' => 'Claude Pro Shared Account',
            'slug' => 'claude-pro-shared',
            'price_usdt' => 3.00,
            'currency' => 'USDT',
            'in_stock' => true,
            'is_active' => true,
            'fulfillment' => 'on_demand',
            'max_quantity' => 2,
        ]);

        // Mock purchase response from PixelSub API: PROCESSING
        Http::fake([
            'https://pixelsub-production-f248.up.railway.app/api/v1/orders' => Http::response([
                'success' => true,
                'data' => [
                    'id' => 'pixelsub-ord-999',
                    'status' => 'PROCESSING',
                ]
            ], 200),
        ]);

        $response = $this->actingAs($user)->post('/ai-tools/purchase', [
            'product_id' => $product->id,
            'quantity' => 1,
        ]);

        $response->assertRedirect();

        // 3.00 USDT * 1500 = 4,500 NGN; + 20% markup = 5,400 NGN
        $expectedPriceNgn = 5400.00;

        $user->refresh();
        $this->assertEquals(20000.00 - $expectedPriceNgn, (float) $user->balance);

        $order = AiToolOrder::where('user_id', $user->id)->first();
        $this->assertNotNull($order);
        $this->assertNotEmpty($order->idempotency_key);
        $this->assertEquals('pixelsub-ord-999', $order->provider_order_id);
        $this->assertEquals(AiToolOrder::STATUS_PROCESSING, $order->status);

        // Assert transaction was recorded
        $this->assertDatabaseHas('transactions', [
            'user_id' => $user->id,
            'amount' => $expectedPriceNgn,
            'type' => 'debit',
            'transaction_type' => 'ai_tools',
        ]);

        // Assert polling job was dispatched
        Queue::assertPushed(PollAiToolOrderStatus::class);
    }

    public function test_insufficient_balance_prevents_purchase()
    {
        $user = User::factory()->create([
            'balance' => 100.00,
            'status' => 'active',
        ]);

        $product = AiToolProduct::create([
            'provider_product_id' => 'chatgpt-test-cheap',
            'name' => 'ChatGPT Team',
            'slug' => 'chatgpt-team',
            'price_usdt' => 10.00,
            'currency' => 'USDT',
            'in_stock' => true,
            'is_active' => true,
            'fulfillment' => 'on_demand',
            'max_quantity' => 1,
        ]);

        $response = $this->actingAs($user)->post('/ai-tools/purchase', [
            'product_id' => $product->id,
            'quantity' => 1,
        ]);

        $response->assertSessionHas('error');
        $this->assertEquals(100.00, (float) $user->fresh()->balance);
        $this->assertDatabaseMissing('ai_tool_orders', [
            'user_id' => $user->id,
            'ai_tool_product_id' => $product->id,
        ]);
    }

    public function test_polling_job_completes_and_encrypts_delivered_credentials()
    {
        $user = User::factory()->create(['balance' => 1000]);

        $product = AiToolProduct::create([
            'provider_product_id' => 'tool-poll-test',
            'name' => 'RunwayML 1 Month',
            'slug' => 'runwayml-1-month',
            'price_usdt' => 5.00,
            'currency' => 'USDT',
            'in_stock' => true,
            'is_active' => true,
            'fulfillment' => 'stock',
            'stock' => 5,
        ]);

        $order = AiToolOrder::create([
            'user_id' => $user->id,
            'ai_tool_product_id' => $product->id,
            'provider_product_id' => $product->provider_product_id,
            'product_name' => $product->name,
            'idempotency_key' => 'idemp-uuid-12345',
            'provider' => 'alaric',
            'provider_order_id' => 'alaric-poll-555',
            'status' => AiToolOrder::STATUS_PROCESSING,
            'quantity' => 1,
            'unit_price_usdt' => 5.00,
            'total_price_usdt' => 5.00,
            'exchange_rate' => 1500.00,
            'unit_price_ngn' => 9000.00,
            'total_paid_ngn' => 9000.00,
            'provider_cost_ngn' => 7500.00,
            'profit_ngn' => 1500.00,
        ]);

        Setting::set('alaric_api_key', 'legacy-poll-test-key');

        Http::fake([
            'https://api.alaricstore.com/api/v1/orders/alaric-poll-555' => Http::response([
                'success' => true,
                'data' => [
                    'id' => 'alaric-poll-555',
                    'status' => 'COMPLETED',
                    'items' => [
                        [
                            'code' => 'runway-secret-key-xyz-123',
                            'details' => 'login: test@linkocial.com | pass: SecretPass!123',
                        ]
                    ]
                ]
            ], 200),
        ]);

        $service = app(AlaricApiService::class);
        $job = new PollAiToolOrderStatus($order);
        $job->handle($service);

        $order->refresh();
        $this->assertEquals(AiToolOrder::STATUS_COMPLETED, $order->status);
        $this->assertNotNull($order->completed_at);

        $item = AiToolOrderItem::where('ai_tool_order_id', $order->id)->first();
        $this->assertNotNull($item);
        // Ensure decrypted property matches original secret
        $this->assertEquals('runway-secret-key-xyz-123 | login: test@linkocial.com | pass: SecretPass!123', $item->code);

        // Ensure raw database column is encrypted, not plaintext
        $rawItem = DB::table('ai_tool_order_items')->where('id', $item->id)->first();
        $this->assertNotEquals('runway-secret-key-xyz-123', $rawItem->code);
    }

    public function test_admin_settings_update()
    {
        $admin = User::factory()->create([
            'role' => 'admin',
            'is_admin' => true,
        ]);

        $response = $this->actingAs($admin)->post('/hq/ai-tools/settings', [
            'alaric_api_key' => 'new_secret_key_999',
            'pixelsub_api_key' => 'pixelsub_secret_key_123',
            'usdt_to_ngn_rate' => 1550.00,
            'markup_ai_tools' => 25.00,
        ]);

        $response->assertRedirect();
        $this->assertEquals('new_secret_key_999', Setting::get('alaric_api_key'));
        $this->assertEquals('pixelsub_secret_key_123', Setting::get('pixelsub_api_key'));
        $this->assertEquals(1550.00, (float) Setting::get('usdt_to_ngn_rate'));
        $this->assertEquals(25.00, (float) Setting::get('markup_ai_tools'));
    }

    public function test_repeated_fulfillment_does_not_replace_existing_delivered_credentials()
    {
        $user = User::factory()->create(['balance' => 1000]);

        $order = AiToolOrder::create([
            'user_id'             => $user->id,
            'provider_product_id'  => 'tool-duplicate-fulfillment-guard',
            'product_name'         => 'Duplicate Fulfillment Guard Test',
            'idempotency_key'      => 'idemp-duplicate-fulfillment-guard',
            'status'                => AiToolOrder::STATUS_COMPLETED,
            'quantity'              => 1,
            'unit_price_usdt'       => 5.00,
            'total_price_usdt'      => 5.00,
            'exchange_rate'         => 1500.00,
            'unit_price_ngn'        => 9000.00,
            'total_paid_ngn'        => 9000.00,
            'provider_cost_ngn'     => 7500.00,
            'profit_ngn'            => 1500.00,
            'completed_at'          => now(),
        ]);

        $order->fulfillWithCredentials('ORIGINAL-DELIVERED-CREDENTIAL');
        $result = $order->fulfillWithCredentials('DUPLICATE-POLL-CREDENTIAL');

        $this->assertTrue($result);
        $this->assertSame(AiToolOrder::STATUS_COMPLETED, $order->fresh()->status);
        $this->assertSame('ORIGINAL-DELIVERED-CREDENTIAL', $order->items()->first()->code);
        $this->assertSame(1, $order->items()->count());
    }

    public function test_refunded_ai_tool_order_cannot_be_fulfilled_after_refund()
    {
        $user = User::factory()->create(['balance' => 1000]);

        $order = AiToolOrder::create([
            'user_id'             => $user->id,
            'provider_product_id'  => 'tool-refund-fulfillment-guard',
            'product_name'         => 'Refund Guard Test',
            'idempotency_key'      => 'idemp-refund-fulfillment-guard',
            'status'                => AiToolOrder::STATUS_REFUNDED,
            'quantity'              => 1,
            'unit_price_usdt'       => 5.00,
            'total_price_usdt'      => 5.00,
            'exchange_rate'         => 1500.00,
            'unit_price_ngn'        => 9000.00,
            'total_paid_ngn'        => 9000.00,
            'provider_cost_ngn'     => 7500.00,
            'profit_ngn'            => 1500.00,
            'refunded_at'           => now(),
        ]);

        $result = $order->fulfillWithCredentials('SHOULD-NOT-BE-DELIVERED');

        $this->assertFalse($result);
        $this->assertSame(AiToolOrder::STATUS_REFUNDED, $order->fresh()->status);
        $this->assertDatabaseMissing('ai_tool_order_items', [
            'ai_tool_order_id' => $order->id,
        ]);
    }

    public function test_admin_can_manually_fulfill_ai_tool_order()
    {
        $admin = User::factory()->create(['role' => 'admin', 'is_admin' => true]);
        $user = User::factory()->create(['balance' => 5000]);

        $order = AiToolOrder::create([
            'user_id'             => $user->id,
            'provider_product_id' => 'tool-manual-fulfill',
            'product_name'        => 'ChatGPT Plus Account',
            'idempotency_key'     => 'idemp-manual-1',
            'status'              => AiToolOrder::STATUS_PROCESSING,
            'quantity'            => 2,
            'unit_price_usdt'     => 10.00,
            'total_price_usdt'    => 20.00,
            'exchange_rate'       => 1500.00,
            'unit_price_ngn'      => 18000.00,
            'total_paid_ngn'      => 36000.00,
            'provider_cost_ngn'   => 30000.00,
            'profit_ngn'          => 6000.00,
        ]);

        $credentials = "user1@openai.com:Secret123\nuser2@openai.com:Secret456";

        $response = $this->actingAs($admin)->post("/hq/ai-tools/orders/{$order->id}/fulfill", [
            'credentials'  => $credentials,
            'instructions' => 'Log in directly at chat.openai.com',
        ]);

        $response->assertRedirect();
        $order->refresh();

        $this->assertEquals(AiToolOrder::STATUS_COMPLETED, $order->status);
        $this->assertNotNull($order->completed_at);
        $this->assertEquals(2, $order->items()->count());

        $firstItem = $order->items()->where('item_index', 0)->first();
        $this->assertEquals('user1@openai.com:Secret123', $firstItem->code);

        $secondItem = $order->items()->where('item_index', 1)->first();
        $this->assertEquals('user2@openai.com:Secret456', $secondItem->code);
    }

    public function test_admin_can_refund_ai_tool_order()
    {
        $admin = User::factory()->create(['role' => 'admin', 'is_admin' => true]);
        $user = User::factory()->create(['balance' => 1000]);

        $order = AiToolOrder::create([
            'user_id'             => $user->id,
            'provider_product_id' => 'tool-manual-refund',
            'product_name'        => 'Claude Pro 1 Month',
            'idempotency_key'     => 'idemp-manual-2',
            'status'              => AiToolOrder::STATUS_UNDER_REVIEW,
            'quantity'            => 1,
            'unit_price_usdt'     => 15.00,
            'total_price_usdt'    => 15.00,
            'exchange_rate'       => 1500.00,
            'unit_price_ngn'      => 25000.00,
            'total_paid_ngn'      => 25000.00,
            'provider_cost_ngn'   => 22500.00,
            'profit_ngn'          => 2500.00,
        ]);

        $response = $this->actingAs($admin)->post("/hq/ai-tools/orders/{$order->id}/refund", [
            'reason' => 'Out of stock at supplier',
        ]);

        $response->assertRedirect();
        $order->refresh();

        $this->assertEquals(AiToolOrder::STATUS_REFUNDED, $order->status);
        $this->assertNotNull($order->refunded_at);
        $this->assertEquals(26000.00, (float) $user->fresh()->balance);
    }

    public function test_failed_ai_tool_order_with_existing_refund_ledger_cannot_be_refunded_twice()
    {
        $admin = User::factory()->create(['role' => 'admin', 'is_admin' => true]);
        $user = User::factory()->create(['balance' => 26000]);

        $order = AiToolOrder::create([
            'user_id' => $user->id,
            'provider_product_id' => 'tool-duplicate-refund',
            'product_name' => 'Duplicate Refund Guard',
            'idempotency_key' => 'idemp-duplicate-refund',
            'status' => AiToolOrder::STATUS_FAILED,
            'quantity' => 1,
            'unit_price_usdt' => 15.00,
            'total_price_usdt' => 15.00,
            'exchange_rate' => 1500.00,
            'unit_price_ngn' => 25000.00,
            'total_paid_ngn' => 25000.00,
            'provider_cost_ngn' => 22500.00,
            'profit_ngn' => 2500.00,
        ]);

        // Isolate this deterministic order ID from stale rows in the shared test database.
        Transaction::where('reference', 'REF-AITOOLS-' . $order->id)->delete();

        // Simulate the automatic refund already recorded by a hard provider rejection.
        Transaction::add(
            $user->id,
            25000.00,
            'credit',
            'ai_tools_refund',
            'Refund — failed AI TOOLS order',
            'REF-AITOOLS-' . $order->id
        );

        $balanceBefore = (float) $user->fresh()->balance;
        $result = $order->refundCustomer('Duplicate refund attempt');

        $this->assertFalse($result);
        $this->assertEquals($balanceBefore, (float) $user->fresh()->balance);
        $this->assertSame(1, Transaction::where('reference', 'REF-AITOOLS-' . $order->id)
            ->where('transaction_type', 'ai_tools_refund')
            ->where('type', 'credit')
            ->count());
        $this->assertSame(AiToolOrder::STATUS_FAILED, $order->fresh()->status);
    }

    public function test_get_on_fulfill_refund_sync_redirects_cleanly_without_500()
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $user  = User::factory()->create(['balance' => 1000]);

        $order = AiToolOrder::create([
            'user_id'             => $user->id,
            'provider_product_id' => 'tool-test-redirects',
            'product_name'        => 'ChatGPT Plus',
            'idempotency_key'     => 'idemp-redirect-1',
            'status'              => AiToolOrder::STATUS_PROCESSING,
            'quantity'            => 1,
            'unit_price_usdt'     => 20.00,
            'total_price_usdt'    => 20.00,
            'exchange_rate'       => 1500.00,
            'unit_price_ngn'      => 33000.00,
            'total_paid_ngn'      => 33000.00,
            'provider_cost_ngn'   => 30000.00,
            'profit_ngn'          => 3000.00,
        ]);

        // GET /fulfill redirects to order details without 500
        $responseFulfill = $this->actingAs($admin)->get("/hq/ai-tools/orders/{$order->id}/fulfill");
        $responseFulfill->assertRedirect(route('hq.ai-tools.orders.show', $order->id));

        // GET /refund redirects to order details without 500
        $responseRefund = $this->actingAs($admin)->get("/hq/ai-tools/orders/{$order->id}/refund");
        $responseRefund->assertRedirect(route('hq.ai-tools.orders.show', $order->id));

        // GET /sync redirects to order details without 500
        $responseSync = $this->actingAs($admin)->get("/hq/ai-tools/orders/{$order->id}/sync");
        $responseSync->assertRedirect(route('hq.ai-tools.orders.show', $order->id));
    }

    public function test_ai_tool_order_item_handles_invalid_mac_or_raw_strings_gracefully()
    {
        $user = User::factory()->create(['balance' => 1000]);

        $order = AiToolOrder::create([
            'user_id'             => $user->id,
            'provider_product_id' => 'tool-corrupt-mac',
            'product_name'        => 'Claude Pro',
            'idempotency_key'     => 'idemp-corrupt-1',
            'status'              => AiToolOrder::STATUS_COMPLETED,
            'quantity'            => 1,
            'unit_price_usdt'     => 15.00,
            'total_price_usdt'    => 15.00,
            'exchange_rate'       => 1500.00,
            'unit_price_ngn'      => 25000.00,
            'total_paid_ngn'      => 25000.00,
            'provider_cost_ngn'   => 22500.00,
            'profit_ngn'          => 2500.00,
        ]);

        // Directly insert raw / invalid MAC ciphertext into the database table
        \Illuminate\Support\Facades\DB::table('ai_tool_order_items')->insert([
            'ai_tool_order_id' => $order->id,
            'item_index'       => 0,
            'code'             => 'invalid-base64-mac-payload-string',
            'details'          => 'invalid-json-or-mac',
            'created_at'       => now(),
            'updated_at'       => now(),
        ]);

        $item = \App\Models\AiToolOrderItem::where('ai_tool_order_id', $order->id)->first();
        $this->assertNotNull($item);

        // Accessing code & details must not throw DecryptException or 500
        $this->assertEquals('invalid-base64-mac-payload-string', $item->code);
        $this->assertEquals('invalid-json-or-mac', $item->details);

        // Rendering order detail view with this item must not throw DecryptException
        $admin = User::factory()->create(['role' => 'admin']);
        $response = $this->actingAs($admin)->get("/hq/ai-tools/orders/{$order->id}");
        $response->assertOk();
    }


    public function test_stale_order_recovery_command_automatically_delivers_completed_order()
    {
        $user = User::factory()->create(['balance' => 1000]);
        $order = AiToolOrder::create([
            'user_id' => $user->id,
            'provider_product_id' => 'tool-recovery-test',
            'product_name' => 'Recovery Test Tool',
            'idempotency_key' => 'idemp-recovery-test',
            'provider_order_id' => 'alaric-recovery-123',
            'status' => AiToolOrder::STATUS_PROCESSING,
            'quantity' => 1,
            'unit_price_usdt' => 5,
            'total_price_usdt' => 5,
            'exchange_rate' => 1500,
            'unit_price_ngn' => 9000,
            'total_paid_ngn' => 9000,
            'provider_cost_ngn' => 7500,
            'profit_ngn' => 1500,
            'last_polled_at' => null,
        ]);

        Setting::set('alaric_api_key', 'test_key_123');
        Http::fake([
            'https://api.alaricstore.com/api/v1/orders/alaric-recovery-123' => Http::response([
                'success' => true,
                'data' => [
                    'id' => 'alaric-recovery-123',
                    'status' => 'COMPLETED',
                    'items' => [['code' => 'recovered-secret-credential']],
                ],
            ], 200),
        ]);

        $exitCode = Artisan::call('ai-tools:poll-stale-orders');
        $this->assertSame(0, $exitCode);
        $order->refresh();

        $this->assertSame(AiToolOrder::STATUS_COMPLETED, $order->status);
        $this->assertNotNull($order->completed_at);
        $this->assertNotNull($order->last_polled_at);
        $this->assertSame('recovered-secret-credential', $order->items()->first()->code);
        Http::assertSent(fn ($request) => str_contains($request->url(), 'alaric-recovery-123'));

        // Verify the recovery command is registered and scheduled every minute.
        $this->assertArrayHasKey('ai-tools:poll-stale-orders', Artisan::all());
        $this->assertTrue(collect(Schedule::events())->contains(function ($event) {
            return str_contains($event->command, 'ai-tools:poll-stale-orders')
                && $event->expression === '* * * * *';
        }));
    }

    public function test_pixelsub_products_sync_into_existing_ai_tools_catalogue_in_usd()
    {
        Setting::set('pixelsub_api_key', 'pixelsub-sync-key');
        Http::fake([
            'https://pixelsub-production-f248.up.railway.app/api/v1/products' => Http::response([
                'products' => [
                    ['id' => 5, 'name' => 'PixelSub In Stock Product', 'price' => 2.50, 'stock' => 15, 'inStock' => true],
                    ['id' => 8, 'name' => 'PixelSub Unlimited Product', 'price' => 4.00, 'stock' => null, 'inStock' => true],
                ],
            ], 200),
            'https://pixelsub-production-f248.up.railway.app/api/v1/stock' => Http::response(['5' => 0, '8' => null], 200),
        ]);

        $exitCode = Artisan::call('ai-tools:sync-products', ['--force' => true]);
        $this->assertSame(0, $exitCode);

        $this->assertDatabaseHas('ai_tool_products', [
            'provider_product_id' => 'pixelsub:5',
            'provider' => 'pixelsub',
            'name' => 'PixelSub In Stock Product',
            'currency' => 'USD',
            'in_stock' => 0,
        ]);
        $this->assertDatabaseHas('ai_tool_products', [
            'provider_product_id' => 'pixelsub:8',
            'provider' => 'pixelsub',
            'name' => 'PixelSub Unlimited Product',
            'currency' => 'USD',
            'in_stock' => 1,
        ]);

        Http::assertSent(fn ($request) => $request->url() === 'https://pixelsub-production-f248.up.railway.app/api/v1/products'
            && $request->hasHeader('X-API-Key', 'pixelsub-sync-key'));
    }

    public function test_pixelsub_purchase_uses_unified_wallet_and_delivers_credentials()
    {
        Queue::fake();
        Transaction::where('reference', 'like', 'DEBIT-AITOOLS-%')->delete();

        $user = User::factory()->create(['balance' => 10000.00, 'status' => 'active']);
        Setting::set('pixelsub_api_key', 'pixelsub-test-key');
        Setting::set('usdt_to_ngn_rate', 1500.0);
        Setting::set('markup_ai_tools', 0.0);

        $product = AiToolProduct::create([
            'provider_product_id' => 'pixelsub:5',
            'provider' => 'pixelsub',
            'name' => 'Test Digital Product',
            'slug' => 'pixelsub-test-product',
            'price_usdt' => 2.00,
            'currency' => 'USD',
            'in_stock' => true,
            'is_active' => true,
            'fulfillment' => 'on_demand',
            'max_quantity' => 2,
        ]);

        Http::fake([
            'https://pixelsub-production-f248.up.railway.app/api/v1/orders' => Http::response([
                'success' => true,
                'data' => [
                    'id' => 'pixelsub-order-123',
                    'status' => 'COMPLETED',
                    'items' => [['delivered' => 'TEST-CREDENTIAL-123']],
                ],
            ], 200),
        ]);

        $response = $this->actingAs($user)->post('/ai-tools/purchase', [
            'product_id' => $product->id,
            'quantity' => 1,
        ]);

        $order = AiToolOrder::where('user_id', $user->id)->first();
        $this->assertNotNull($order, 'PixelSub purchase did not create an order. Session error: ' . session('error', 'none'));
        $response->assertRedirect(route('ai-tools.order.detail', $order->id));
        $this->assertEquals('pixelsub', $order->provider);
        $this->assertEquals('pixelsub-order-123', $order->provider_order_id);
        $this->assertEquals(AiToolOrder::STATUS_COMPLETED, $order->status);
        $this->assertEquals(7000.00, (float) $user->fresh()->balance);
        $this->assertDatabaseHas('ai_tool_order_items', ['ai_tool_order_id' => $order->id]);

        Http::assertSent(function ($request) use ($order) {
            return $request->url() === 'https://pixelsub-production-f248.up.railway.app/api/v1/orders'
                && $request->hasHeader('X-API-Key', 'pixelsub-test-key')
                && $request['productId'] === 5
                && $request['quantity'] === 1
                && $request['reference'] === $order->idempotency_key;
        });
    }

    public function test_single_quantity_provider_credential_fragments_are_delivered_in_one_field()
    {
        $user = User::factory()->create(['balance' => 1000]);
        $order = AiToolOrder::create([
            'user_id' => $user->id,
            'provider_product_id' => 'alaric-single-fragment-test',
            'product_name' => 'Amazon Prime Video - 1 Month',
            'idempotency_key' => 'idemp-single-fragment-test',
            'status' => AiToolOrder::STATUS_PROCESSING,
            'quantity' => 1,
            'unit_price_usdt' => 1,
            'total_price_usdt' => 1,
            'exchange_rate' => 1500,
            'unit_price_ngn' => 1500,
            'total_paid_ngn' => 1500,
            'provider_cost_ngn' => 1000,
            'profit_ngn' => 500,
        ]);

        $order->parseAndDeliverFromProviderResponse([
            'status' => 'COMPLETED',
            'items' => ['Email: test@example.com', 'Password: secret123'],
        ]);

        $this->assertSame(AiToolOrder::STATUS_COMPLETED, $order->fresh()->status);
        $this->assertSame(1, $order->items()->count());
        $this->assertSame(
            'Email: test@example.com | Password: secret123',
            $order->items()->first()->code
        );
    }

    public function test_single_quantity_alaric_code_and_details_are_combined_into_one_credential()
    {
        $user = User::factory()->create(['balance' => 1000]);
        $order = AiToolOrder::create([
            'user_id' => $user->id,
            'provider_product_id' => 'alaric-code-details-test',
            'product_name' => 'Credential Details Test',
            'idempotency_key' => 'idemp-code-details-test',
            'status' => AiToolOrder::STATUS_PROCESSING,
            'quantity' => 1,
            'unit_price_usdt' => 1,
            'total_price_usdt' => 1,
            'exchange_rate' => 1500,
            'unit_price_ngn' => 1500,
            'total_paid_ngn' => 1500,
            'provider_cost_ngn' => 1000,
            'profit_ngn' => 500,
        ]);

        $order->fulfillWithCredentials([[
            'code' => 'Account',
            'details' => 'Email: test@example.com | Password: secret123',
        ]]);

        $this->assertSame(1, $order->items()->count());
        $this->assertSame(
            'Account | Email: test@example.com | Password: secret123',
            $order->items()->first()->code
        );
        $this->assertNull($order->items()->first()->details);
    }

    public function test_order_summary_uses_saved_product_name_if_catalogue_product_is_missing()
    {
        $user = User::factory()->create(['balance' => 1000]);
        $order = AiToolOrder::create([
            'user_id' => $user->id,
            'ai_tool_product_id' => null,
            'provider_product_id' => 'deleted-product-test',
            'product_name' => 'Amazon Prime Video - 1 Month',
            'idempotency_key' => 'idemp-deleted-product-test',
            'status' => AiToolOrder::STATUS_COMPLETED,
            'quantity' => 1,
            'unit_price_usdt' => 1,
            'total_price_usdt' => 1,
            'exchange_rate' => 1500,
            'unit_price_ngn' => 1500,
            'total_paid_ngn' => 1000,
            'provider_cost_ngn' => 750,
            'profit_ngn' => 250,
            'completed_at' => now(),
        ]);

        $response = $this->actingAs($user)->get(route('ai-tools.order.detail', $order->id));
        $response->assertOk();
        $response->assertSee('Amazon Prime Video - 1 Month');
    }

    public function test_legacy_single_quantity_split_credentials_render_as_one_high_contrast_copyable_field()
    {
        $user = User::factory()->create(['balance' => 1000]);
        $order = AiToolOrder::create([
            'user_id' => $user->id,
            'provider_product_id' => 'legacy-split-credential-test',
            'product_name' => 'Legacy Credential Test',
            'idempotency_key' => 'idemp-legacy-split-credential-test',
            'status' => AiToolOrder::STATUS_COMPLETED,
            'quantity' => 1,
            'unit_price_usdt' => 1,
            'total_price_usdt' => 1,
            'exchange_rate' => 1500,
            'unit_price_ngn' => 1500,
            'total_paid_ngn' => 1500,
            'provider_cost_ngn' => 1000,
            'profit_ngn' => 500,
            'completed_at' => now(),
        ]);

        AiToolOrderItem::create([
            'ai_tool_order_id' => $order->id,
            'item_index' => 0,
            'code' => 'Email: test@example.com',
        ]);
        AiToolOrderItem::create([
            'ai_tool_order_id' => $order->id,
            'item_index' => 1,
            'code' => 'Password: secret123',
        ]);

        $response = $this->actingAs($user)->get(route('ai-tools.order.detail', $order->id));
        $response->assertOk();
        $response->assertSee('Email: test@example.com | Password: secret123');
        $response->assertDontSee('Item 1');
        $response->assertDontSee('Item 2');
        $response->assertSee('#111827');
        $response->assertSee('#f9fafb');
    }

    public function test_single_quantity_multiline_credential_string_stays_in_one_delivery_field()
    {
        $user = User::factory()->create(['balance' => 1000]);
        $order = AiToolOrder::create([
            'user_id' => $user->id,
            'provider_product_id' => 'alaric-multiline-test',
            'product_name' => 'Multiline Credential Test',
            'idempotency_key' => 'idemp-multiline-test',
            'status' => AiToolOrder::STATUS_PROCESSING,
            'quantity' => 1,
            'unit_price_usdt' => 1,
            'total_price_usdt' => 1,
            'exchange_rate' => 1500,
            'unit_price_ngn' => 1500,
            'total_paid_ngn' => 1500,
            'provider_cost_ngn' => 1000,
            'profit_ngn' => 500,
        ]);

        $order->fulfillWithCredentials("Email: test@example.com\nPassword: secret123");

        $this->assertSame(1, $order->items()->count());
        $this->assertSame(
            "Email: test@example.com\nPassword: secret123",
            $order->items()->first()->code
        );
    }

}
