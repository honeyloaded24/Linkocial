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
    // Return current user details
    Route::get('/user', function (Request $request) {
        return $request->user();
    });

    // Orders API
    Route::post('/orders', [OrderController::class, 'store']);
});

// Public Webhook Routes
// Note: Ensure this route is excluded from VerifyCsrfToken middleware in bootstrap/app.php or app/Http/Middleware/VerifyCsrfToken.php
// Route::post('/webhooks/paystack', [PaymentController::class, 'webhook'])->name('payment.callback');
Route::post('/webhooks/korapay', [PaymentController::class, 'korapayWebhook']);
Route::post('/webhooks/billstack', [PaymentController::class, 'billstackWebhook']);
Route::post('/webhooks/vtu', [\App\Http\Controllers\Api\VtuWebhookController::class, 'handle']);
Route::post('/webhooks/daisysms/{token}', [\App\Http\Controllers\DaisySmsWebhookController::class, 'handle'])
    ->middleware('throttle:120,1');

// Standard SMM Reseller API (v1 & root /api) - Rate Limited & Public
Route::middleware('throttle:api')->group(function () {
    Route::match(['get', 'post', 'options'], '/v1', [App\Http\Controllers\ResellerApiController::class, 'handle'])->name('api.v1');
    Route::match(['get', 'post', 'options'], '/', [App\Http\Controllers\ResellerApiController::class, 'handle'])->name('api.root');
});

// Public Marketing API (v1)
Route::get('/v1/public-stats', [App\Http\Controllers\Api\PublicStatsController::class, 'index'])->name('api.public-stats');
