<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\OrderController;
use App\Http\Controllers\PaymentController;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
*/

// Protected API routes
Route::middleware(['auth:sanctum', 'verified'])->group(function () {
    Route::get('/user', function (Request $request) {
        return $request->user();
    });

    Route::post('/orders', [OrderController::class, 'store']);
});

// Public Webhook Routes
Route::post('/webhooks/korapay', [PaymentController::class, 'korapayWebhook']);
Route::post('/webhooks/billstack', [PaymentController::class, 'billstackWebhook']);
Route::post('/webhooks/vtu', [\App\Http\Controllers\Api\VtuWebhookController::class, 'handle']);
Route::post('/webhooks/daisysms/{token}', [\App\Http\Controllers\DaisySmsWebhookController::class, 'handle'])
    ->middleware('throttle:120,1');

// Retire the legacy SMM reseller protocol. Keep explicit 410 responses so
// integrations receive a clear migration signal instead of a redirect or HTML page.
$legacyApiRetired = static fn () => response()->json([
    'success' => false,
    'error' => [
        'code' => 'API_VERSION_RETIRED',
        'message' => 'The legacy SMM reseller API has been retired. Use the unified Linkocial API at /api/v2.',
        'migration' => 'https://github.com/honeyloaded24/Linkocial/blob/main/docs/public-api-v2.md',
    ],
], 410);

Route::match(['get', 'post', 'options'], '/', $legacyApiRetired)->name('api.legacy-root-retired');
Route::match(['get', 'post', 'options'], '/v1', $legacyApiRetired)->name('api.legacy-v1-retired');

// Unified Linkocial Public API v2.
Route::prefix('v2')->middleware(['throttle:api', \App\Http\Middleware\AuthenticatePublicApi::class])->group(function () {
    Route::get('/', [\App\Http\Controllers\Api\PublicApiV2Controller::class, 'index']);
    Route::get('/account', [\App\Http\Controllers\Api\PublicApiV2Controller::class, 'account']);
    Route::get('/wallet', [\App\Http\Controllers\Api\PublicApiV2Controller::class, 'wallet']);
    Route::get('/wallet/transactions', [\App\Http\Controllers\Api\PublicApiV2Controller::class, 'transactions']);
    Route::get('/catalog/smm', [\App\Http\Controllers\Api\PublicApiV2Controller::class, 'smmServices']);
    Route::get('/catalog/digital-logs', [\App\Http\Controllers\Api\PublicApiV2Controller::class, 'digitalLogs']);
    Route::get('/catalog/ai-tools', [\App\Http\Controllers\Api\PublicApiV2Controller::class, 'aiTools']);
    Route::get('/catalog/data-plans', [\App\Http\Controllers\Api\PublicApiV2Controller::class, 'dataPlans']);
    Route::get('/catalog/virtual-numbers/countries', [\App\Http\Controllers\Api\PublicApiV2Controller::class, 'virtualNumberCountries']);
    Route::get('/catalog/virtual-numbers/products', [\App\Http\Controllers\Api\PublicApiV2Controller::class, 'virtualNumberProducts']);
    Route::get('/catalog/virtual-numbers/quote', [\App\Http\Controllers\Api\PublicApiV2Controller::class, 'virtualNumberQuote']);
    Route::post('/orders/virtual-numbers', [\App\Http\Controllers\Api\PublicApiV2Controller::class, 'createVirtualNumberOrder']);
    Route::post('/orders/vtu', [\App\Http\Controllers\Api\PublicApiVtuController::class, 'purchase']);
    Route::post('/orders/digital-logs', [\App\Http\Controllers\Api\PublicApiDigitalLogController::class, 'purchase']);
    Route::post('/orders/ai-tools', [\App\Http\Controllers\Api\PublicApiAiToolController::class, 'purchase']);
    Route::post('/orders/smm', [\App\Http\Controllers\Api\PublicApiV2Controller::class, 'createSmmOrder']);
    Route::get('/orders/smm', [\App\Http\Controllers\Api\PublicApiV2Controller::class, 'smmOrders']);
    Route::get('/orders/virtual-numbers', [\App\Http\Controllers\Api\PublicApiV2Controller::class, 'virtualNumberOrders']);
    Route::get('/orders/vtu', [\App\Http\Controllers\Api\PublicApiV2Controller::class, 'vtuOrders']);
    Route::get('/orders/digital-logs', [\App\Http\Controllers\Api\PublicApiV2Controller::class, 'logOrders']);
    Route::get('/orders/ai-tools', [\App\Http\Controllers\Api\PublicApiV2Controller::class, 'aiToolOrders']);
});

// Separate public marketing statistics endpoint; this is not the retired reseller API.
Route::get('/v1/public-stats', [App\Http\Controllers\Api\PublicStatsController::class, 'index'])
    ->name('api.public-stats');
