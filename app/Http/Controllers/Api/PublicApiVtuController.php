<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Controllers\VtuController;
use App\Models\VtuOrder;
use App\Models\User;
use App\Services\VtuCableService;
use App\Services\VtuDataService;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Validator;

class PublicApiVtuController extends Controller
{
    private function user(Request $request): User
    {
        return $request->attributes->get('public_api_user');
    }

    private function error(string $code, string $message, int $status, array $details = []): JsonResponse
    {
        $error = ['code' => $code, 'message' => $message];
        if ($details !== []) {
            $error['details'] = $details;
        }

        return response()->json(['success' => false, 'error' => $error], $status)
            ->header('Cache-Control', 'no-store');
    }

    private function orderData(VtuOrder $order): array
    {
        return [
            'id' => (int) $order->id,
            'service_type' => (string) $order->service_type,
            'network' => (string) $order->network,
            'recipient' => (string) $order->phone_or_meter,
            'plan_or_amount' => $order->plan_or_amount,
            'charge' => number_format((float) $order->cost, 2, '.', ''),
            'currency' => 'NGN',
            'status' => (string) $order->status,
            'created_at' => $order->created_at,
        ];
    }

    private function orderResponse(VtuOrder $order, bool $replayed): JsonResponse
    {
        $data = [
            'order' => $this->orderData($order),
            'idempotency_replayed' => $replayed,
        ];

        if (in_array($order->status, ['processing', 'pending', 'unresolved'], true)) {
            $providerResponse = json_decode((string) $order->api_response, true) ?: [];
            $data['provider_outcome'] = !empty($providerResponse['ambiguous'])
                ? 'verification_required'
                : 'processing';

            return response()->json(['success' => true, 'data' => $data], 202)
                ->header('Cache-Control', 'no-store');
        }

        if ($order->status === 'completed') {
            return response()->json(['success' => true, 'data' => $data], 202)
                ->header('Cache-Control', 'no-store');
        }

        if (in_array($order->status, ['refunded', 'failed'], true)) {
            return $this->error('PROVIDER_REJECTED', 'The provider confirmed that this VTU purchase was not completed. The order has been reconciled.', 422, [
                'order' => $this->orderData($order),
            ]);
        }

        return response()->json(['success' => true, 'data' => $data], 202)
            ->header('Cache-Control', 'no-store');
    }

    private function withApiUser(Request $request, callable $callback): mixed
    {
        $guard = Auth::guard();
        $previousUser = $guard->user();
        $guard->setUser($this->user($request));

        try {
            return $callback(app(VtuController::class));
        } finally {
            if ($previousUser) {
                $guard->setUser($previousUser);
            } else {
                $guard->forgetUser();
            }
        }
    }

