<?php

use App\Http\Controllers\Auth\OAuthController;
use App\Http\Controllers\BlogController;
use App\Http\Controllers\BusinessRequestController;
use App\Http\Controllers\ConnectedFreeAuditReportController;
use App\Http\Controllers\EvidenceDownloadController;
use App\Http\Controllers\FreeAuditConnectionController;
use App\Http\Controllers\GoogleBusinessCallbackController;
use App\Http\Controllers\InvitationController;
use App\Http\Controllers\InvoiceController;
use App\Http\Controllers\NotificationPreferenceController;
use App\Http\Controllers\PaymentProviders\PaddleController;
use App\Http\Controllers\ProductCheckoutController;
use App\Http\Controllers\ProspectAccessController;
use App\Http\Controllers\ProspectClaimController;
use App\Http\Controllers\ProspectReportController;
use App\Http\Controllers\ReviewAccessController;
use App\Http\Controllers\ReviewMaterialScanController;
use App\Http\Controllers\ReviewServiceCheckController;
use App\Http\Controllers\RoadmapController;
use App\Http\Controllers\SubscriptionCheckoutController;
use App\Http\Controllers\SubscriptionController;
use App\Http\Middleware\EnsureProspectAccess;
use App\Services\PlanService;
use App\Services\SessionService;
use App\Services\TenantCreationService;
use App\Services\UserDashboardService;
use Illuminate\Foundation\Auth\EmailVerificationRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;

require __DIR__.'/photo.php';

/*
|--------------------------------------------------------------------------
| Web Routes
|--------------------------------------------------------------------------
|
| Here is where you can register web routes for your application. These
| routes are loaded by the RouteServiceProvider and all of them will
| be assigned to the "web" middleware group. Make something great!
|
| If you want the URL to be added to the sitemap, add a "sitemapped" middleware to the route (it has to GET route)
|
*/

Route::get('/', function () {
    return view('home');
})->name('home')->middleware('sitemapped');

Route::get('/r/{uuid}', ReviewMaterialScanController::class)->middleware('throttle:120,1')->name('review-material.scan');

Route::get('/prospect-access', [ProspectAccessController::class, 'show'])->name('prospect-access.show');
Route::post('/prospect-access', [ProspectAccessController::class, 'store'])
    ->middleware('throttle:20,1')
    ->name('prospect-access.store');

Route::get('/free-business-analysis', fn () => view('prospects.index'))
    ->middleware(['throttle:30,1', 'sitemapped', EnsureProspectAccess::class])
    ->name('prospect-analysis.index');

Route::redirect('/free-audit', '/free-business-analysis', 302)->name('free-audit');

Route::post('/free-audit/google/connect', [FreeAuditConnectionController::class, 'connect'])
    ->middleware(['throttle:10,1', EnsureProspectAccess::class])
    ->name('free-audit.google.connect');

Route::get('/free-audit/connect', fn () => view('prospects.connect-entry'))
    ->middleware(['throttle:30,1', EnsureProspectAccess::class])
    ->name('free-audit.connect');

Route::get('/free-audit/google/callback/{state}', [FreeAuditConnectionController::class, 'callback'])
    ->middleware('throttle:20,1')
    ->name('free-audit.google.callback');

Route::get('/free-audit/connected', fn () => view('prospects.connected'))
    ->middleware(['throttle:30,1', EnsureProspectAccess::class])
    ->name('free-audit.connected');

Route::get('/prospect/connect', [ProspectClaimController::class, 'show'])
    ->middleware('auth')
    ->name('prospect-connect.show');

Route::get('/free-audit/connected/{connection}/pdf/{report}', [ConnectedFreeAuditReportController::class, 'pdf'])
    ->middleware('throttle:60,1')
    ->name('free-audit.connected.pdf');

Route::get('/free-audit/activate/{connection}', [ConnectedFreeAuditReportController::class, 'activate'])
    ->middleware('throttle:10,1')
    ->name('free-audit.activate');

Route::get('/evidence/download/{file}', [EvidenceDownloadController::class, 'download'])
    ->middleware('signed')
    ->name('evidence.download');

