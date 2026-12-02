<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Services\SmsPoolService;
use App\Services\GrizzlySmsService;
use App\Services\SmsBowerService;
use App\Services\DaisySmsService;
use App\Models\VirtualNumberOrder;
use App\Models\Transaction;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

class VirtualNumberController extends Controller
{
    protected SmsPoolService $smspool;
    protected GrizzlySmsService $grizzly;
    protected SmsBowerService $smsbower;
    protected DaisySmsService $daisysms;

    public function __construct(SmsPoolService $smspool, GrizzlySmsService $grizzly, SmsBowerService $smsbower, DaisySmsService $daisysms)
    {
        $this->smspool = $smspool;
        $this->grizzly = $grizzly;
        $this->smsbower = $smsbower;
        $this->daisysms = $daisysms;
    }

    protected function isDaisyService(string $server, string $country, string $product): bool
    {
        if ($server !== 'server4' || !isset(DaisySmsService::SUPPORTED_COUNTRIES[$country]) || $product === '') {
            return false;
        }

        try {
            return collect($this->daisysms->getPricesForCountry($country))
                ->contains(fn ($row) => (string) ($row['service'] ?? '') === $product);
        } catch (\Throwable $e) {
            Log::warning('DaisySMS live service validation failed.', [
                'country' => $country,
                'service' => $product,
                'error' => $e->getMessage(),
            ]);
            return false;
        }
    }

    protected function getOrderProvider(VirtualNumberOrder $order)
    {
        if (($order->provider_key ?? null) === 'daisysms') return $this->daisysms;
        if (($order->provider_key ?? null) === 'smsbower') return $this->smsbower;
        return $this->getProvider($order->server ?? 'server1');
    }

    /**
     * Get the service provider instance based on server key ('server1' = SMSPool, 'server2' = Grizzly SMS).
     */
    protected function getProvider(string $server = 'server1')
    {
        return match ($server) {
            'server2' => $this->grizzly,
            'server3' => $this->smsbower,
            'server4' => $this->daisysms,
            default => $this->smspool,
        };
    }

    /**
     * Save a provider-confirmed activation using only columns available in this
     * database. Optional metadata migrations must not invalidate a real purchase.
     */
    protected function persistConfirmedActivation(VirtualNumberOrder $order, array $attributes): VirtualNumberOrder
    {
        $columns = array_flip(Schema::getColumnListing($order->getTable()));
        $order->forceFill(array_intersect_key($attributes, $columns));
        $order->save();

        return $order->fresh();
    }

