<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\AiToolsController;
use App\Http\Controllers\Controller;
use App\Models\AiToolOrder;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Validator;

class PublicApiAiToolController extends Controller
{
    private function error(string $code, string $message, int $status, array $details = []): JsonResponse
    {
        $error = ['code' => $code, 'message' => $message];
        if ($details !== []) {
            $error['details'] = $details;
        }

        return response()->json(['success' => false, 'error' => $error], $status)
            ->header('Cache-Control', 'no-store');
    }

    private function orderResponse(AiToolOrder $order, bool $replayed): JsonResponse
    {
        $summary = [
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

        if (in_array($order->status, [AiToolOrder::STATUS_FAILED, AiToolOrder::STATUS_REFUNDED], true)) {
            $refundRecorded = \\App\\Models\\Transaction::where('reference', 'REF-AITOOLS-' . $order->id)
                ->where('transaction_type', 'ai_tools_refund')
                ->where('type', 'credit')
                ->exists();

            $code = $order->status === AiToolOrder::STATUS_REFUNDED
                ? 'PROVIDER_REFUNDED'
                : ($refundRecorded ? 'PROVIDER_REJECTED' : 'ORDER_FAILED_REVIEW_REQUIRED');

            $message = $refundRecorded || $order->status === AiToolOrder::STATUS_REFUNDED
                ? 'The provider did not complete this purchase and the existing refund ledger entry is recorded.'
                : 'The provider later marked this order failed. It has not been automatically refunded and requires support review.';

            return $this->error($code, $message, 422, [
                'order' => $summary,
                'idempotency_replayed' => $replayed,
            ]);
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
        } else {
            $data['provider_outcome'] = $order->status === AiToolOrder::STATUS_UNDER_REVIEW
                ? 'verification_required'
                : 'processing';
        }

        $status = $replayed && $order->status === AiToolOrder::STATUS_COMPLETED ? 200 : 202;

        return response()->json(['success' => true, 'data' => $data], $status)
            ->header('Cache-Control', 'no-store');
    }

    public function purchase(Request $request): JsonResponse
    {
        $rawKey = trim((string) $request->header('Idempotency-Key', ''));
        if (!preg_match('/^[A-Za-z0-9._:-]{8,128}$/D', $rawKey)) {
            return $this->error('IDEMPOTENCY_KEY_REQUIRED', 'Send an Idempotency-Key header containing 8 to 128 letters, numbers, dots, underscores, colons or hyphens.', 422);
        }

        $validator = Validator::make($request->all(), [
            'product_id' => ['required', 'integer', 'min:1'],
            'quantity' => ['required', 'integer', 'min:1', 'max:9999'],
        ]);

        if ($validator->fails()) {
            return $this->error('VALIDATION_ERROR', 'The supplied AI-tool purchase details are invalid.', 422, [
                'fields' => $validator->errors(),
            ]);
        }

        $user = $request->attributes->get('public_api_user');
        if (!$user instanceof User) {
            return $this->error('UNAUTHENTICATED', 'A valid Linkocial API account is required.', 401);
        }

        $productId = (int) $request->input('product_id');
        $quantity = (int) $request->input('quantity');
        $requestHash = hash('sha256', json_encode([
            'product_id' => $productId,
            'quantity' => $quantity,
        ], JSON_UNESCAPED_SLASHES));

        // The existing ai_tool_orders.idempotency_key column is unique and 64 chars.
        // Scope the hashed client key to the API owner while keeping it provider-safe.
        $storedKey = hash('sha256', 'public-api-v2:' . $user->id . ':' . $rawKey);

        $existing = AiToolOrder::where('user_id', $user->id)
            ->where('idempotency_key', $storedKey)
            ->first();

        if ($existing) {
            if (!hash_equals((string) $existing->api_request_hash, $requestHash)) {
                return $this->error('IDEMPOTENCY_KEY_REUSED', 'This Idempotency-Key was already used with different AI-tool purchase details.', 409);
            }

            return $this->orderResponse($existing, true);
        }

        $request->attributes->set('public_api_request_hash', $requestHash);
        $request->attributes->set('public_api_idempotency_key', $storedKey);
        $request->attributes->set('public_api_user', $user);

        $guard = Auth::guard();
        $previousGuardUser = $guard->user();
        $previousResolver = $request->getUserResolver();

        $guard->setUser($user);
        $request->setUserResolver(fn () => $user);

        try {
            // Delegate purchase execution to the existing marketplace controller.
            // It owns pricing, wallet/ledger writes, provider routing and polling.
            $response = app(AiToolsController::class)->purchase($request);

            if ($response instanceof JsonResponse) {
                return $response;
            }

            $existing = AiToolOrder::where('user_id', $user->id)
                ->where('idempotency_key', $storedKey)
                ->first();

            if ($existing) {
                return $this->orderResponse($existing, false);
            }

            return $this->error('PURCHASE_NOT_CREATED', 'The AI-tool purchase did not create an order. Check your order history before retrying.', 500);
        } catch (QueryException $exception) {
            // Recover a concurrent request that committed the unique idempotency key.
            $existing = AiToolOrder::where('user_id', $user->id)
                ->where('idempotency_key', $storedKey)
                ->first();

            if ($existing) {
                if (!hash_equals((string) $existing->api_request_hash, $requestHash)) {
                    return $this->error('IDEMPOTENCY_KEY_REUSED', 'This Idempotency-Key was already used with different AI-tool purchase details.', 409);
                }

                return $this->orderResponse($existing, true);
            }

            report($exception);
            return $this->error('PURCHASE_NOT_CREATED', 'The AI-tool purchase could not be created. Check order history before retrying.', 500);
        } finally {
            if ($previousGuardUser) {
                $guard->setUser($previousGuardUser);
            } else {
                $guard->forgetUser();
            }
            $request->setUserResolver($previousResolver);
        }
    }
}
