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
use Illuminate\Support\Facades\DB;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Validator;
use App\Jobs\ProcessSmmOrder;
use App\Models\User;
use App\Services\SmmPricingService;
use App\Http\Controllers\VirtualNumberController;
use Illuminate\Support\Facades\Auth;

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

    private function error(string $code, string $message, int $status, array $details = []): JsonResponse
    {
        $payload = ['success' => false, 'error' => ['code' => $code, 'message' => $message]];
        if ($details !== []) {
            $payload['error']['details'] = $details;
        }
        return response()->json($payload, $status)->header('Cache-Control', 'no-store');
    }

    private function smmOrderMatches(Order $order, int $serviceId, string $link, int $quantity): bool
    {
        return (int) $order->service_id === $serviceId
            && (string) $order->link === $link
            && (int) $order->quantity === $quantity;
    }

    private function smmOrderResponse(Order $order, bool $replayed): JsonResponse
    {
        $order->loadMissing('service');
        return $this->ok([
            'order' => [
                'id' => (int) $order->id,
                'service_id' => (int) $order->service_id,
                'service_name' => (string) ($order->service?->name ?? ''),
                'link' => (string) $order->link,
                'quantity' => (int) $order->quantity,
                'charge' => number_format((float) $order->charge, 2, '.', ''),
                'currency' => 'NGN',
                'status' => (string) $order->status,
                'created_at' => $order->created_at,
            ],
            'idempotency_replayed' => $replayed,
        ], $replayed ? 200 : 202);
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
                'catalog.smm', 'catalog.data-plans', 'catalog.digital-logs', 'catalog.ai-tools', 'catalog.virtual-numbers',
                'smm.purchase', 'virtual-numbers.purchase', 'vtu.purchase', 'digital-logs.purchase', 'orders.smm', 'orders.virtual-numbers', 'orders.vtu',
                'orders.digital-logs', 'orders.ai-tools', 'ai-tools.purchase',
            ],
            'write_operations' => 'SMM, virtual-number, VTU, digital-log and AI-tool purchases are enabled. Other account-changing operations remain unavailable until documented here.',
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
        $services = Service::withActiveProvider()->orderBy('id')->get()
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
            'categories' => LogCategory::query()->orderBy('name')->get(['id', 'name']),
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
                'price' => number_format((float) ($product->getSellingPriceNgn(1)['selling_price'] ?? 0), 2, '.', ''),
                'currency' => 'NGN',
                'fulfillment' => $product->fulfillment,
            ]);

        return $this->ok(['available' => true, 'products' => $products]);
    }

    public function dataPlans(): JsonResponse
    {
        try {
            $plans = \App\Services\VtuDataService::getPlansWithCustomerPrices();
        } catch (\Throwable $exception) {
            return $this->ok(['available' => false, 'plans' => []]);
        }

        return $this->ok(['available' => $plans !== [], 'plans' => $plans]);
    }

    public function createSmmOrder(Request $request): JsonResponse
    {
        $idempotencyKey = trim((string) $request->header('Idempotency-Key', ''));

        if (!preg_match('/^[A-Za-z0-9._:-]{8,128}$/D', $idempotencyKey)) {
            return $this->error('IDEMPOTENCY_KEY_REQUIRED', 'Send a unique Idempotency-Key header containing 8 to 128 letters, numbers, dots, underscores, colons or hyphens.', 422);
        }

        $validator = Validator::make($request->all(), [
            'service_id' => ['required', 'integer', 'min:1'],
            'link' => ['required', 'url', 'max:2048'],
            'quantity' => ['required', 'integer', 'min:1'],
        ]);

        if ($validator->fails()) {
            return $this->error('VALIDATION_ERROR', 'The supplied order details are invalid.', 422, [
                'fields' => $validator->errors(),
            ]);
        }

        $serviceId = (int) $request->input('service_id');
        $link = (string) $request->input('link');
        $quantity = (int) $request->input('quantity');
        $user = $this->user($request);

        $existing = Order::where('user_id', $user->id)
            ->where('api_idempotency_key', $idempotencyKey)
            ->first();

        if ($existing) {
            if (!$this->smmOrderMatches($existing, $serviceId, $link, $quantity)) {
                return $this->error('IDEMPOTENCY_KEY_REUSED', 'This Idempotency-Key was already used with different order details.', 409);
            }
            return $this->smmOrderResponse($existing, true);
        }

        $service = Service::withActiveProvider()->whereKey($serviceId)->first();
        if (!$service) {
            return $this->error('SERVICE_UNAVAILABLE', 'The requested SMM service is unavailable for new orders.', 404);
        }

        $minimum = max(1, (int) $service->min);
        $maximum = (int) $service->max;
        if ($quantity < $minimum || $quantity > $maximum) {
            return $this->error('QUANTITY_OUT_OF_RANGE', "Quantity must be between {$minimum} and {$maximum} for this service.", 422, [
                'min' => $minimum,
                'max' => $maximum,
            ]);
        }

        $chargeCalculation = app(SmmPricingService::class)->calculateCustomerCharge($service, $quantity, $user);
        $charge = round((float) $chargeCalculation['final_charge'], 2);
        if (!is_finite($charge) || $charge <= 0) {
            return $this->error('INVALID_SERVICE_PRICE', 'This service cannot currently be purchased.', 422);
        }

        try {
            $result = DB::transaction(function () use ($user, $service, $serviceId, $link, $quantity, $charge, $chargeCalculation, $idempotencyKey) {
                $lockedUser = User::whereKey($user->id)->lockForUpdate()->firstOrFail();

                $existingOrder = Order::where('user_id', $lockedUser->id)
                    ->where('api_idempotency_key', $idempotencyKey)
                    ->first();

                if ($existingOrder) {
                    return ['order' => $existingOrder, 'replayed' => true];
                }

                if (!$lockedUser->deductBalance($charge)) {
                    return ['insufficient_balance' => true];
                }

                $order = Order::create([
                    'user_id' => $lockedUser->id,
                    'service_id' => $serviceId,
                    'link' => $link,
                    'quantity' => $quantity,
                    'charge' => $charge,
                    'status' => 'pending',
                    'api_idempotency_key' => $idempotencyKey,
                ]);

                Transaction::add(
                    $lockedUser->id,
                    $charge,
                    'debit',
                    'order',
                    "Order placement for {$service->name}" . ($chargeCalculation['discount_percent'] > 0
                        ? " ({$chargeCalculation['discount_percent']}% Tier Discount applied)"
                        : '')
                );

                return ['order' => $order->fresh(), 'replayed' => false];
            }, 3);
        } catch (QueryException $exception) {
            $existing = Order::where('user_id', $user->id)
                ->where('api_idempotency_key', $idempotencyKey)
                ->first();

            if (!$existing) {
                throw $exception;
            }
            if (!$this->smmOrderMatches($existing, $serviceId, $link, $quantity)) {
                return $this->error('IDEMPOTENCY_KEY_REUSED', 'This Idempotency-Key was already used with different order details.', 409);
            }
            return $this->smmOrderResponse($existing, true);
        }

        if (!empty($result['insufficient_balance'])) {
            return $this->error('INSUFFICIENT_BALANCE', 'Your wallet balance is insufficient for this order.', 402, [
                'required' => number_format($charge, 2, '.', ''),
                'currency' => 'NGN',
            ]);
        }

        $order = $result['order'];
        $replayed = (bool) ($result['replayed'] ?? false);
        if (!$this->smmOrderMatches($order, $serviceId, $link, $quantity)) {
            return $this->error('IDEMPOTENCY_KEY_REUSED', 'This Idempotency-Key was already used with different order details.', 409);
        }

        if (!$replayed && $order->status === 'pending') {
            try {
                ProcessSmmOrder::dispatch($order, $service);
                $order->forceFill(['api_dispatch_attempted_at' => now()])->save();
            } catch (\\Throwable $exception) {
                // The order and debit are already committed. Leave the dispatch
                // marker empty so the scheduled recovery command can retry safely.
                \\Illuminate\\Support\\Facades\\Log::error('API SMM order queue dispatch failed; recovery will retry.', [
                    'order_id' => $order->id,
                    'user_id' => $user->id,
                    'error' => $exception->getMessage(),
                ]);
            }
        }

        return $this->smmOrderResponse($order, $replayed);
    }

    public function smmOrders(Request $request): JsonResponse
    {
        $orders = Order::where('user_id', $this->user($request)->id)
            ->select(['id', 'service_id', 'link', 'quantity', 'charge', 'status', 'start_count', 'remains', 'created_at'])
            ->latest('id')->paginate($this->pageSize($request));

        return $this->ok($orders);
    }

    private function withVirtualNumberUser(Request $request, callable $callback): mixed
    {
        $guard = Auth::guard();
        $previousUser = $guard->user();
        $guard->setUser($this->user($request));

        try {
            return $callback(app(VirtualNumberController::class));
        } finally {
            if ($previousUser) {
                $guard->setUser($previousUser);
            } else {
                $guard->forgetUser();
            }
        }
    }

    private function virtualNumberCatalogueResult(JsonResponse $response, string $errorCode): JsonResponse
    {
        $payload = $response->getData(true);
        if ($response->getStatusCode() >= 400 || (is_array($payload) && array_key_exists('success', $payload) && !$payload['success'])) {
            $status = $response->getStatusCode() >= 400 ? $response->getStatusCode() : 409;
            $message = is_array($payload)
                ? (string) ($payload['message'] ?? $payload['error'] ?? 'The virtual-number catalogue is temporarily unavailable.')
                : 'The virtual-number catalogue is temporarily unavailable.';
            return $this->error($errorCode, $message, $status);
        }

        return $this->ok($payload);
    }

    public function virtualNumberCountries(Request $request): JsonResponse
    {
        $server = (string) $request->query('server', 'server1');
        if (!in_array($server, ['server1', 'server2', 'server3', 'server4'], true)) {
            return $this->error('INVALID_PROVIDER', 'Choose a supported virtual-number server.', 422);
        }

        $request->query->set('server', $server);
        $response = $this->withVirtualNumberUser($request, fn ($controller) => $controller->getCountries($request));
        return $this->virtualNumberCatalogueResult($response, 'COUNTRY_CATALOGUE_UNAVAILABLE');
    }

    public function virtualNumberProducts(Request $request): JsonResponse
    {
        $validator = Validator::make($request->query(), [
            'country' => ['required', 'string', 'max:100'],
            'server' => ['nullable', 'in:server1,server2,server3,server4'],
        ]);
        if ($validator->fails()) {
            return $this->error('VALIDATION_ERROR', 'A valid country and provider server are required.', 422, [
                'fields' => $validator->errors(),
            ]);
        }

        $request->query->set('server', (string) $request->query('server', 'server1'));
        $response = $this->withVirtualNumberUser($request, fn ($controller) => $controller->getProducts($request));
        if ($response->getStatusCode() >= 400) {
            return $this->virtualNumberCatalogueResult($response, 'PRODUCT_CATALOGUE_UNAVAILABLE');
        }

        return $this->ok($response->getData(true));
    }

    public function virtualNumberQuote(Request $request): JsonResponse
    {
        $validator = Validator::make($request->query(), [
            'country' => ['required', 'string', 'max:100'],
            'product' => ['required', 'string', 'max:100'],
            'server' => ['nullable', 'in:server1,server2,server3,server4'],
        ]);
        if ($validator->fails()) {
            return $this->error('VALIDATION_ERROR', 'A valid country, product and provider server are required.', 422, [
                'fields' => $validator->errors(),
            ]);
        }

        $request->query->set('server', (string) $request->query('server', 'server1'));
        $response = $this->withVirtualNumberUser($request, fn ($controller) => $controller->getLiveQuote($request));
        return $this->virtualNumberCatalogueResult($response, 'QUOTE_UNAVAILABLE');
    }

    private function virtualNumberOrderPayload(VirtualNumberOrder $order): array
    {
        return [
            'id' => (int) $order->id,
            'phone_number' => (string) $order->phone_number,
            'country' => (string) $order->country,
            'operator' => (string) $order->operator,
            'server' => (string) $order->server,
            'product' => (string) $order->product,
            'charge' => number_format((float) $order->cost, 2, '.', ''),
            'currency' => 'NGN',
            'status' => (string) $order->status,
            'sms_code' => $order->sms_code,
            'sms_text' => $order->sms_text,
            'expires_at' => $order->expires_at,
            'created_at' => $order->created_at,
        ];
    }

    public function createVirtualNumberOrder(Request $request): JsonResponse
    {
        $idempotencyKey = trim((string) $request->header('Idempotency-Key', ''));
        if (!preg_match('/^[A-Za-z0-9._:-]{8,128}$/D', $idempotencyKey)) {
            return $this->error('IDEMPOTENCY_KEY_REQUIRED', 'Send a unique Idempotency-Key header containing 8 to 128 letters, numbers, dots, underscores, colons or hyphens.', 422);
        }

        $validator = Validator::make($request->all(), [
            'country' => ['required', 'string', 'max:100'],
            'product' => ['required', 'string', 'max:100'],
            'server' => ['nullable', 'in:server1,server2,server3,server4'],
            'expected_price' => ['nullable', 'numeric', 'min:0'],
        ]);
        if ($validator->fails()) {
            return $this->error('VALIDATION_ERROR', 'The virtual-number purchase details are invalid.', 422, [
                'fields' => $validator->errors(),
            ]);
        }

        $country = (string) $request->input('country');
        $product = (string) $request->input('product');
        $server = (string) $request->input('server', 'server1');
        $expectedPrice = $request->filled('expected_price')
            ? number_format((float) $request->input('expected_price'), 2, '.', '')
            : null;
        $payloadHash = hash('sha256', json_encode([
            'country' => $country,
            'product' => $product,
            'server' => $server,
            'expected_price' => $expectedPrice,
        ], JSON_UNESCAPED_SLASHES));

        $user = $this->user($request);
        $existing = VirtualNumberOrder::where('user_id', $user->id)
            ->where('api_idempotency_key', $idempotencyKey)
            ->first();
        if ($existing) {
            if (!hash_equals((string) $existing->api_request_hash, $payloadHash)) {
                return $this->error('IDEMPOTENCY_KEY_REUSED', 'This Idempotency-Key was already used with different virtual-number purchase details.', 409);
            }

            return $this->ok([
                'order' => $this->virtualNumberOrderPayload($existing),
                'idempotency_replayed' => true,
            ], 200);
        }

        $request->merge(['server' => $server]);
        $request->attributes->set('public_api_idempotency_key', $idempotencyKey);
        $request->attributes->set('public_api_request_hash', $payloadHash);

        $purchaseResponse = $this->withVirtualNumberUser(
            $request,
            fn ($controller) => $controller->purchase($request)
        );
        $body = $purchaseResponse->getData(true);
        $orderId = is_array($body) ? ($body['order_id'] ?? data_get($body, 'order.id')) : null;
        $order = $orderId
            ? VirtualNumberOrder::where('user_id', $user->id)->whereKey($orderId)->first()
            : VirtualNumberOrder::where('user_id', $user->id)
                ->where('api_idempotency_key', $idempotencyKey)
                ->first();

        if ($order && in_array($order->status, ['processing', 'unresolved'], true)) {
            return $this->ok([
                'order' => $this->virtualNumberOrderPayload($order),
                'idempotency_replayed' => false,
                'provider_outcome' => $order->status === 'unresolved' ? 'verification_required' : 'processing',
            ], 202);
        }

        if (is_array($body) && !empty($body['success']) && !empty($body['order']) && $order) {
            return $this->ok([
                'order' => $this->virtualNumberOrderPayload($order),
                'idempotency_replayed' => false,
            ], 202);
        }

        $status = $purchaseResponse->getStatusCode();
        $message = is_array($body)
            ? (string) ($body['error'] ?? $body['message'] ?? 'The virtual-number purchase could not be completed.')
            : 'The virtual-number purchase could not be completed.';
        $message = trim(html_entity_decode(strip_tags($message), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        if ($message === '') {
            $message = 'The virtual-number purchase could not be completed.';
        }
        $code = match ($status) {
            402 => 'INSUFFICIENT_BALANCE',
            409 => 'NUMBER_UNAVAILABLE_OR_CONFLICT',
            429 => 'PURCHASE_IN_PROGRESS',
            503 => 'PROVIDER_UNAVAILABLE',
            504 => 'PROVIDER_OUTCOME_UNRESOLVED',
            default => 'VIRTUAL_NUMBER_PURCHASE_FAILED',
        };
        $details = $order ? ['order' => $this->virtualNumberOrderPayload($order)] : [];
        return $this->error($code, $message, $status >= 400 ? $status : 400, $details);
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

        $orders = AiToolOrder::with('items')
            ->where('user_id', $this->user($request)->id)
            ->select(['id', 'order_number', 'product_name', 'quantity', 'total_paid_ngn', 'status', 'created_at', 'completed_at'])
            ->latest('id')->paginate($this->pageSize($request));

        $orders->getCollection()->transform(function (AiToolOrder $order) {
            $summary = [
                'id' => (int) $order->id,
                'order_number' => (string) $order->order_number,
                'product_name' => (string) $order->product_name,
                'quantity' => (int) $order->quantity,
                'total_paid' => number_format((float) $order->total_paid_ngn, 2, '.', ''),
                'currency' => 'NGN',
                'status' => (string) $order->status,
                'created_at' => $order->created_at,
                'completed_at' => $order->completed_at,
            ];

            if ($order->status === AiToolOrder::STATUS_COMPLETED) {
                $summary['delivered_items'] = $order->items->map(fn ($item) => [
                    'item_index' => (int) $item->item_index,
                    'credential' => (string) $item->code,
                ])->values();
            }

            return $summary;
        });

        return $this->ok($orders);
    }
}