Route::post('/review-access/{set}/{expires}/{signature}/service-check', ReviewServiceCheckController::class)
    ->where(['set' => '[a-z0-9-]+', 'expires' => '[0-9]+', 'signature' => '[a-f0-9]+'])
    ->middleware('throttle:30,1,service-check')
    ->name('review.service-check');

Route::get('/review-access/{set}/{expires}/{signature}/{path}', ReviewAccessController::class)
    ->where(['set' => '[a-z0-9-]+', 'expires' => '[0-9]+', 'signature' => '[a-f0-9]+', 'path' => '.*'])
    ->middleware('throttle:600,1')
    ->name('review.access');

Route::get('/my-report/{uuid?}', [ProspectReportController::class, 'mine'])
    ->whereUuid('uuid')
    ->middleware(['auth', 'throttle:30,1,my-report'])
    ->name('prospect-reports.mine');

Route::get('/prospect/report/{token}', [ProspectReportController::class, 'show'])
    ->middleware('throttle:60,1')
    ->name('prospect-reports.show');

Route::get('/prospect/report/{token}/download', [ProspectReportController::class, 'download'])
    ->middleware('throttle:20,1,report-download')
    ->name('prospect-reports.download');

Route::post('/prospect/report/{token}/service-check', [ProspectReportController::class, 'serviceCheck'])
    ->middleware('throttle:20,1,report-service-check')
    ->name('prospect-reports.service-check');

Route::get('/prospect/report/{token}/pdf', [ProspectReportController::class, 'pdf'])
    ->middleware('throttle:60,1')
    ->name('prospect-reports.pdf');

Route::post('/prospect/report/{token}/continue', [ProspectReportController::class, 'beginConversion'])
    ->middleware('throttle:10,1')
    ->name('prospect-reports.convert');

Route::get('/dashboard', function (UserDashboardService $dashboardService) {
    return redirect($dashboardService->getUserDashboardUrl(Auth::user()));
})->name('dashboard')->middleware('auth');

Route::get('/dashboard/{tenant:uuid}/google-callback', GoogleBusinessCallbackController::class)
    ->middleware('auth')
    ->name('onboarding.google.callback');

Route::get('/request/{requestUuid}/{recipientUuid}', [BusinessRequestController::class, 'show'])
    ->middleware('signed')
    ->name('business-requests.show');

Route::post('/request/{requestUuid}/{recipientUuid}', [BusinessRequestController::class, 'submit'])
    ->middleware(['signed', 'throttle:10,1'])
    ->name('business-requests.submit');

Route::get('/notification-preferences/business-requests/{user}', [NotificationPreferenceController::class, 'show'])
    ->middleware('signed')
    ->name('notification-preferences.business-requests.show');

Route::post('/notification-preferences/business-requests/{user}', [NotificationPreferenceController::class, 'update'])
    ->middleware(['signed', 'throttle:10,1'])
    ->name('notification-preferences.business-requests.update');

Auth::routes();

Route::get('/plan/start', function (
    TenantCreationService $tenantCreationService,
    SessionService $sessionService,
    PlanService $planService,
) {
    if ($planService->getDefaultProduct() !== null) {
        if (! auth()->check()) {
            $sessionService->setCreateTenantForFreePlanUser(true);
        } else {
            $tenantCreationService->createTenantForFreePlanUser(auth()->user());
        }
    }

    // A signed-in visitor has no registration to do; their report is on the connect page.
    if (auth()->check() && filled(session('prospect_conversion.report_uuid'))) {
        return redirect()->route('prospect-connect.show');
    }

    return redirect()->route('register');
})->name('plan.start');

Route::get('/email/verify', function () {
    return view('auth.verify');
})->middleware('auth')->name('verification.notice');

Route::get('/email/verify/{id}/{hash}', function (EmailVerificationRequest $request) {
    $request->fulfill();

    $user = $request->user();
    if ($user->hasVerifiedEmail()) {
        return redirect()->route('registration.thank-you');
    }

    return redirect('/');
})->middleware(['auth', 'signed'])->name('verification.verify');

Route::get('/phone/verify', function () {
    return view('verify.sms-verification');
})->name('user.phone-verify')
    ->middleware('auth');

Route::get('/phone/verified', function () {
    return view('verify.sms-verification-success');
})->name('user.phone-verified')
    ->middleware('auth');

