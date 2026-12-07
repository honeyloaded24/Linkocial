<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Controllers\LogMarketplaceController;
use App\Models\LogItem;
use App\Models\LogOrder;
use App\Models\LogProduct;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class PublicApiDigitalLogController extends Controller
{
    private function error(string $code, string $message, int $status, array $details = []): JsonResponse
    {
        $payload = ['success' => false, 'error' => ['code' => $code, 'message' => $message]];
        if ($details !== []) {
            $payload['error']['details'] = $details;
        }

        return response()->json($payload, $status)->header('Cache-Control', 'no-store');
    }

    private function orderSummary(LogOrder $order): array
    {
        return [
            'id' => (int) $order->id,
            'product_id' => (int) $order->log_product_id,
            'product_name' => (string) $order->product_name,
            'quantity' => (int) $order->quantity,
            'unit_price' => number_format((float) $order->unit_cost, 2, '.', ''),
            'total_cost' => number_format((float) $order->total_cost, 2, '.', ''),
            'currency' => 'NGN',
            'status' => (string) $order->status,
            'created_at' => $order->created_at,
        ];
    }

    private function deliveryItems(LogOrder $order): array
    {
        $items = json_decode((string) $order->delivered_items, true);

        if (!is_array($items) || !array_is_list($items)) {
            return [];
        }

        return array_values(array_map(function ($item) {
            if (is_string($item)) {
                return ['details' => $item, 'content' => $item];
            }

            if (!is_array($item)) {
                return ['details' => '', 'content' => ''];
            }

            $details = (string) ($item['details'] ?? $item['content'] ?? '');
            $result = [
                'details' => $details,
                'content' => $details,
            ];

            if (!empty($item['file_name'])) {
                $result['file_name'] = (string) $item['file_name'];
            }

            $path = trim((string) ($item['file_path'] ?? ''));
            if ($path !== '' && !str_contains($path, '..') && !str_contains($path, chr(92))) {
                if (preg_match('#^https://#i', $path) && filter_var($path, FILTER_VALIDATE_URL)) {
                    $result['download_url'] = $path;
                } elseif (preg_match('#^(?:storage|uploads|images)/[a-zA-Z0-9_./-]+$#', ltrim($path, '/'))) {
                    $result['download_url'] = asset(ltrim($path, '/'));
                }
            }

            return $result;
        }, $items));
    }

    private function responseForOrder(LogOrder $order, bool $replayed): JsonResponse
    {
        $summary = $this->orderSummary($order);

        if ($order->status === 'failed') {
            return $this->error(
                'PROVIDER_REJECTED',
                'The supplier confirmed that this purchase failed. The existing marketplace refund process has been applied.',
                422,
                ['order' => $summary, 'idempotency_replayed' => $replayed]
            );
        }

        $data = [
            'order' => $summary,
            'idempotency_replayed' => $replayed,
        ];

        if ($order->status === 'completed') {
            // Digital-log credentials are returned only to the authenticated owner
            // and only after the existing marketplace flow marks the order complete.
            $data['delivered_items'] = $this->deliveryItems($order);
        } else {
            $data['provider_outcome'] = 'verification_required';
        }

        return response()->json(['success' => true, 'data' => $data], $replayed && $order->status === 'completed' ? 200 : 202)
            ->header('Cache-Control', 'no-store');
    }

    public function purchase(Request $request): JsonResponse
    {
        $idempotencyKey = trim((string) $request->header('Idempotency-Key', ''));
        if (!preg_match('/^[A-Za-z0-9._:-]{8,128}$/D', $idempotencyKey)) {
            return $this->error('IDEMPOTENCY_KEY_REQUIRED', 'Send an Idempotency-Key header containing 8 to 128 letters, numbers, dots, underscores, colons or hyphens.', 422);
        }

        $validator = Validator::make($request->all(), [
            'product_id' => ['required', 'integer', 'min:1'],
            'quantity' => ['required', 'integer', 'min:1', 'max:1000'],
        ]);

        if ($validator->fails()) {
            return $this->error('VALIDATION_ERROR', 'The supplied digital-log purchase details are invalid.', 422, [
                'fields' => $validator->errors(),
            ]);
        }

        $user = $request->attributes->get('public_api_user');
        if (!$user instanceof User) {
            return $this->error('UNAUTHENTICATED', 'A valid API account is required.', 401);
        }

        $productId = (int) $request->input('product_id');
        $quantity = (int) $request->input('quantity');
        $requestHash = hash('sha256', json_encode([
            'product_id' => $productId,
            'quantity' => $quantity,
        ], JSON_UNESCAPED_SLASHES));

        $existing = LogOrder::where('user_id', $user->id)
            ->where('api_idempotency_key', $idempotencyKey)
            ->first();

        if ($existing) {
            if (!hash_equals((string) $existing->api_request_hash, $requestHash)) {
                return $this->error('IDEMPOTENCY_KEY_REUSED', 'This Idempotency-Key was already used with different purchase details.', 409);
            }

            return $this->responseForOrder($existing, true);
        }

        $product = LogProduct::find($productId);
        if (!$product || !$product->is_active) {
            return $this->error('PRODUCT_UNAVAILABLE', 'The requested digital-log product is unavailable.', 404);
        }

        if ($product->type !== 'local' && !($product->type === 'api' && str_starts_with((string) $product->api_product_key, 'rakibsocials:'))) {
            return $this->error('PRODUCT_UNAVAILABLE', 'This product is not currently available through the supported digital-log supplier.', 404);
        }

        if ((int) $product->in_stock < $quantity) {
            return $this->error('INSUFFICIENT_STOCK', 'The requested quantity exceeds the currently available stock.', 409, [
                'available_stock' => (int) $product->in_stock,
            ]);
        }

        $unitPrice = (float) $product->getRetailPrice();
        $totalCost = round($unitPrice * $quantity, 2);
        if (!is_finite($unitPrice) || $unitPrice <= 0 || !is_finite($totalCost) || $totalCost <= 0) {
            return $this->error('PRODUCT_UNAVAILABLE', 'This product does not currently have a valid customer price.', 422);
        }

        if ((float) $user->balance < $totalCost) {
            return $this->error('INSUFFICIENT_BALANCE', 'Your wallet balance is insufficient for this purchase.', 402, [
                'required' => number_format($totalCost, 2, '.', ''),
                'currency' => 'NGN',
            ]);
        }

        try {
            $result = DB::transaction(function () use ($request, $user, $productId, $quantity, $idempotencyKey, $requestHash, $totalCost) {
                $lockedUser = User::whereKey($user->id)->lockForUpdate()->firstOrFail();

                $existingOrder = LogOrder::where('user_id', $lockedUser->id)
                    ->where('api_idempotency_key', $idempotencyKey)
                    ->lockForUpdate()
                    ->first();

                if ($existingOrder) {
                    return ['order' => $existingOrder, 'replayed' => true];
                }

                $lockedProduct = LogProduct::whereKey($productId)->lockForUpdate()->first();
                if (!$lockedProduct || !$lockedProduct->is_active) {
                    return ['not_created' => 'PRODUCT_UNAVAILABLE'];
                }

                if ((int) $lockedProduct->in_stock < $quantity) {
                    return ['not_created' => 'INSUFFICIENT_STOCK'];
                }

                if ((float) $lockedUser->balance < $totalCost) {
                    return ['not_created' => 'INSUFFICIENT_BALANCE'];
                }

                $request->attributes->set('public_api_idempotency_key', $idempotencyKey);
                $request->attributes->set('public_api_request_hash', $requestHash);
                $previousResolver = $request->getUserResolver();
                $request->setUserResolver(fn () => $lockedUser);

                $guard = Auth::guard();
                $previousGuardUser = $guard->user();
                $guard->setUser($lockedUser);

                try {
                    // Reuse the dashboard purchase path: local stock reservation,
                    // wallet debit/ledger, supplier request, and refund/reconciliation.
                    app(LogMarketplaceController::class)->purchase($request);
                } finally {
                    if ($previousGuardUser) {
                        $guard->setUser($previousGuardUser);
                    } else {
                        $guard->forgetUser();
                    }
                    $request->setUserResolver($previousResolver);
                }

                $order = LogOrder::where('user_id', $lockedUser->id)
                    ->where('api_idempotency_key', $idempotencyKey)
                    ->first();

                if ($order) {
                    return ['order' => $order, 'replayed' => false];
                }

                // The dashboard controller may discover a local inventory
                // shortage after the initial product stock counter check.
                if ($lockedProduct->type === 'local') {
                    $availableItems = LogItem::where('log_product_id', $lockedProduct->id)
                        ->where('is_sold', false)
                        ->count();

                    if ($availableItems < $quantity) {
                        return ['not_created' => 'INSUFFICIENT_STOCK'];
                    }
                }

                return ['not_created' => 'PURCHASE_NOT_CREATED'];
            });
        } catch (QueryException $exception) {
            // A concurrent request may have won the unique-key race. Replay its
            // order instead of attempting another wallet debit or supplier call.
            $existing = LogOrder::where('user_id', $user->id)
                ->where('api_idempotency_key', $idempotencyKey)
                ->first();

            if ($existing) {
                if (!hash_equals((string) $existing->api_request_hash, $requestHash)) {
                    return $this->error('IDEMPOTENCY_KEY_REUSED', 'This Idempotency-Key was already used with different purchase details.', 409);
                }

                return $this->responseForOrder($existing, true);
            }

            return $this->error('PURCHASE_NOT_CREATED', 'The purchase could not be created. No order was recorded.', 500);
        } catch (\Throwable $exception) {
            report($exception);
            return $this->error('PURCHASE_NOT_CREATED', 'The purchase could not be completed. Check order history before retrying.', 500);
        }

        if (isset($result['not_created'])) {
            return match ($result['not_created']) {
                'PRODUCT_UNAVAILABLE' => $this->error('PRODUCT_UNAVAILABLE', 'The requested digital-log product is unavailable.', 404),
                'INSUFFICIENT_STOCK' => $this->error('INSUFFICIENT_STOCK', 'The requested quantity is no longer available. No purchase was created.', 409),
                'INSUFFICIENT_BALANCE' => $this->error('INSUFFICIENT_BALANCE', 'Your wallet balance is insufficient for this purchase.', 402),
                default => $this->error('PURCHASE_NOT_CREATED', 'The purchase did not create an order or wallet transaction.', 422),
            };
        }

        return $this->responseForOrder($result['order'], (bool) $result['replayed']);
    }
}