    /**
     * Recover Grizzly activations whose purchase response was lost.
     *
     * We only attach an activation when there is exactly one unclaimed provider
     * activation matching service, country, and a narrow creation-time window.
     * Ambiguous matches remain unresolved; they are never guessed or refunded.
     */
    protected function reconcileGrizzlyUnresolvedOrders(int $userId): void
    {
        $attempts = VirtualNumberOrder::where('user_id', $userId)
            ->where('server', 'server2')
            ->where('status', 'unresolved')
            ->where(function ($query) {
                $query->whereNull('phone_number')->orWhereIn('phone_number', ['', 'PENDING']);
            })
            ->orderBy('created_at')
            ->get()
            ->filter(fn ($order) => str_starts_with((string) $order->api_order_id, 'ATT_')
                && !empty($order->product));

        if ($attempts->isEmpty()) {
            return;
        }

        try {
            $activations = $this->grizzly->getActiveActivations();
        } catch (\Throwable $e) {
            Log::warning('Grizzly unresolved purchase reconciliation could not load active activations.', [
                'user_id' => $userId,
                'error' => $e->getMessage(),
            ]);
            return;
        }

        $countryPrefixes = [];
        try {
            foreach ($this->grizzly->getCountries() as $countryRow) {
                $countryId = (string) ($countryRow['ID'] ?? '');
                $prefix = (string) ($countryRow['cc'] ?? '');
                if ($countryId !== '' && $prefix !== '') {
                    $countryPrefixes[$countryId] = $prefix;
                }
            }
        } catch (\Throwable $e) {
            Log::notice('Grizzly country list unavailable while reconciling activations; matching by service and time only.', [
                'user_id' => $userId,
                'error' => $e->getMessage(),
            ]);
        }

        $claimedIds = VirtualNumberOrder::where('server', 'server2')
            ->whereNotNull('api_order_id')
            ->pluck('api_order_id')
            ->map(fn ($id) => (string) $id)
            ->all();

        foreach ($attempts as $attempt) {
            $attemptTime = $attempt->created_at;
            if (!$attemptTime) {
                continue;
            }

            $matches = collect($activations)->filter(function ($activation) use ($attempt, $attemptTime, $claimedIds, $countryPrefixes) {
                $activationId = (string) ($activation['activationId'] ?? $activation['id'] ?? '');
                $phone = trim((string) ($activation['phoneNumber'] ?? $activation['phone'] ?? ''));
                $serviceCode = (string) ($activation['serviceCode'] ?? $activation['service'] ?? '');
                $countryCode = (string) ($activation['countryCode'] ?? $activation['country'] ?? '');
                $activationTime = $activation['activationTime'] ?? $activation['createdAt'] ?? null;

                if ($activationId === '' || $phone === '' || in_array($activationId, $claimedIds, true) || $serviceCode === '' || !$activationTime) {
                    return false;
                }

                if (strcasecmp($this->grizzly->getServiceName($serviceCode), (string) $attempt->product) !== 0) {
                    return false;
                }

                $expectedCountryPrefix = $countryPrefixes[(string) $attempt->country] ?? '';
                if ($countryCode !== '' && $countryCode !== (string) $attempt->country
                    && ($expectedCountryPrefix === '' || $countryCode !== $expectedCountryPrefix)) {
                    return false;
                }

                try {
                    $providerTime = \Illuminate\Support\Carbon::parse($activationTime);
                } catch (\Throwable $e) {
                    return false;
                }

                return $providerTime->between(
                    $attemptTime->copy()->subMinutes(2),
                    $attemptTime->copy()->addMinutes(5)
                );
            })->values();

            if ($matches->count() !== 1) {
                continue;
            }

            $activation = $matches->first();
            $activationId = (string) ($activation['activationId'] ?? $activation['id']);
            $phone = trim((string) ($activation['phoneNumber'] ?? $activation['phone']));
            if (!str_starts_with($phone, '+')) {
                $digits = preg_replace('/\D+/', '', $phone);
                $prefix = $countryPrefixes[(string) $attempt->country]
                    ?? (string) ($activation['countryCode'] ?? '');
                if ($prefix !== '' && !str_starts_with($digits, $prefix)) {
                    $digits = $prefix . $digits;
                }
                $phone = '+' . $digits;
            }
            $smsCode = $activation['smsCode'] ?? null;
            if (is_array($smsCode)) {
                $smsCode = implode(', ', array_filter($smsCode));
            }

            DB::transaction(function () use ($attempt, $activationId, $phone, $activation, $smsCode) {
                $lockedOrder = VirtualNumberOrder::whereKey($attempt->id)->lockForUpdate()->first();
                if (!$lockedOrder || $lockedOrder->status !== 'unresolved'
                    || !str_starts_with((string) $lockedOrder->api_order_id, 'ATT_')) {
                    return;
                }

                $updates = [
                    'api_order_id' => $activationId,
                    'phone_number' => $phone,
                    'provider_cost' => (float) ($activation['activationCost'] ?? $lockedOrder->provider_cost ?? 0),
                    'status' => 'pending',
                    'sms_text' => null,
                ];

                if (is_string($smsCode) && trim($smsCode) !== '') {
                    $updates['sms_code'] = trim($smsCode);
                    $updates['status'] = 'received';
                }
                if (!empty($activation['smsText'])) {
                    $smsText = $activation['smsText'];
                    $updates['sms_text'] = is_array($smsText) ? implode("\\n", $smsText) : (string) $smsText;
                }

                $lockedOrder->update($updates);
            });

            $claimedIds[] = $activationId;
            Log::info('Recovered Grizzly activation after an interrupted purchase response.', [
                'user_id' => $userId,
                'order_id' => $attempt->id,
                'activation_id' => $activationId,
            ]);
        }
    }

    /**
     * Show the main Virtual Numbers purchasing interface.
     */
    public function index()
    {
        $activeOrders = VirtualNumberOrder::where('user_id', Auth::id())
            ->where(function ($query) {
                $query->where('status', 'pending')
                      ->orWhere('status', 'unresolved')
                      ->orWhere(function ($q) {
                          $q->where('status', 'received')
                            ->where('created_at', '>=', now()->subMinutes(20));
                      });
            })
            ->orderBy('created_at', 'desc')
            ->get();

        $server3Enabled = !empty(\\App\\Models\\Setting::get('smsbower_api_key'));
        $server4Enabled = !empty(\\App\\Models\\Setting::get('daisysms_api_key'));

        return view('services.virtual_numbers', compact('activeOrders', 'server3Enabled', 'server4Enabled'));
    }