Route::post('/email/verification-notification', function (Request $request) {
    $request->user()->sendEmailVerificationNotification();

    return back()->with('sent');
})->middleware(['auth', 'throttle:6,1'])->name('verification.send');

Route::get('/registration/thank-you', function () {
    return view('auth.thank-you');
})->middleware('auth')->name('registration.thank-you');

Route::get('/auth/{provider}/redirect', [OAuthController::class, 'redirect'])
    ->where('provider', 'google|github|facebook|twitter-oauth-2|linkedin-openid|bitbucket|gitlab')
    ->name('auth.oauth.redirect');

Route::get('/auth/{provider}/callback', [OAuthController::class, 'callback'])
    ->where('provider', 'google|github|facebook|twitter-oauth-2|linkedin-openid|bitbucket|gitlab')
    ->name('auth.oauth.callback');

Route::get('/checkout/plan/{planSlug}', [
    SubscriptionCheckoutController::class,
    'subscriptionCheckout',
])->name('checkout.subscription');

Route::get('/checkout/convert-subscription/{subscriptionUuid}', [
    SubscriptionCheckoutController::class,
    'convertLocalSubscriptionCheckout',
])->name('checkout.convert-local-subscription');

Route::get('/already-subscribed', function () {
    return view('checkout.already-subscribed');
})->name('checkout.subscription.already-subscribed');

Route::get('/checkout/subscription/success', [
    SubscriptionCheckoutController::class,
    'subscriptionCheckoutSuccess',
])->name('checkout.subscription.success')->middleware('auth');

Route::get('/checkout/convert-subscription-success', [
    SubscriptionCheckoutController::class,
    'convertLocalSubscriptionCheckoutSuccess',
])->name('checkout.convert-local-subscription.success')->middleware('auth');

Route::get('/payment-provider/paddle/payment-link', [
    PaddleController::class,
    'paymentLink',
])->name('payment-link.paddle');

Route::get('/subscription/{subscriptionUuid}/change-plan/{planSlug}/tenant/{tenantUuid}', [
    SubscriptionController::class,
    'changePlan',
])->name('subscription.change-plan')->middleware('auth');

Route::post('/subscription/{subscriptionUuid}/change-plan/{planSlug}/tenant/{tenantUuid}', [
    SubscriptionController::class,
    'changePlan',
])->name('subscription.change-plan.post')->middleware('auth');

Route::get('/subscription/change-plan-thank-you', [
    SubscriptionController::class,
    'success',
])->name('subscription.change-plan.thank-you')->middleware('auth');

// blog
Route::controller(BlogController::class)
    ->prefix('/blog')
    ->group(function () {
        Route::get('/', 'all')->name('blog')->middleware('sitemapped');
        Route::get('/category/{slug}', 'category')->name('blog.category');
        Route::get('/{slug}', 'view')->name('blog.view');
    });

Route::get('/terms-of-service', function () {
    return view('pages.terms-of-service');
})->name('terms-of-service')->middleware('sitemapped');

Route::get('/privacy-policy', function () {
    return view('pages.privacy-policy');
})->name('privacy-policy')->middleware('sitemapped');

// Product checkout routes

Route::get('/buy/product/{productSlug}/{quantity?}', [
    ProductCheckoutController::class,
    'addToCart',
])->name('buy.product');

Route::get('/checkout/product', [
    ProductCheckoutController::class,
    'productCheckout',
])->name('checkout.product');

Route::get('/checkout/product/success', [
    ProductCheckoutController::class,
    'productCheckoutSuccess',
])->name('checkout.product.success')->middleware('auth');

// roadmap

Route::controller(RoadmapController::class)
    ->prefix('/roadmap')
    ->group(function () {
        Route::get('/', 'index')->name('roadmap');
        Route::get('/i/{itemSlug}', 'viewItem')->name('roadmap.viewItem');
        Route::get('/suggest', 'suggest')->name('roadmap.suggest')->middleware('auth');
    });

// Invitations

Route::get('/invitations', [
    InvitationController::class,
    'index',
])->name('invitations');

// Invoice

Route::controller(InvoiceController::class)
    ->prefix('/invoice')
    ->group(function () {
        Route::get('/generate/{transactionUuid}', 'generate')->name('invoice.generate');
        Route::get('/preview', 'preview')->name('invoice.preview');
    });
