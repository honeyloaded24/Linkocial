<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AiToolOrder;
use App\Models\AiToolProduct;
use App\Models\LogCategory;
use App\Models\LogOrder;
use App\Models\LogProduct;
use App\Models\Order;
use App\Models\Service;
use App\Models\Transaction;
use App\Models\VirtualNumberOrder;
use App\Models\VtuOrder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;

class PublicApiV2Controller extends Controller
{
    private function user(Request $request)
    {
        return $request->attributes->get('public_api_user');
    }

    private function ok(mixed $data, int $status = 200): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $data], $status)
            ->header('Cache-Control', 'no-store');
    }

    private function pageSize(Request $request): int
    {
        return max(1, min(100, (int) $request->query('per_page', 20)));
    }

    public function index(): JsonResponse
    {
        return $this->ok([
            'name' => 'Linkocial Public API',
            'version' => '2.0',
            'currency' => 'NGN',
            'documentation' => 'https://github.com/honeyloaded24/Linkocial/blob/main/docs/public-api-v2.md',
            'authentication' => 'Bearer API key',
            'available_resources' => [
                'account', 'wallet', 'wallet.transactions',
                'catalog.smm', 'catalog.virtual-numbers', 'catalog.airtime',
                'catalog.data', 'catalog.electricity', 'catalog.cable',
                'catalog.digital-logs', 'catalog.ai-tools',
                'orders.smm', 'orders.virtual-numbers', 'orders.vtu',
                'orders.digital-logs', 'orders.ai-tools',
            ],
            'write_operations' => 'Purchase and account-changing operations are being enabled in controlled product-specific releases. Use the existing Linkocial dashboard until an endpoint is documented as enabled.',
        ]);
    }

    public function account(Request $request): JsonResponse
    {
        $user = $this->user($request);

        return $this->ok([
            'id' => $user->id,
            'username' => $user->username,
            'first_name' => $user->first_name,
            'last_name' => $user->last_name,
            'email' => $user->email,
            'email_verified' => $user->hasVerifiedEmail(),
            'currency' => 'NGN',
            'created_at' => $user->created_at,
        ]);
    }

    public function wallet(Request $request): JsonResponse
    {
        $user = $this->user($request);

        return $this->ok([
            'balance' => number_format((float) $user->balance, 2, '.', ''),
            'currency' => 'NGN',
        ]);
    }

    public function transactions(Request $request): JsonResponse
    {
        $rows = Transaction::where('user_id', $this->user($request)->id)
            ->select(['id', 'amount', 'type', 'transaction_type', 'description', 'reference', 'created_at'])
            ->latest('id')
            ->paginate($this->pageSize($request));

        $rows->getCollection()->transform(fn ($tx) => [
            'id' => $tx->id,
            'amount' => number_format((float) $tx->amount, 4, '.', ''),
            'type' => $tx->type,
            'transaction_type' => $tx->transaction_type,
            'description' => $tx->customer_description,
            'reference' => $tx->reference,
            'created_at' => $tx->created_at,
        ]);

        return $this->ok($rows);
    }

    public function smmServices(): JsonResponse
    {
        $services = Service::where('is_active', true)->orderBy('id')->get()
            ->map(fn ($service) => [
                'id' => (int) $service->id,
                'name' => (string) $service->name,
                'category' => (string) $service->category,
                'description' => (string) ($service->description ?? ''),
                'type' => (string) ($service->type ?: 'Default'),
                'rate' => number_format((float) $service->selling_price, 4, '.', ''),
                'min' => (int) ($service->min ?? 1),
                'max' => (int) ($service->max ?? 100000),
                'currency' => 'NGN',
            ]);

        return $this->ok($services);
    }

    public function digitalLogs(): JsonResponse
    {
        $products = LogProduct::with('category')->where('is_active', true)->orderBy('id')->get()
            ->map(fn ($product) => [
                'id' => (int) $product->id,
                'name' => (string) $product->name,
                'description' => (string) ($product->description ?? ''),
                'category' => $product->category?->name,
                'price' => number_format((float) $product->retail_price, 2, '.', ''),
                'currency' => 'NGN',
                'in_stock' => (bool) $product->in_stock,
            ]);

        return $this->ok([
            'categories' => LogCategory::query()->orderBy('name')->get(['id', 'name', 'slug']),
            'products' => $products,
        ]);
    }

    public function aiTools(): JsonResponse
    {
        if (!Schema::hasTable('ai_tool_products')) {
            return $this->ok(['available' => false, 'products' => []]);
        }

        $products = AiToolProduct::with('category')->active()->orderBy('sort_order')->orderBy('name')->get()
            ->map(fn ($product) => [
                'id' => (int) $product->id,
                'slug' => $product->slug,
                'name' => $product->name,
                'description' => $product->description,
                'category' => $product->category?->name,
                'in_stock' => (bool) $product->in_stock,
                'stock' => $product->stock,
                'max_quantity' => $product->max_quantity,
                'price' => number_format((float) $product->getSellingPriceNgn(1), 2, '.', ''),
                'currency' => 'NGN',
                'fulfillment' => $product->fulfillment,
            ]);

        return $this->ok(['available' => true, 'products' => $products]);
    }

    public function dataPlans(): JsonResponse
    {
        $path = base_path('config/vtu_data_plans.json');
        if (!is_file($path)) {
            return $this->ok(['available' => false, 'plans' => []]);
        }

        $plans = json_decode((string) file_get_contents($path), true);
        return $this->ok(['available' => is_array($plans), 'plans' => is_array($plans) ? $plans : []]);
    }

    public function smmOrders(Request $request): JsonResponse
    {
        $orders = Order::where('user_id', $this->user($request)->id)
            ->select(['id', 'service_id', 'link', 'quantity', 'charge', 'status', 'start_count', 'remains', 'created_at'])
            ->latest('id')->paginate($this->pageSize($request));

        return $this->ok($orders);
    }

    public function virtualNumberOrders(Request $request): JsonResponse
    {
        $orders = VirtualNumberOrder::where('user_id', $this->user($request)->id)
            ->select(['id', 'phone_number', 'country', 'operator', 'product', 'cost', 'status', 'sms_text', 'sms_code', 'expires_at', 'created_at'])
            ->latest('id')->paginate($this->pageSize($request));

        return $this->ok($orders);
    }

    public function vtuOrders(Request $request): JsonResponse
    {
        $orders = VtuOrder::where('user_id', $this->user($request)->id)
            ->select(['id', 'service_type', 'network', 'phone_or_meter', 'plan_or_amount', 'cost', 'status', 'created_at'])
            ->latest('id')->paginate($this->pageSize($request));

        return $this->ok($orders);
    }

    public function logOrders(Request $request): JsonResponse
    {
        $orders = LogOrder::where('user_id', $this->user($request)->id)
            ->select(['id', 'product_name', 'quantity', 'total_cost', 'status', 'external_order_id', 'created_at'])
            ->latest('id')->paginate($this->pageSize($request));

        return $this->ok($orders);
    }

    public function aiToolOrders(Request $request): JsonResponse
    {
        if (!Schema::hasTable('ai_tool_orders')) {
            return $this->ok(['data' => [], 'current_page' => 1, 'per_page' => $this->pageSize($request), 'total' => 0]);
        }

        $orders = AiToolOrder::where('user_id', $this->user($request)->id)
            ->select(['id', 'order_number', 'product_name', 'quantity', 'total_paid_ngn', 'status', 'created_at'])
            ->latest('id')->paginate($this->pageSize($request));

        return $this->ok($orders);
    }
}
