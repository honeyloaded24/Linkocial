<?php

namespace App\Http\Controllers;

use App\Jobs\PollAiToolOrderStatus;
use App\Models\AiToolCategory;
use App\Models\AiToolOrder;
use App\Models\AiToolOrderItem;
use App\Models\AiToolProduct;
use App\Models\Transaction;
use App\Services\AlaricApiService;
use App\Services\PixelSubApiService;
use App\Services\ProductPricingService;
use Illuminate\Http\Request;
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
    public function purchase(Request $request)
    {
        $request->validate([
            'product_id' => 'required|integer|min:1',
            'quantity'   => 'required|integer|min:1|max:9999',
        ]);

        /** @var \App\Models\User $user */
        $user    = auth()->user();
        $product = AiToolProduct::active()->find($request->product_id);

        if (!$product) {
            return back()->with('error', 'Product not found or unavailable.');
        }

        if (!$product->isAvailableForPurchase()) {
            return back()->with('error', 'This product is currently out of stock or unavailable.');
        }

        $qty = (int) $request->quantity;

        if ($product->max_quantity && $qty > $product->max_quantity) {
            return back()->with('error', "Maximum quantity for this product is {$product->max_quantity}.");
        }

        // ── Price calculation ──────────────────────────────────────────────────
        $pricingResult   = $product->getSellingPriceNgn($qty);
        $unitPriceNgn    = (float) ($pricingResult['selling_price'] ?? 0);
        $totalNgn        = round($unitPriceNgn * $qty, 2);
        $costUsdt        = $product->getPriceForQuantity($qty);
        $totalUsdt       = round($costUsdt * $qty, 8);
        $exchangeRate    = (float) ($pricingResult['exchange_rate'] ?? $pricingResult['fix_rate'] ?? 1500);
        $providerCostNgn = round($totalUsdt * $exchangeRate, 2);
        $profitNgn       = round($totalNgn - $providerCostNgn, 2);
        $maxTotalUsdt    = round($totalUsdt * 1.05, 8); // 5% tolerance buffer
        $provider = $product->provider ?: 'alaric';
        $providerProductId = $provider === 'pixelsub' ? preg_replace('/^pixelsub:/', '', $product->provider_product_id) : $product->provider_product_id;

        // ── Balance check ─────────────────────────────────────────────────────
        if ((float) $user->balance < $totalNgn) {
            return back()->with('error', 'Insufficient wallet balance. Please fund your wallet and try again.');
        }

        try {
            $order = DB::transaction(function () use (
                $user, $product, $qty,
                $unitPriceNgn, $totalNgn,
                $costUsdt, $totalUsdt,
                $exchangeRate, $providerCostNgn, $profitNgn,
                $maxTotalUsdt, $provider, $providerProductId
            ) {
                // Generate idempotency key BEFORE any API call; store it with the order
                $idempotencyKey = (string) Str::uuid();

                // Create pending order record
                $order = AiToolOrder::create([
                    'user_id'             => $user->id,
                    'ai_tool_product_id'  => $product->id,
                    'provider_product_id' => $product->provider_product_id,
                    'provider' => $provider,
                    'product_name'        => $product->name,
                    'idempotency_key'     => $idempotencyKey,
                    'status'              => AiToolOrder::STATUS_PENDING,
                    'quantity'            => $qty,
                    'unit_price_usdt'     => $costUsdt,
                    'total_price_usdt'    => $totalUsdt,
                    'exchange_rate'       => $exchangeRate,
                    'unit_price_ngn'      => $unitPriceNgn,
                    'total_paid_ngn'      => $totalNgn,
                    'provider_cost_ngn'   => $providerCostNgn,
                    'profit_ngn'          => $profitNgn,
                    'max_total_usdt'      => $maxTotalUsdt,
                ]);

                // Deduct wallet atomically and fail closed if a concurrent purchase
                // consumed the balance after the earlier display/check.
                if (!$user->deductBalance($totalNgn)) {
                    throw new \RuntimeException('Insufficient wallet balance. Please fund your account and try again.');
                }

                // Record debit in transaction ledger
                $debitTx = Transaction::add(
                    $user->id,
                    $totalNgn,
                    'debit',
                    'ai_tools',
                    "AI TOOLS purchase: {$product->name}" . ($qty > 1 ? " x{$qty}" : ''),
                    'DEBIT-AITOOLS-' . $order->id
                );

                // ── Submit provider order ─────────────────────────────────────
                $providerResponse = $provider === 'pixelsub'
                    ? app(PixelSubApiService::class)->createOrder($providerProductId, $qty, $idempotencyKey)
                    : $this->alaricService->createOrder($providerProductId, $qty, $maxTotalUsdt, $idempotencyKey);

                if (!($providerResponse['success'] ?? false)) {
                    if (($providerResponse['timed_out'] ?? false) || ($providerResponse['ambiguous'] ?? false)) {
                        // Provider may have accepted the order, but we have no provider
                        // order ID to poll. Do not claim automatic processing or issue
                        // an unsafe refund; flag for admin reconciliation.
                        $order->update([
                            'status'            => AiToolOrder::STATUS_UNDER_REVIEW,
                            'provider_order_id' => $provider === 'pixelsub' ? $idempotencyKey : null,
                            'provider'          => $provider,
                            'failure_reason'    => 'Provider submission outcome is ambiguous. Reconcile with provider before fulfillment or refund.',
                            'provider_response' => $providerResponse,
                        ]);
                        return $order;
                    }

                    // Hard provider rejection — refund customer
                    $user->addBalance($totalNgn);
                    Transaction::add(
                        $user->id,
                        $totalNgn,
                        'credit',
                        'ai_tools_refund',
                        "Refund — failed AI TOOLS order #{$order->order_number}",
                        'REF-AITOOLS-' . $order->id,
                        $debitTx->created_at ?? null
                    );
                    $order->update([
                        'status'            => AiToolOrder::STATUS_FAILED,
                        'failure_reason'    => $providerResponse['error_message'] ?? 'Provider rejected order.',
                        'provider_response' => $providerResponse,
                    ]);
                    // Do not throw inside the DB transaction: it would roll back
                    // the refund and failed-order status along with the purchase.
                    return $order;
                }

                // ── Handle provider response ──────────────────────────────────
                $providerData    = $providerResponse['data'] ?? $providerResponse['raw'] ?? [];
                if (isset($providerData['order']) && is_array($providerData['order'])) {
                    $providerData = $providerData['order'];
                }
                $providerOrderId = $providerData['id'] ?? $providerData['reference'] ?? $idempotencyKey;
                $providerStatus  = strtoupper((string) ($providerData['status'] ?? (!empty($providerData['items']) ? 'COMPLETED' : 'PROCESSING')));

                $order->update([
                    'provider_order_id' => $providerOrderId ?: $idempotencyKey,
                    'provider' => $provider,
                    'provider_status'   => $providerStatus,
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

            if ($order->status === AiToolOrder::STATUS_FAILED) {
                return back()->with('error', $order->failure_reason ?: 'The provider rejected your order. Your wallet has been refunded.');
            }

            return redirect()
                ->route('ai-tools.order.detail', $order->id)
                ->with('success', 'Order placed successfully! Your credentials will appear below once delivered.');

        } catch (\RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        } catch (\Throwable $e) {
            Log::error('AiToolsController@purchase: Unexpected error', [
                'user_id'    => $user->id,
                'product_id' => $product->id,
                'error'      => $e->getMessage(),
                'trace'      => $e->getTraceAsString(),
            ]);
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
