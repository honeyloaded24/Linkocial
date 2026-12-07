<?php

namespace App\Http\Controllers;

use App\Jobs\PollAiToolOrderStatus;
use App\Models\AiToolCategory;
use App\Models\AiToolOrder;
use App\Models\AiToolOrderItem;
use App\Models\AiToolProduct;
use App\Models\Transaction;
use App\Models\User;
use App\Services\AlaricApiService;
use App\Services\PixelSubApiService;
use App\Services\ProductPricingService;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class AiToolsController extends Controller
{
    public function __construct(
        private readonly ProductPricingService $pricingService,
        private readonly AlaricApiService $alaricService
    ) {}

    // ─── Customer-facing pages ─────────────────────────────────────────────────

    /**
     * Browse the AI Tools marketplace.
     */
    public function index(Request $request)
    {
        if (!Schema::hasTable('ai_tool_products')) {
            try {
                \Illuminate\Support\Facades\Artisan::call('migrate', ['--force' => true]);
        } catch (\Throwable $e) {
                Log::warning('AiToolsController: auto-migrate failed: ' . $e->getMessage());
            }
        }

        if (!Schema::hasTable('ai_tool_products')) {
            return view('ai-tools.index', [
                'products'   => collect(),
                'categories' => collect(),
            ]);
        }

        $query = AiToolProduct::with('category')
            ->active()
            ->inStock()
            ->orderBy('sort_order')
            ->orderBy('name');

        $search = trim((string) $request->input('search', ''));
        $search = mb_substr($search, 0, 100);

        if ($search !== '') {
            $query->where(function ($searchQuery) use ($search) {
                $term = '%' . $search . '%';
                $searchQuery->where('name', 'like', $term)
                    ->orWhere('description', 'like', $term)
                    ->orWhereHas('category', function ($categoryQuery) use ($term) {
                        $categoryQuery->where('name', 'like', $term);
                    });
            });
        }

        if ($categoryId = $request->get('category')) {
            $query->where('category_id', (int) $categoryId);
        }

        $products   = $query->paginate(20)->withQueryString();
        $categories = Schema::hasTable('ai_tool_categories')
            ? AiToolCategory::active()->get()
            : collect();

        return view('ai-tools.index', compact('products', 'categories'));
    }

    /**
     * Product detail page.
     */
    public function show(int $id)
    {
        $product = AiToolProduct::with('category')
            ->active()
            ->findOrFail($id);

        $pricing = $product->getSellingPriceNgn(1);

        return view('ai-tools.show', compact('product', 'pricing'));
    }

    /**
     * Process a purchase.
     */
    private function apiPurchaseError(Request $request, string $code, string $message, int $status, array $details = [])
    {
        if (!$request->attributes->has('public_api_request_hash')) {
            return back()->with('error', $message);
        }

        $error = ['code' => $code, 'message' => $message];
        if ($details !== []) {
            $error['details'] = $details;
        }

        return response()->json(['success' => false, 'error' => $error], $status)
            ->header('Cache-Control', 'no-store');
    }

    private function apiOrderPayload(AiToolOrder $order): array
    {
        return [
            'id' => (int) $order->id,
            'order_number' => (string) $order->order_number,
            'product_id' => $order->ai_tool_product_id ? (int) $order->ai_tool_product_id : null,
            'product_name' => (string) $order->product_name,
            'provider' => (string) $order->provider,
            'quantity' => (int) $order->quantity,
            'unit_price' => number_format((float) $order->unit_price_ngn, 2, '.', ''),
            'total_paid' => number_format((float) $order->total_paid_ngn, 2, '.', ''),
            'currency' => 'NGN',
            'status' => (string) $order->status,
            'created_at' => $order->created_at,
            'completed_at' => $order->completed_at,
        ];
    }

    private function apiOrderResponse(Request $request, AiToolOrder $order, bool $replayed = false): JsonResponse
    {
        $summary = $this->apiOrderPayload($order);

        if (in_array($order->status, [AiToolOrder::STATUS_FAILED, AiToolOrder::STATUS_REFUNDED], true)) {
            $refundRecorded = Transaction::where('reference', 'REF-AITOOLS-' . $order->id)
                ->where('transaction_type', 'ai_tools_refund')
                ->where('type', 'credit')
                ->exists();

            $code = $order->status === AiToolOrder::STATUS_REFUNDED
                ? 'PROVIDER_REFUNDED'
                : ($refundRecorded ? 'PROVIDER_REJECTED' : 'ORDER_FAILED_REVIEW_REQUIRED');

            $message = $refundRecorded || $order->status === AiToolOrder::STATUS_REFUNDED
                ? 'The provider did not complete this purchase and the existing refund ledger entry is recorded.'
                : 'The provider later marked this order failed. It has not been automatically refunded and requires support review.';

            return response()->json([
                'success' => false,
                'error' => [
                    'code' => $code,
                    'message' => $message,
                    'details' => [
                        'order' => $summary,
                        'idempotency_replayed' => $replayed,
                    ],
                ],
            ], 422)->header('Cache-Control', 'no-store');
        }

        $data = [
            'order' => $summary,
            'idempotency_replayed' => $replayed,
        ];

        if ($order->status === AiToolOrder::STATUS_COMPLETED) {
            $order->loadMissing('items');
            $data['delivered_items'] = $order->items->map(fn ($item) => [
                'item_index' => (int) $item->item_index,
                'credential' => (string) $item->code,
            ])->values();
        } elseif (in_array($order->status, [AiToolOrder::STATUS_UNDER_REVIEW, AiToolOrder::STATUS_PROCESSING, AiToolOrder::STATUS_PENDING], true)) {
            $data['provider_outcome'] = $order->status === AiToolOrder::STATUS_UNDER_REVIEW
                ? 'verification_required'
                : 'processing';
        }

        $status = $replayed && $order->status === AiToolOrder::STATUS_COMPLETED ? 200 : 202;

        return response()->json(['success' => true, 'data' => $data], $status)
            ->header('Cache-Control', 'no-store');
    }

    /**
     * Process a purchase for the dashboard or the authenticated Public API.
     * Both entry points deliberately share the same provider, wallet and ledger path.
     */
    public function purchase(Request $request)
    {
        $apiMode = $request->attributes->has('public_api_request_hash');

        $validator = Validator::make($request->all(), [
            'product_id' => ['required', 'integer', 'min:1'],
            'quantity' => ['required', 'integer', 'min:1', 'max:9999'],
        ]);

        if ($validator->fails()) {
            if ($apiMode) {
                return $this->apiPurchaseError($request, 'VALIDATION_ERROR', 'The supplied AI-tool purchase details are invalid.', 422, [
                    'fields' => $validator->errors(),
                ]);
            }

            return back()->withErrors($validator)->withInput();
        }

        /** @var User $user */
        $user = auth()->user();
        if (!$user) {
            return $this->apiPurchaseError($request, 'UNAUTHENTICATED', 'A valid Linkocial account is required.', 401);
        }

        $product = AiToolProduct::active()->find((int) $request->input('product_id'));
        if (!$product) {
            return $this->apiPurchaseError($request, 'PRODUCT_UNAVAILABLE', 'The requested AI-tool product is unavailable.', 404);
        }

        if (!$product->isAvailableForPurchase()) {
            return $this->apiPurchaseError($request, 'PRODUCT_UNAVAILABLE', 'This AI-tool product is currently out of stock or unavailable.', 409);
        }

        $qty = (int) $request->input('quantity');
        if ($product->max_quantity && $qty > $product->max_quantity) {
            return $this->apiPurchaseError($request, 'QUANTITY_OUT_OF_RANGE', "Maximum quantity for this product is {$product->max_quantity}.", 422, [
                'max_quantity' => (int) $product->max_quantity,
            ]);
        }

        // Always use Linkocial's server-side product pricing. Client prices are ignored.
        $pricingResult = $product->getSellingPriceNgn($qty);
        $unitPriceNgn = (float) ($pricingResult['selling_price'] ?? 0);
        $totalNgn = round($unitPriceNgn * $qty, 2);
        $costUsdt = $product->getPriceForQuantity($qty);
        $totalUsdt = round($costUsdt * $qty, 8);
        $exchangeRate = (float) ($pricingResult['exchange_rate'] ?? $pricingResult['fix_rate'] ?? 1500);
        $providerCostNgn = round($totalUsdt * $exchangeRate, 2);
        $profitNgn = round($totalNgn - $providerCostNgn, 2);
        $maxTotalUsdt = round($totalUsdt * 1.05, 8);
        $provider = $product->provider ?: 'alaric';
        $providerProductId = $provider === 'pixelsub'
            ? preg_replace('/^pixelsub:/', '', $product->provider_product_id)
            : $product->provider_product_id;

        if (!is_finite($unitPriceNgn) || !is_finite($totalNgn) || $unitPriceNgn <= 0 || $totalNgn <= 0
            || !is_finite($costUsdt) || $costUsdt <= 0 || !is_finite($exchangeRate) || $exchangeRate <= 0) {
            return $this->apiPurchaseError($request, 'PRODUCT_UNAVAILABLE', 'This AI-tool product does not currently have a valid customer price.', 422);
        }

        if ((float) $user->balance < $totalNgn) {
            return $this->apiPurchaseError($request, 'INSUFFICIENT_BALANCE', 'Your wallet balance is insufficient for this AI-tool purchase.', 402, [
                'required' => number_format($totalNgn, 2, '.', ''),
                'currency' => 'NGN',
            ]);
        }

        $idempotencyKey = (string) ($request->attributes->get('public_api_idempotency_key') ?: Str::uuid());
        $requestHash = $request->attributes->get('public_api_request_hash');

        try {
            $order = DB::transaction(function () use (
                $request, $user, $product, $qty, $unitPriceNgn, $totalNgn,
                $costUsdt, $totalUsdt, $exchangeRate, $providerCostNgn,
                $profitNgn, $maxTotalUsdt, $provider, $providerProductId,
                $idempotencyKey, $requestHash, $apiMode
            ) {
                // Serialize API retries and balance changes for the account before
                // checking the unique order key or making an external provider call.
                $purchaseUser = $apiMode
                    ? User::query()->lockForUpdate()->findOrFail($user->id)
                    : $user;

                if ($apiMode) {
                    $existing = AiToolOrder::where('user_id', $purchaseUser->id)
                        ->where('idempotency_key', $idempotencyKey)
                        ->first();

                    if ($existing) {
                        if (!hash_equals((string) $existing->api_request_hash, (string) $requestHash)) {
                            $request->attributes->set('public_api_idempotency_conflict', true);
                        } else {
                            $request->attributes->set('public_api_idempotency_replayed', true);
                        }

                        return $existing;
                    }
                }

                $order = AiToolOrder::create([
                    'user_id' => $purchaseUser->id,
                    'ai_tool_product_id' => $product->id,
                    'provider_product_id' => $product->provider_product_id,
                    'provider' => $provider,
                    'product_name' => $product->name,
                    'idempotency_key' => $idempotencyKey,
                    'api_request_hash' => $apiMode ? $requestHash : null,
                    'status' => AiToolOrder::STATUS_PENDING,
                    'quantity' => $qty,
                    'unit_price_usdt' => $costUsdt,
                    'total_price_usdt' => $totalUsdt,
                    'exchange_rate' => $exchangeRate,
                    'unit_price_ngn' => $unitPriceNgn,
                    'total_paid_ngn' => $totalNgn,
                    'provider_cost_ngn' => $providerCostNgn,
                    'profit_ngn' => $profitNgn,
                    'max_total_usdt' => $maxTotalUsdt,
                ]);

                if (!$purchaseUser->deductBalance($totalNgn)) {
                    throw new \RuntimeException('INSUFFICIENT_BALANCE');
                }

                $debitTx = Transaction::add(
                    $purchaseUser->id,
                    $totalNgn,
                    'debit',
                    'ai_tools',
                    "AI TOOLS purchase: {$product->name}" . ($qty > 1 ? " x{$qty}" : ''),
                    'DEBIT-AITOOLS-' . $order->id
                );

                // Reuse the exact provider selection and provider idempotency key
                // used by the existing dashboard purchase flow.
                $providerResponse = $provider === 'pixelsub'
                    ? app(PixelSubApiService::class)->createOrder($providerProductId, $qty, $idempotencyKey)
                    : $this->alaricService->createOrder($providerProductId, $qty, $maxTotalUsdt, $idempotencyKey);

                if (!($providerResponse['success'] ?? false)) {
                    if (($providerResponse['timed_out'] ?? false) || ($providerResponse['ambiguous'] ?? false)) {
                        $order->update([
                            'status' => AiToolOrder::STATUS_UNDER_REVIEW,
                            'provider_order_id' => $provider === 'pixelsub' ? $idempotencyKey : null,
                            'provider' => $provider,
                            'failure_reason' => 'Provider submission outcome is ambiguous. Reconcile with provider before fulfillment or refund.',
                            'provider_response' => $providerResponse,
                        ]);

                        return $order;
                    }

                    // Only an explicit provider rejection is refunded. Transport
                    // ambiguity stays charged and available for reconciliation.
                    $purchaseUser->addBalance($totalNgn);
                    Transaction::add(
                        $purchaseUser->id,
                        $totalNgn,
                        'credit',
                        'ai_tools_refund',
                        "Refund — failed AI TOOLS order #{$order->order_number}",
                        'REF-AITOOLS-' . $order->id,
                        $debitTx->created_at ?? null
                    );
                    $order->update([
                        'status' => AiToolOrder::STATUS_FAILED,
                        'failure_reason' => $providerResponse['error_message'] ?? 'Provider rejected order.',
                        'provider_response' => $providerResponse,
                    ]);

                    return $order;
                }

                $providerData = $providerResponse['data'] ?? $providerResponse['raw'] ?? [];
                if (isset($providerData['order']) && is_array($providerData['order'])) {
                    $providerData = $providerData['order'];
                }

                $providerOrderId = $providerData['id'] ?? $providerData['reference'] ?? $idempotencyKey;
                $providerStatus = strtoupper((string) ($providerData['status'] ?? (!empty($providerData['items']) ? 'COMPLETED' : 'PROCESSING')));

                $order->update([
                    'provider_order_id' => $providerOrderId ?: $idempotencyKey,
                    'provider' => $provider,
                    'provider_status' => $providerStatus,
                    'provider_response' => $providerData,
                ]);

                if ($providerStatus === 'COMPLETED' || !empty($providerData['items']) || !empty($providerData['credentials']) || !empty($providerData['code'])) {
                    $order->parseAndDeliverFromProviderResponse($providerData);
                } else {
                    $order->update(['status' => AiToolOrder::STATUS_PROCESSING]);
                    PollAiToolOrderStatus::dispatch($order)->delay(now()->addSeconds(10));
                }

                return $order;
            });

            if ($apiMode) {
                if ($request->attributes->get('public_api_idempotency_conflict')) {
                    return $this->apiPurchaseError($request, 'IDEMPOTENCY_KEY_REUSED', 'This Idempotency-Key was already used with different AI-tool purchase details.', 409);
                }

                return $this->apiOrderResponse(
                    $request,
                    $order,
                    (bool) $request->attributes->get('public_api_idempotency_replayed', false)
                );
            }

            if ($order->status === AiToolOrder::STATUS_FAILED) {
                return back()->with('error', $order->failure_reason ?: 'The provider rejected your order. Your wallet has been refunded.');
            }

            return redirect()
                ->route('ai-tools.order.detail', $order->id)
                ->with('success', 'Order placed successfully! Your credentials will appear below once delivered.');

        } catch (\RuntimeException $e) {
            if ($apiMode) {
                if ($e->getMessage() === 'INSUFFICIENT_BALANCE') {
                    return $this->apiPurchaseError($request, 'INSUFFICIENT_BALANCE', 'Your wallet balance is insufficient for this AI-tool purchase.', 402);
                }

                return $this->apiPurchaseError($request, 'PURCHASE_NOT_CREATED', 'The AI-tool purchase could not be created.', 422);
            }

            return back()->with('error', $e->getMessage());
        } catch (\Throwable $e) {
            Log::error('AiToolsController@purchase: Unexpected error', [
                'user_id' => $user->id,
                'product_id' => $product->id,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            if ($apiMode) {
                $existing = AiToolOrder::where('user_id', $user->id)
                    ->where('idempotency_key', $idempotencyKey)
                    ->first();

                if ($existing) {
                    return $this->apiOrderResponse($request, $existing, false);
                }

                // The provider may have received the stable idempotency key even if
                // local order creation rolled back. Retry only with the same key.
                return $this->apiPurchaseError($request, 'PURCHASE_OUTCOME_UNRESOLVED', 'The purchase outcome could not be confirmed. Check order history and retry only with the same Idempotency-Key.', 500);
            }

            return back()->with('error', 'An unexpected error occurred. Please contact support if your wallet was debited.');
        }
    }

    /**
     * Order history for the authenticated customer.
     */
    public function history(Request $request)
    {
        if (!Schema::hasTable('ai_tool_orders')) {
            return view('ai-tools.history', ['orders' => collect()]);
        }

        $orders = AiToolOrder::with('product')
            ->forUser(auth()->id())
            ->latest()
            ->paginate(20);

        return view('ai-tools.history', compact('orders'));
    }

    /**
     * View a single order and its delivered credentials.
     */
    public function orderDetail(int $id)
    {
        $order = AiToolOrder::with(['product', 'items'])
            ->forUser(auth()->id())
            ->findOrFail($id);

        // Auto-check provider status live if order is still processing
        if (!$order->isTerminal() && !empty($order->provider_order_id)) {
            $order->livePollStatus($order->provider === 'pixelsub' ? app(PixelSubApiService::class) : app(AlaricApiService::class));
            $order->load('items');
        }

        return view('ai-tools.order-detail', compact('order'));
    }

    /**
     * AJAX endpoint: poll provider for latest order status and return JSON.
     * Called every few seconds by the order-detail view while status is non-terminal.
     */
    public function orderStatus(int $id)
    {
        $order = AiToolOrder::with(['product', 'items'])
            ->forUser(auth()->id())
            ->findOrFail($id);

        // Live-poll the provider if the order is still active
        if (!$order->isTerminal() && !empty($order->provider_order_id)) {
            $order->livePollStatus($order->provider === 'pixelsub' ? app(PixelSubApiService::class) : $this->alaricService);
            $order->load('items');
        }

        $terminalStatuses = ['completed', 'failed', 'refunded', 'under_review'];

        return response()->json([
            'status'       => $order->status,
            'status_label' => $order->status_label,
            'is_terminal'  => in_array($order->status, $terminalStatuses),
            'items_count'  => $order->items->count(),
            'quantity'     => (int) $order->quantity,
            'items'        => $order->items->map(fn($item) => [
                'code'    => $item->code,
                'details' => $item->details,
                'index'   => $item->item_index,
            ]),
            'completed_at' => $order->completed_at?->format('d M Y, H:i'),
        ]);
    }
}
