<?php

use App\Http\Controllers\Api\CustomerVisitIngestionController;
use App\Http\Controllers\Greplio\BundleSocialWebhookController;
use App\Http\Controllers\Greplio\DataForSeoBusinessProfilePingbackController;
use App\Http\Controllers\Greplio\DataForSeoReviewPingbackController;
use App\Http\Controllers\PaymentProviders\CreemController;
use App\Http\Controllers\PaymentProviders\LemonSqueezyController;
use App\Http\Controllers\PaymentProviders\PaddleController;
use App\Http\Controllers\PaymentProviders\PolarController;
use App\Http\Controllers\PaymentProviders\StripeController;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;

RateLimiter::for('customer-data-ingestion', function ($request) {
    $connection = $request->attributes->get('customer_data_connection');
    $key = $connection !== null ? 'customer-data:'.$connection->id : 'customer-data:guest';

    return Limit::perMinute((int) config('services.greplio.customer_data.max_requests_per_minute', 120))->by($key);
});

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| Here is where you can register API routes for your application. These
| routes are loaded by the RouteServiceProvider and all of them will
| be assigned to the "api" middleware group. Make something great!
|
*/

Route::post('/payments-providers/stripe/webhook', [
    StripeController::class,
    'handleWebhook',
])->name('payments-providers.stripe.webhook');

Route::post('/payments-providers/paddle/webhook', [
    PaddleController::class,
    'handleWebhook',
])->name('payments-providers.paddle.webhook');

Route::post('/payments-providers/lemon-squeezy/webhook', [
    LemonSqueezyController::class,
    'handleWebhook',
])->name('payments-providers.lemon-squeezy.webhook');

Route::post('/payments-providers/creem/webhook', [
    CreemController::class,
    'handleWebhook',
])->name('payments-providers.creem.webhook');

Route::post('/payments-providers/polar/webhook', [
    PolarController::class,
    'handleWebhook',
])->name('payments-providers.polar.webhook');

Route::post('/v1/customer-events', CustomerVisitIngestionController::class)
    ->middleware(['customer-data.auth', 'throttle:customer-data-ingestion'])
    ->name('customer-data.ingest');

Route::match(['get', 'post'], '/greplio/dataforseo/reviews/pingback', DataForSeoReviewPingbackController::class)
    ->name('greplio.dataforseo.reviews.pingback');

Route::match(['get', 'post'], '/greplio/dataforseo/business-profiles/pingback', DataForSeoBusinessProfilePingbackController::class)
    ->name('greplio.dataforseo.business-profiles.pingback');

Route::post('/greplio/bundle-social/webhook', BundleSocialWebhookController::class)
    ->name('greplio.bundle-social.webhook');