    public function purchase(Request $request): JsonResponse
    {
        $key = trim((string) $request->header('Idempotency-Key', ''));
        if (!preg_match('/^[A-Za-z0-9._:-]{8,128}$/D', $key)) {
            return $this->error('IDEMPOTENCY_KEY_REQUIRED', 'Send a unique Idempotency-Key header containing 8 to 128 letters, numbers, dots, underscores, colons or hyphens.', 422);
        }

        $type = strtolower(trim((string) $request->input('service_type', '')));
        $rules = match ($type) {
            'airtime' => [
                'network' => ['required', 'integer', 'min:1'],
                'phone' => ['required', 'string', 'min:10', 'max:20'],
                'amount' => ['required', 'numeric', 'min:50', 'max:1000000'],
            ],
            'data' => [
                'network' => ['required', 'integer', 'min:1'],
                'phone' => ['required', 'string', 'min:10', 'max:20'],
                'plan' => ['required', 'integer', 'min:1'],
            ],
            'electricity' => [
                'disco' => ['required', 'string', 'max:100'],
                'meter_number' => ['required', 'string', 'min:6', 'max:40'],
                'meter_type' => ['required', 'in:Prepaid,Postpaid,prepaid,postpaid'],
                'amount' => ['required', 'numeric', 'min:500', 'max:1000000'],
                'phone' => ['required', 'string', 'min:10', 'max:20'],
            ],
            'cable' => [
                'cablename' => ['required', 'string', 'max:100'],
                'cableplan' => ['required', 'string', 'max:100'],
                'smart_card_number' => ['required', 'string', 'min:6', 'max:40'],
            ],
            default => [],
        };

        if ($rules === []) {
            return $this->error('INVALID_SERVICE_TYPE', 'service_type must be airtime, data, electricity or cable.', 422);
        }

        $validator = Validator::make($request->all(), $rules);
        if ($validator->fails()) {
            return $this->error('VALIDATION_ERROR', 'The VTU purchase details are invalid.', 422, [
                'fields' => $validator->errors(),
            ]);
        }

        $user = $this->user($request);
        $payload = $request->only(array_keys($rules));
        $payload['service_type'] = $type;
        ksort($payload);
        $hash = hash('sha256', json_encode($payload, JSON_UNESCAPED_SLASHES));

        $existing = VtuOrder::where('user_id', $user->id)
            ->where('api_idempotency_key', $key)
            ->first();

        if ($existing) {
            if (!hash_equals((string) $existing->api_request_hash, $hash)) {
                return $this->error('IDEMPOTENCY_KEY_REUSED', 'This Idempotency-Key was already used with different VTU purchase details.', 409);
            }

            return $this->orderResponse($existing, true);
        }

        $expectedCharge = null;
        $method = null;

        if ($type === 'airtime') {
            $markup = (float) \App\Models\Setting::get('markup_vtu_airtime', 0);
            $expectedCharge = round((float) $request->input('amount') * (1 + ($markup / 100)), 2);
            $method = 'purchaseAirtime';
        } elseif ($type === 'data') {
            $price = VtuDataService::getCustomerPrice($request->input('network'), $request->input('plan'));
            if ($price === null || !is_finite($price) || $price <= 0) {
                return $this->error('PRODUCT_UNAVAILABLE', 'The selected data plan is unavailable. Refresh the catalogue and select a valid plan.', 404);
            }
            $expectedCharge = round($price, 2);
            $request->merge(['amount' => $expectedCharge]);
            $method = 'purchaseData';
        } elseif ($type === 'electricity') {
            try {
                app(\App\Services\GongozconceptApi::class)->resolveDiscoDetails($request->input('disco'));
            } catch (\InvalidArgumentException $exception) {
                return $this->error('INVALID_PRODUCT', 'Select a supported electricity distribution company.', 422);
            }
            $markup = (float) \App\Models\Setting::get('markup_vtu_electricity', 0);
            $expectedCharge = round((float) $request->input('amount') * (1 + ($markup / 100)), 2);
            $method = 'purchaseElectricity';
        } else {
            $price = VtuCableService::getCustomerPrice($request->input('cablename'), $request->input('cableplan'));
            if ($price === null || !is_finite((float) $price) || (float) $price <= 0) {
                return $this->error('PRODUCT_UNAVAILABLE', 'The selected cable package is unavailable. Refresh the catalogue and select a valid package.', 404);
            }
            $expectedCharge = round((float) $price, 2);
            $method = 'purchaseCable';
        }

        if (!is_finite((float) $expectedCharge) || $expectedCharge <= 0) {
            return $this->error('INVALID_PRICE', 'The selected VTU product cannot currently be purchased.', 422);
        }

        if ((float) $user->balance < $expectedCharge) {
            return $this->error('INSUFFICIENT_BALANCE', 'Your wallet balance is insufficient for this purchase.', 402, [
                'required' => number_format($expectedCharge, 2, '.', ''),
                'currency' => 'NGN',
            ]);
        }

        $request->attributes->set('public_api_idempotency_key', $key);
        $request->attributes->set('public_api_request_hash', $hash);

        $request->merge(['service_type' => $type]);
        $response = $this->withApiUser($request, fn ($controller) => $controller->{$method}($request));

        $order = VtuOrder::where('user_id', $user->id)
            ->where('api_idempotency_key', $key)
            ->first();

        if (!$order) {
            $freshUser = User::find($user->id);
            if ($freshUser && (float) $freshUser->balance < $expectedCharge) {
                return $this->error('INSUFFICIENT_BALANCE', 'Your wallet balance is insufficient for this purchase.', 402, [
                    'required' => number_format($expectedCharge, 2, '.', ''),
                    'currency' => 'NGN',
                ]);
            }

            return $this->error('PURCHASE_NOT_CREATED', 'The VTU purchase could not be started. No order was created; you may retry with the same Idempotency-Key.', 422);
        }

        if (!hash_equals((string) $order->api_request_hash, $hash)) {
            return $this->error('IDEMPOTENCY_KEY_REUSED', 'This Idempotency-Key was already used with different VTU purchase details.', 409);
        }

        return $this->orderResponse($order, false);
    }
}