    /**
     * Show dedicated virtual numbers history/archive page.
     */
    public function history()
    {
        $orders = VirtualNumberOrder::where('user_id', Auth::id())
            ->orderBy('created_at', 'desc')
            ->paginate(15);

        return view('services.virtual_numbers_history', compact('orders'));
    }

    /**
     * API: Get cached countries list (supports Server 1: SMSPool, Server 2: Grizzly SMS).
     */
    public function getCountries(Request $request)
    {
        $server = $request->query('server', 'server1');
        // Version the SMSPool key so deployment bypasses any existing 24-hour cache immediately.
        $cacheKey = match ($server) { 'server2' => 'grizzly_countries', 'server3' => 'smsbower_countries', 'server4' => 'daisysms_countries', default => 'smspool_countries_v2' };

        if ($server === 'server2') {
            $freshKey = 'grizzly_countries_live_v2';
            $staleKey = 'grizzly_countries_live_v2_stale';
            $cachedCountries = Cache::get($freshKey);
            if (is_array($cachedCountries) && !empty($cachedCountries)) {
                return response()->json($cachedCountries);
            }

            try {
                $countries = $this->grizzly->getCountries();
                if (!empty($countries)) {
                    Cache::put($freshKey, $countries, now()->addMinutes(5));
                    Cache::put($staleKey, $countries, now()->addHours(12));
                    return response()->json($countries);
                }
            } catch (\\Throwable $e) {
                Log::warning('Grizzly Server 2 country catalogue refresh failed; using last known good catalogue.', ['error' => $e->getMessage()]);
            }
            return response()->json(Cache::get($staleKey, []));
        }
        if ($server === 'server4') {
            if (empty(\\App\\Models\\Setting::get('daisysms_api_key'))) {
                return response()->json([]);
            }

            try {
                $countries = Cache::remember(
                    'daisysms_countries_live_v2',
                    now()->addMinutes(5),
                    fn () => $this->daisysms->getAvailableCountries()
                );
                if (!empty($countries)) {
                    Cache::put('daisysms_countries_live_v2_stale', $countries, now()->addHours(12));
                }
                return response()->json($countries);
            } catch (\\Throwable $e) {
                Log::warning('DaisySMS Server 4 country catalogue failed.', ['error' => $e->getMessage()]);
                return response()->json(Cache::get('daisysms_countries_live_v2_stale', []));
            }
        }

        $cached = Cache::get($cacheKey);
        if ($cached && is_array($cached) && !empty($cached)) {
            if ($server === 'server3') {
                $cached = $this->ensureSmsBowerCoreCountries($cached);
                Cache::put($cacheKey, $cached, 86400);
            }
            return response()->json($cached);
        }

        try {
            $data = $this->getProvider($server)->getCountries();
            if ($server === 'server3') {
                $data = $this->ensureSmsBowerCoreCountries($data);
            }
            if (!empty($data) && is_array($data)) {
                Cache::put($cacheKey, $data, $server === 'server1' ? now()->addHours(5) : 86400);
            }
            return response()->json($data ?: []);
        } catch (\\Exception $e) {
            Log::error("Virtual numbers getCountries failed for {$server}: " . $e->getMessage());
            return response()->json([]);
        }
    }

    /**
     * SMSBower's documented country IDs include United Kingdom (16) and
     * United States (187). Keep these selectable even when an account's
     * country response/cache omits a row temporarily.
     */
    protected function ensureSmsBowerCoreCountries(array $countries): array
    {
        $required = [
            ['ID' => '16', 'name' => 'United Kingdom', 'cc' => '44'],
            ['ID' => DaisySmsService::USA_COUNTRY_ID, 'name' => 'United States', 'cc' => '1'],
        ];

        $existingIds = array_map(
            fn ($row) => (string) ($row['ID'] ?? $row['id'] ?? ''),
            $countries
        );

        foreach ($required as $country) {
            if (!in_array($country['ID'], $existingIds, true)) {
                $countries[] = $country;
            }
        }

        return $countries;
    }

    // Remaining controller content is preserved in the repository file.
}
