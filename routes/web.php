<?php

use App\Http\Controllers\Auth\OAuthController;
use App\Http\Controllers\BlogController;
use App\Http\Controllers\Greplio\AdvancedMonitoringJsonController;
use App\Http\Controllers\Greplio\ContentIdeasArchiveDownloadController;
use App\Http\Controllers\Greplio\CustomerIssueArchiveDownloadController;
use App\Http\Controllers\Greplio\DashboardArchiveDownloadController;
use App\Http\Controllers\Greplio\GoogleProfileManagerArchiveDownloadController;
use App\Http\Controllers\Greplio\LocalVisibilityActionManagerArchiveDownloadController;
use App\Http\Controllers\Greplio\LocalVisibilityArchiveDownloadController;
use App\Http\Controllers\Greplio\MarketingBundleSocialWebhookController;
use App\Http\Controllers\Greplio\NtfyMobileAppController;
use App\Http\Controllers\Greplio\ReportabilityArchiveDownloadController;
use App\Http\Controllers\Greplio\ReportsArchiveDownloadController;
use App\Http\Controllers\Greplio\ReviewGrowthArchiveDownloadController;
use App\Http\Controllers\Greplio\ReviewReplyApprovalMagicLinkController;
use App\Http\Controllers\Greplio\ReviewReplyForensicArchiveDownloadController;
use App\Http\Controllers\Greplio\ReviewReplyLiveArchiveDownloadController;
use App\Http\Controllers\Greplio\ReviewRequestAssetScanController;
use App\Http\Controllers\Greplio\ReviewRequestCampaignLeadImportController;
use App\Http\Controllers\Greplio\ReviewRequestOptOutController;
use App\Http\Controllers\Greplio\ReviewRequestTrackedLinkController;
use App\Http\Controllers\Greplio\ReviewRequestTwilioStopWebhookController;
use App\Http\Controllers\Greplio\Step20CGptImage2VisualReviewController;
use App\Http\Controllers\Greplio\Step20CHumanFirstVisualReviewController;
use App\Http\Controllers\Greplio\Step20CRealMultiLocationPilotReviewController;
use App\Http\Controllers\Greplio\Step20DTruthConstrainedVisualReviewController;
use App\Http\Controllers\Greplio\Step20ESemanticHookVisualReviewController;
use App\Http\Controllers\Greplio\Step20FRealRunReviewController;
use App\Http\Controllers\Greplio\Step20GPremiumAbstractReviewController;
use App\Http\Controllers\Greplio\Step20ISimplePromptReviewController;
use App\Http\Controllers\Greplio\Step20KSafeVisualFocusReviewController;
use App\Http\Controllers\Greplio\Step20LSanitizedFullMeaningReviewController;
use App\Http\Controllers\Greplio\Step20M1ConsumerSideReviewController;
use App\Http\Controllers\Greplio\Step20M2PrimaryThemeReviewController;
use App\Http\Controllers\Greplio\Step20M3ThemeFirstReviewController;
use App\Http\Controllers\Greplio\Step20MCategoryPostThemeReviewController;
use App\Http\Controllers\Greplio\Step20NProductionReviewController;
use App\Http\Controllers\Greplio\Step24A1DashboardClarityReviewController;
use App\Http\Controllers\Greplio\Step24A21MetricReconciliationReviewController;
use App\Http\Controllers\Greplio\Step24A2ReputationIntelligenceReviewController;
use App\Http\Controllers\Greplio\Step24AExecutiveDashboardReviewController;
use App\Http\Controllers\Greplio\WebPushSubscriptionController;
use App\Http\Controllers\InvitationController;
use App\Http\Controllers\InvoiceController;
use App\Http\Controllers\PaymentProviders\PaddleController;
use App\Http\Controllers\ProductCheckoutController;
use App\Http\Controllers\RoadmapController;
use App\Http\Controllers\SubscriptionCheckoutController;
use App\Http\Controllers\SubscriptionController;
use App\Models\Plan;
use App\Services\PlanService;
use App\Services\SessionService;
use App\Services\TenantCreationService;
use App\Services\UserDashboardService;
use Illuminate\Foundation\Auth\EmailVerificationRequest;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ValidateSignature;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;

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
    return view('greplio.marketing.home');
})->name('home')->middleware('sitemapped');

/*
 * Step 44 — real public pricing page for the paid pilot (manual invoicing).
 */
Route::get('/pricing', function () {
    /*
     * Step 44A — the pilot price line is read from the canonical plan catalogue
     * (Lemon Squeezy is the billing source of truth), never hardcoded here.
     */
    $price = Plan::query()
        ->where('slug', 'greplio-starter-monthly')
        ->with('prices')
        ->first()
        ?->prices
        ?->first()
        ?->price;

    return view('greplio.marketing.pricing', [
        'starterPrice' => is_numeric($price) ? '$'.number_format(((int) $price) / 100, 0) : null,
    ]);
})->name('pricing')->middleware('sitemapped');

Route::get('/review/latest.txt', function () {
    $path = storage_path('app/greplio/review/latest.txt');
    if (! file_exists($path)) {
        return response('No review available yet.', 200, [
            'Content-Type' => 'text/plain; charset=utf-8',
        ]);
    }

    return response(file_get_contents($path), 200, [
        'Content-Type' => 'text/plain; charset=utf-8',
        'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
        'Pragma' => 'no-cache',
        'Expires' => '0',
    ]);
});

Route::get('/review/doc.txt', function () {
    $path = storage_path('app/greplio/review/doc.txt');
    if (! file_exists($path)) {
        return response('No project documentation available yet.', 200, [
            'Content-Type' => 'text/plain; charset=utf-8',
        ]);
    }

    return response(file_get_contents($path), 200, [
        'Content-Type' => 'text/plain; charset=utf-8',
        'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
        'Pragma' => 'no-cache',
        'Expires' => '0',
    ]);
});

Route::get('/review/production-pilot-readiness-step24a-latest.txt', function () {
    $path = storage_path('app/greplio/review/production-pilot-readiness-step24a-latest.txt');
    if (! file_exists($path)) {
        return response('No Step 24A production pilot readiness artifact yet.', 200, [
            'Content-Type' => 'text/plain; charset=utf-8',
        ]);
    }

    return response(file_get_contents($path), 200, [
        'Content-Type' => 'text/plain; charset=utf-8',
        'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
        'Pragma' => 'no-cache',
        'Expires' => '0',
    ]);
});

Route::get('/greplio-review/step24a-executive-dashboard', [Step24AExecutiveDashboardReviewController::class, 'show'])
    ->middleware(ValidateSignature::relative())
    ->name('review.step24a.dashboard');

Route::get('/greplio-review/step24a-executive-dashboard/image/{file}', [Step24AExecutiveDashboardReviewController::class, 'image'])
    ->middleware(ValidateSignature::relative())
    ->name('review.step24a.dashboard.image');

Route::get('/greplio-review/step24a1-executive-dashboard-clarity', [Step24A1DashboardClarityReviewController::class, 'show'])
    ->middleware(ValidateSignature::relative())
    ->name('review.step24a1.dashboard');

Route::get('/greplio-review/step24a1-executive-dashboard-clarity/image/{file}', [Step24A1DashboardClarityReviewController::class, 'image'])
    ->middleware(ValidateSignature::relative())
    ->name('review.step24a1.dashboard.image');

Route::get('/greplio-review/step24a2-reputation-location-intelligence', [Step24A2ReputationIntelligenceReviewController::class, 'show'])
    ->middleware(ValidateSignature::relative())
    ->name('review.step24a2.dashboard');

Route::get('/greplio-review/step24a2-reputation-location-intelligence/image/{file}', [Step24A2ReputationIntelligenceReviewController::class, 'image'])
    ->middleware(ValidateSignature::relative())
    ->name('review.step24a2.dashboard.image');

Route::get('/greplio-review/step24a21-metric-reconciliation', [Step24A21MetricReconciliationReviewController::class, 'show'])
    ->middleware(ValidateSignature::relative())
    ->name('review.step24a21.dashboard');

Route::get('/greplio-review/step24a21-metric-reconciliation/image/{file}', [Step24A21MetricReconciliationReviewController::class, 'image'])
    ->middleware(ValidateSignature::relative())
    ->name('review.step24a21.dashboard.image');

Route::get('/review/google-growth-samples-latest.txt', function () {
    $path = storage_path('app/greplio/review/google-growth-samples-latest.txt');
    if (! file_exists($path)) {
        return response('No Google growth samples available yet.', 200, [
            'Content-Type' => 'text/plain; charset=utf-8',
        ]);
    }

    return response(file_get_contents($path), 200, [
        'Content-Type' => 'text/plain; charset=utf-8',
        'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
        'Pragma' => 'no-cache',
        'Expires' => '0',
    ]);
});

Route::get('/review/google-growth-implementation-latest.txt', function () {
    $path = storage_path('app/greplio/review/google-growth-implementation-latest.txt');
    if (! file_exists($path)) {
        return response('No Google growth implementation report available yet.', 200, [
            'Content-Type' => 'text/plain; charset=utf-8',
        ]);
    }

    return response(file_get_contents($path), 200, [
        'Content-Type' => 'text/plain; charset=utf-8',
        'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
        'Pragma' => 'no-cache',
        'Expires' => '0',
    ]);
});

Route::get('/review/google-content-studio-latest.txt', function () {
    $path = storage_path('app/greplio/review/google-content-studio-latest.txt');
    if (! file_exists($path)) {
        return response('No Google content studio artifact available yet.', 200, [
            'Content-Type' => 'text/plain; charset=utf-8',
        ]);
    }

    return response(file_get_contents($path), 200, [
        'Content-Type' => 'text/plain; charset=utf-8',
        'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
        'Pragma' => 'no-cache',
        'Expires' => '0',
    ]);
});

Route::get('/review/google-content-samples-latest.txt', function () {
    $path = storage_path('app/greplio/review/google-content-samples-latest.txt');
    if (! file_exists($path)) {
        return response('No Google content samples available yet.', 200, [
            'Content-Type' => 'text/plain; charset=utf-8',
        ]);
    }

    return response(file_get_contents($path), 200, [
        'Content-Type' => 'text/plain; charset=utf-8',
        'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
        'Pragma' => 'no-cache',
        'Expires' => '0',
    ]);
});

Route::get('/review/google-content-step1-latest.txt', function () {
    $path = storage_path('app/greplio/review/google-content-step1-latest.txt');
    if (! file_exists($path)) {
        return response('No Google content step-1 artifact available yet.', 200, [
            'Content-Type' => 'text/plain; charset=utf-8',
        ]);
    }

    return response(file_get_contents($path), 200, [
        'Content-Type' => 'text/plain; charset=utf-8',
        'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
        'Pragma' => 'no-cache',
        'Expires' => '0',
    ]);
});

Route::get('/review/google-content-step2-latest.txt', function () {
    $path = storage_path('app/greplio/review/google-content-step2-latest.txt');
    if (! file_exists($path)) {
        return response('No Google content step-2 artifact available yet.', 200, [
            'Content-Type' => 'text/plain; charset=utf-8',
        ]);
    }

    return response(file_get_contents($path), 200, [
        'Content-Type' => 'text/plain; charset=utf-8',
        'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
        'Pragma' => 'no-cache',
        'Expires' => '0',
    ]);
});

Route::get('/review/google-content-step2-5-latest.txt', function () {
    $path = storage_path('app/greplio/review/google-content-step2-5-latest.txt');
    if (! file_exists($path)) {
        return response('No Google content step-2.5 artifact available yet.', 200, [
            'Content-Type' => 'text/plain; charset=utf-8',
        ]);
    }

    return response(file_get_contents($path), 200, [
        'Content-Type' => 'text/plain; charset=utf-8',
        'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
        'Pragma' => 'no-cache',
        'Expires' => '0',
    ]);
});

Route::get('/review/google-posts-step3-latest.txt', function () {
    $path = storage_path('app/greplio/review/google-posts-step3-latest.txt');
    if (! file_exists($path)) {
        return response('No Google posts step-3 artifact available yet.', 200, [
            'Content-Type' => 'text/plain; charset=utf-8',
        ]);
    }

    return response(file_get_contents($path), 200, [
        'Content-Type' => 'text/plain; charset=utf-8',
        'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
        'Pragma' => 'no-cache',
        'Expires' => '0',
    ]);
});

Route::get('/review/google-posts-step3-2-latest.txt', function () {
    $path = storage_path('app/greplio/review/google-posts-step3-2-latest.txt');
    if (! file_exists($path)) {
        return response('No Google posts step 3.2 artifact available yet.', 200, [
            'Content-Type' => 'text/plain; charset=utf-8',
        ]);
    }

    return response(file_get_contents($path), 200, [
        'Content-Type' => 'text/plain; charset=utf-8',
        'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
        'Pragma' => 'no-cache',
        'Expires' => '0',
    ]);
});

Route::get('/review/google-posts-step3-3-latest.txt', function () {
    $path = storage_path('app/greplio/review/google-posts-step3-3-latest.txt');
    if (! file_exists($path)) {
        return response('No Google posts step 3.3 artifact available yet.', 200, [
            'Content-Type' => 'text/plain; charset=utf-8',
        ]);
    }

    return response(file_get_contents($path), 200, [
        'Content-Type' => 'text/plain; charset=utf-8',
        'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
        'Pragma' => 'no-cache',
        'Expires' => '0',
    ]);
});

Route::get('/review/google-posts-step3-4-latest.txt', function () {
    $path = storage_path('app/greplio/review/google-posts-step3-4-latest.txt');
    if (! file_exists($path)) {
        return response('No Google posts step 3.4 artifact available yet.', 200, [
            'Content-Type' => 'text/plain; charset=utf-8',
        ]);
    }

    return response(file_get_contents($path), 200, [
        'Content-Type' => 'text/plain; charset=utf-8',
        'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
        'Pragma' => 'no-cache',
        'Expires' => '0',
    ]);
});

Route::get('/review/google-post-live-preflight-latest.txt', function () {
    $path = storage_path('app/greplio/review/google-post-live-preflight-latest.txt');
    if (! file_exists($path)) {
        return response('No live publication preflight artifact available yet.', 200, [
            'Content-Type' => 'text/plain; charset=utf-8',
        ]);
    }

    return response(file_get_contents($path), 200, [
        'Content-Type' => 'text/plain; charset=utf-8',
        'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
        'Pragma' => 'no-cache',
        'Expires' => '0',
    ]);
});

Route::get('/review/google-posts-runtime-step3-6-latest.txt', function () {
    $path = storage_path('app/greplio/review/google-posts-runtime-step3-6-latest.txt');
    if (! file_exists($path)) {
        return response('No Google posts step 3.6 artifact available yet.', 200, [
            'Content-Type' => 'text/plain; charset=utf-8',
        ]);
    }

    return response(file_get_contents($path), 200, [
        'Content-Type' => 'text/plain; charset=utf-8',
        'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
        'Pragma' => 'no-cache',
        'Expires' => '0',
    ]);
});

Route::get('/review/google-profile-binding-step3-7-latest.txt', function () {
    $path = storage_path('app/greplio/review/google-profile-binding-step3-7-latest.txt');
    if (! file_exists($path)) {
        return response('No Google profile binding step 3.7 artifact available yet.', 200, [
            'Content-Type' => 'text/plain; charset=utf-8',
        ]);
    }

    return response(file_get_contents($path), 200, [
        'Content-Type' => 'text/plain; charset=utf-8',
        'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
        'Pragma' => 'no-cache',
        'Expires' => '0',
    ]);
});

Route::get('/review/google-post-live-preflight-step3-8-latest.txt', function () {
    $path = storage_path('app/greplio/review/google-post-live-preflight-step3-8-latest.txt');
    if (! file_exists($path)) {
        return response('No Google posts step 3.8 live preflight artifact available yet.', 200, [
            'Content-Type' => 'text/plain; charset=utf-8',
        ]);
    }

    return response(file_get_contents($path), 200, [
        'Content-Type' => 'text/plain; charset=utf-8',
        'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
        'Pragma' => 'no-cache',
        'Expires' => '0',
    ]);
});

Route::get('/review/google-post-first-live-success-latest.txt', function () {
    $path = storage_path('app/greplio/review/google-post-first-live-success-latest.txt');
    if (! file_exists($path)) {
        return response('No Google post first live success artifact available yet.', 200, [
            'Content-Type' => 'text/plain; charset=utf-8',
        ]);
    }

    return response(file_get_contents($path), 200, [
        'Content-Type' => 'text/plain; charset=utf-8',
        'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
        'Pragma' => 'no-cache',
        'Expires' => '0',
    ]);
});

Route::get('/review/content-vs-profile-health-latest.txt', function () {
    $path = storage_path('app/greplio/review/content-vs-profile-health-latest.txt');
    if (! file_exists($path)) {
        return response('No content vs profile health artifact available yet.', 200, [
            'Content-Type' => 'text/plain; charset=utf-8',
        ]);
    }

    return response(file_get_contents($path), 200, [
        'Content-Type' => 'text/plain; charset=utf-8',
        'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
        'Pragma' => 'no-cache',
        'Expires' => '0',
    ]);
});

Route::get('/review/content-quality-step5-1-latest.txt', function () {
    $path = storage_path('app/greplio/review/content-quality-step5-1-latest.txt');
    if (! file_exists($path)) {
        return response('No content quality step 5.1 artifact available yet.', 200, [
            'Content-Type' => 'text/plain; charset=utf-8',
        ]);
    }

    return response(file_get_contents($path), 200, [
        'Content-Type' => 'text/plain; charset=utf-8',
        'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
        'Pragma' => 'no-cache',
        'Expires' => '0',
    ]);
});

Route::get('/review/profile-health-cadence-step5-2-latest.txt', function () {
    $path = storage_path('app/greplio/review/profile-health-cadence-step5-2-latest.txt');
    if (! file_exists($path)) {
        return response('No profile health cadence step 5.2 artifact available yet.', 200, [
            'Content-Type' => 'text/plain; charset=utf-8',
        ]);
    }

    return response(file_get_contents($path), 200, [
        'Content-Type' => 'text/plain; charset=utf-8',
        'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
        'Pragma' => 'no-cache',
        'Expires' => '0',
    ]);
});

Route::get('/review/reviews-ai-replies-phase1-latest.txt', function () {
    $path = storage_path('app/greplio/review/reviews-ai-replies-phase1-latest.txt');
    if (! file_exists($path)) {
        return response('No reviews & AI replies phase 1 artifact available yet.', 200, [
            'Content-Type' => 'text/plain; charset=utf-8',
        ]);
    }

    return response(file_get_contents($path), 200, [
        'Content-Type' => 'text/plain; charset=utf-8',
        'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
        'Pragma' => 'no-cache',
        'Expires' => '0',
    ]);
});

Route::get('/review/ai-reputation-growth-manager-step1-latest.txt', function () {
    $path = storage_path('app/greplio/review/ai-reputation-growth-manager-step1-latest.txt');
    if (! file_exists($path)) {
        return response('No AI Reputation & Growth Manager Step 1 artifact available yet.', 200, [
            'Content-Type' => 'text/plain; charset=utf-8',
        ]);
    }

    return response(file_get_contents($path), 200, [
        'Content-Type' => 'text/plain; charset=utf-8',
        'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
        'Pragma' => 'no-cache',
        'Expires' => '0',
    ]);
});

Route::get('/review/ai-review-manager-step2-latest.txt', function () {
    $path = storage_path('app/greplio/review/ai-review-manager-step2-latest.txt');
    if (! file_exists($path)) {
        return response('No AI Review Manager Step 2 artifact available yet.', 200, [
            'Content-Type' => 'text/plain; charset=utf-8',
        ]);
    }

    return response(file_get_contents($path), 200, [
        'Content-Type' => 'text/plain; charset=utf-8',
        'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
        'Pragma' => 'no-cache',
        'Expires' => '0',
    ]);
});

Route::get('/review/manager-signal-calibration-step2-1-latest.txt', function () {
    $path = storage_path('app/greplio/review/manager-signal-calibration-step2-1-latest.txt');
    if (! file_exists($path)) {
        return response('No Manager Signal Calibration Step 2.1 artifact available yet.', 200, [
            'Content-Type' => 'text/plain; charset=utf-8',
        ]);
    }

    return response(file_get_contents($path), 200, [
        'Content-Type' => 'text/plain; charset=utf-8',
        'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
        'Pragma' => 'no-cache',
        'Expires' => '0',
    ]);
});

Route::get('/review/google-content-manager-step3-latest.txt', function () {
    $path = storage_path('app/greplio/review/google-content-manager-step3-latest.txt');
    if (! file_exists($path)) {
        return response('No Google Content Manager Step 3 artifact available yet.', 200, [
            'Content-Type' => 'text/plain; charset=utf-8',
        ]);
    }

    return response(file_get_contents($path), 200, [
        'Content-Type' => 'text/plain; charset=utf-8',
        'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
        'Pragma' => 'no-cache',
        'Expires' => '0',
    ]);
});

Route::get('/review/content-manager-step3a-latest.txt', function () {
    $path = storage_path('app/greplio/review/content-manager-step3a-latest.txt');
    if (! file_exists($path)) {
        return response('No Content Manager Step 3A artifact available yet.', 200, [
            'Content-Type' => 'text/plain; charset=utf-8',
        ]);
    }

    return response(file_get_contents($path), 200, [
        'Content-Type' => 'text/plain; charset=utf-8',
        'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
        'Pragma' => 'no-cache',
        'Expires' => '0',
    ]);
});

Route::get('/review/content-manager-step3a1-latest.txt', function () {
    $path = storage_path('app/greplio/review/content-manager-step3a1-latest.txt');
    if (! file_exists($path)) {
        return response('No Content Manager Step 3A.1 artifact available yet.', 200, [
            'Content-Type' => 'text/plain; charset=utf-8',
        ]);
    }

    return response(file_get_contents($path), 200, [
        'Content-Type' => 'text/plain; charset=utf-8',
        'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
        'Pragma' => 'no-cache',
        'Expires' => '0',
    ]);
});

Route::get('/review/content-manager-step3b1-latest.txt', function () {
    $path = storage_path('app/greplio/review/content-manager-step3b1-latest.txt');
    if (! file_exists($path)) {
        return response('No Content Manager Step 3B.1 artifact available yet.', 200, [
            'Content-Type' => 'text/plain; charset=utf-8',
        ]);
    }

    return response(file_get_contents($path), 200, [
        'Content-Type' => 'text/plain; charset=utf-8',
        'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
        'Pragma' => 'no-cache',
        'Expires' => '0',
    ]);
});

Route::get('/review/content-manager-step3b2-latest.txt', function () {
    $path = storage_path('app/greplio/review/content-manager-step3b2-latest.txt');
    if (! file_exists($path)) {
        return response('No Content Manager Step 3B.2 artifact available yet.', 200, [
            'Content-Type' => 'text/plain; charset=utf-8',
        ]);
    }

    return response(file_get_contents($path), 200, [
        'Content-Type' => 'text/plain; charset=utf-8',
        'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
        'Pragma' => 'no-cache',
        'Expires' => '0',
    ]);
});

Route::get('/review/content-manager-step3c1-latest.txt', function () {
    $path = storage_path('app/greplio/review/content-manager-step3c1-latest.txt');
    if (! file_exists($path)) {
        return response('No Content Manager Step 3C.1 artifact available yet.', 200, [
            'Content-Type' => 'text/plain; charset=utf-8',
        ]);
    }

    return response(file_get_contents($path), 200, [
        'Content-Type' => 'text/plain; charset=utf-8',
        'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
        'Pragma' => 'no-cache',
        'Expires' => '0',
    ]);
});

Route::get('/review/content-manager-step3d1-latest.txt', function () {
    $path = storage_path('app/greplio/review/content-manager-step3d1-latest.txt');
    if (! file_exists($path)) {
        return response('No Content Manager Step 3D.1 artifact available yet.', 200, [
            'Content-Type' => 'text/plain; charset=utf-8',
        ]);
    }

    return response(file_get_contents($path), 200, [
        'Content-Type' => 'text/plain; charset=utf-8',
        'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
        'Pragma' => 'no-cache',
        'Expires' => '0',
    ]);
});

Route::get('/review/local-visibility-step4a-latest.txt', function () {
    $path = storage_path('app/greplio/review/local-visibility-step4a-latest.txt');
    if (! file_exists($path)) {
        return response('No Local Visibility Step 4A artifact available yet.', 200, [
            'Content-Type' => 'text/plain; charset=utf-8',
        ]);
    }

    return response(file_get_contents($path), 200, [
        'Content-Type' => 'text/plain; charset=utf-8',
        'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
        'Pragma' => 'no-cache',
        'Expires' => '0',
    ]);
});

Route::get('/review/local-visibility-step4a1-latest.txt', function () {
    $path = storage_path('app/greplio/review/local-visibility-step4a1-latest.txt');
    if (! file_exists($path)) {
        return response('No Local Visibility Step 4A.1 artifact available yet.', 200, [
            'Content-Type' => 'text/plain; charset=utf-8',
        ]);
    }

    return response(file_get_contents($path), 200, [
        'Content-Type' => 'text/plain; charset=utf-8',
        'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
        'Pragma' => 'no-cache',
        'Expires' => '0',
    ]);
});

Route::get('/review/local-visibility-step4a2-latest.txt', function () {
    $path = storage_path('app/greplio/review/local-visibility-step4a2-latest.txt');
    if (! file_exists($path)) {
        return response('No Local Visibility Step 4A.2 artifact available yet.', 200, [
            'Content-Type' => 'text/plain; charset=utf-8',
        ]);
    }

    return response(file_get_contents($path), 200, [
        'Content-Type' => 'text/plain; charset=utf-8',
        'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
        'Pragma' => 'no-cache',
        'Expires' => '0',
    ]);
});

Route::get('/review/local-visibility-step4b1-latest.txt', function () {
    $path = storage_path('app/greplio/review/local-visibility-step4b1-latest.txt');
    if (! file_exists($path)) {
        return response('No Local Visibility Step 4B.1 artifact available yet.', 200, [
            'Content-Type' => 'text/plain; charset=utf-8',
        ]);
    }

    return response(file_get_contents($path), 200, [
        'Content-Type' => 'text/plain; charset=utf-8',
        'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
        'Pragma' => 'no-cache',
        'Expires' => '0',
    ]);
});

Route::get('/review/local-visibility-step4b2-latest.txt', function () {
    $path = storage_path('app/greplio/review/local-visibility-step4b2-latest.txt');
    if (! file_exists($path)) {
        return response('No Local Visibility Step 4B.2 artifact available yet.', 200, [
            'Content-Type' => 'text/plain; charset=utf-8',
        ]);
    }

    return response(file_get_contents($path), 200, [
        'Content-Type' => 'text/plain; charset=utf-8',
        'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
        'Pragma' => 'no-cache',
        'Expires' => '0',
    ]);
});

Route::get('/review/local-visibility-step4c-latest.txt', function () {
    $path = storage_path('app/greplio/review/local-visibility-step4c-latest.txt');
    if (! file_exists($path)) {
        return response('No Local Visibility Step 4C artifact available yet.', 200, [
            'Content-Type' => 'text/plain; charset=utf-8',
        ]);
    }

    return response(file_get_contents($path), 200, [
        'Content-Type' => 'text/plain; charset=utf-8',
        'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
        'Pragma' => 'no-cache',
        'Expires' => '0',
    ]);
});

Route::get('/review/next-best-action-step5a-latest.txt', function () {
    $path = storage_path('app/greplio/review/next-best-action-step5a-latest.txt');
    if (! file_exists($path)) {
        return response('No Next Best Action Step 5A artifact available yet.', 200, [
            'Content-Type' => 'text/plain; charset=utf-8',
        ]);
    }

    return response(file_get_contents($path), 200, [
        'Content-Type' => 'text/plain; charset=utf-8',
        'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
        'Pragma' => 'no-cache',
        'Expires' => '0',
    ]);
});

Route::get('/review/next-best-action-step5b-latest.txt', function () {
    $path = storage_path('app/greplio/review/next-best-action-step5b-latest.txt');
    if (! file_exists($path)) {
        return response('No Next Best Action Step 5B artifact available yet.', 200, [
            'Content-Type' => 'text/plain; charset=utf-8',
        ]);
    }

    return response(file_get_contents($path), 200, [
        'Content-Type' => 'text/plain; charset=utf-8',
        'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
        'Pragma' => 'no-cache',
        'Expires' => '0',
    ]);
});

Route::get('/review/review-growth-outcomes-step6a-latest.txt', function () {
    $path = storage_path('app/greplio/review/review-growth-outcomes-step6a-latest.txt');
    if (! file_exists($path)) {
        return response('No Review Growth + Outcomes Step 6A artifact available yet.', 200, [
            'Content-Type' => 'text/plain; charset=utf-8',
        ]);
    }

    return response(file_get_contents($path), 200, [
        'Content-Type' => 'text/plain; charset=utf-8',
        'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
        'Pragma' => 'no-cache',
        'Expires' => '0',
    ]);
});

Route::get('/review/hq-intelligence-proof-step7a-latest.txt', function () {
    $path = storage_path('app/greplio/review/hq-intelligence-proof-step7a-latest.txt');
    if (! file_exists($path)) {
        return response('No HQ Intelligence + Proof of Value Step 7A artifact available yet.', 200, [
            'Content-Type' => 'text/plain; charset=utf-8',
        ]);
    }

    return response(file_get_contents($path), 200, [
        'Content-Type' => 'text/plain; charset=utf-8',
        'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
        'Pragma' => 'no-cache',
        'Expires' => '0',
    ]);
});

Route::get('/review/review-growth-activation-step8a-latest.txt', function () {
    $path = storage_path('app/greplio/review/review-growth-activation-step8a-latest.txt');
    if (! file_exists($path)) {
        return response('No Review Growth Activation Step 8A artifact available yet.', 200, [
            'Content-Type' => 'text/plain; charset=utf-8',
        ]);
    }

    return response(file_get_contents($path), 200, [
        'Content-Type' => 'text/plain; charset=utf-8',
        'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
        'Pragma' => 'no-cache',
        'Expires' => '0',
    ]);
});

Route::get('/review/greplio-current-system-latest.txt', function () {
    $path = storage_path('app/greplio/review/greplio-current-system-latest.txt');
    if (! file_exists($path)) {
        return response('No complete Greplio system documentation available yet.', 200, [
            'Content-Type' => 'text/plain; charset=utf-8',
        ]);
    }

    return response(file_get_contents($path), 200, [
        'Content-Type' => 'text/plain; charset=utf-8',
        'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
        'Pragma' => 'no-cache',
        'Expires' => '0',
    ]);
});

Route::get('/review/self-hosted-ntfy-step20b-latest.txt', function () {
    $path = storage_path('app/greplio/review/self-hosted-ntfy-step20b-latest.txt');
    if (! file_exists($path)) {
        return response('No Step 20B artifact available yet.', 200, [
            'Content-Type' => 'text/plain; charset=utf-8',
        ]);
    }

    return response(file_get_contents($path), 200, [
        'Content-Type' => 'text/plain; charset=utf-8',
        'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
        'Pragma' => 'no-cache',
        'Expires' => '0',
    ]);
});

Route::get('/review/contextual-images-media-step20c-latest.txt', function () {
    $path = storage_path('app/greplio/review/contextual-images-media-step20c-latest.txt');
    if (! file_exists($path)) {
        return response('No Step 20C artifact available yet.', 200, [
            'Content-Type' => 'text/plain; charset=utf-8',
        ]);
    }

    return response(file_get_contents($path), 200, [
        'Content-Type' => 'text/plain; charset=utf-8',
        'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
        'Pragma' => 'no-cache',
        'Expires' => '0',
    ]);
});

Route::get('/review/contextual-images-media-step20c-final.txt', function () {
    $path = storage_path('app/greplio/review/contextual-images-media-step20c-final.txt');
    if (! file_exists($path)) {
        return response('No Step 20C final artifact available yet.', 200, [
            'Content-Type' => 'text/plain; charset=utf-8',
        ]);
    }

    return response(file_get_contents($path), 200, [
        'Content-Type' => 'text/plain; charset=utf-8',
        'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
        'Pragma' => 'no-cache',
        'Expires' => '0',
    ]);
});

Route::get('/greplio-review/step20c-gpt-image-2-visual-review', [Step20CGptImage2VisualReviewController::class, 'show'])
    ->middleware(ValidateSignature::relative())
    ->name('review.step20c.gpt2.visual');

Route::get('/greplio-review/step20c-gpt-image-2-visual-review/image/{image}', [Step20CGptImage2VisualReviewController::class, 'image'])
    ->middleware(ValidateSignature::relative())
    ->name('review.step20c.gpt2.visual.image');

Route::get('/greplio-review/step20c-human-first-gpt-image-2-visual-review', [Step20CHumanFirstVisualReviewController::class, 'show'])
    ->middleware(ValidateSignature::relative())
    ->name('review.step20c.humanfirst.visual');

Route::get('/greplio-review/step20c-human-first-gpt-image-2-visual-review/image/{set}/{image}', [Step20CHumanFirstVisualReviewController::class, 'image'])
    ->middleware(ValidateSignature::relative())
    ->name('review.step20c.humanfirst.visual.image');

Route::get('/review/real-multilocation-post-pilot-step20c-latest.txt', function () {
    $path = storage_path('app/greplio/review/real-multilocation-post-pilot-step20c-latest.txt');
    if (! file_exists($path)) {
        return response('No review available yet.', 200, [
            'Content-Type' => 'text/plain; charset=utf-8',
        ]);
    }

    return response(file_get_contents($path), 200, [
        'Content-Type' => 'text/plain; charset=utf-8',
        'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
        'Pragma' => 'no-cache',
        'Expires' => '0',
    ]);
});

Route::get('/greplio-review/step20c-real-multilocation-pilot', [Step20CRealMultiLocationPilotReviewController::class, 'show'])
    ->middleware(ValidateSignature::relative())
    ->name('review.step20c.realpilot');

Route::get('/greplio-review/step20c-real-multilocation-pilot/contact-sheet', [Step20CRealMultiLocationPilotReviewController::class, 'contactSheet'])
    ->middleware(ValidateSignature::relative())
    ->name('review.step20c.realpilot.contact');

Route::get('/greplio-review/step20d-truth-constrained-visual-synthesis', [Step20DTruthConstrainedVisualReviewController::class, 'show'])
    ->middleware(ValidateSignature::relative())
    ->name('review.step20d.visual');

Route::get('/greplio-review/step20d-truth-constrained-visual-synthesis/image/{kind}/{file}', [Step20DTruthConstrainedVisualReviewController::class, 'image'])
    ->middleware(ValidateSignature::relative())
    ->name('review.step20d.visual.image');

Route::get('/review/truth-constrained-visual-synthesis-step20d-latest.txt', function () {
    $path = storage_path('app/greplio/review/truth-constrained-visual-synthesis-step20d-latest.txt');
    if (! file_exists($path)) {
        return response('No Step 20D artifact available yet.', 200, [
            'Content-Type' => 'text/plain; charset=utf-8',
        ]);
    }

    return response(file_get_contents($path), 200, [
        'Content-Type' => 'text/plain; charset=utf-8',
        'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
        'Pragma' => 'no-cache',
        'Expires' => '0',
    ]);
});

Route::get('/greplio-review/step20e-semantic-hook-visual-system', [Step20ESemanticHookVisualReviewController::class, 'show'])
    ->middleware(ValidateSignature::relative())
    ->name('review.step20e.visual');

Route::get('/greplio-review/step20e-semantic-hook-visual-system/image/{kind}/{file}', [Step20ESemanticHookVisualReviewController::class, 'image'])
    ->middleware(ValidateSignature::relative())
    ->name('review.step20e.visual.image');

Route::get('/greplio-review/step20e-semantic-hook-visual-system/large/{postId}', [Step20ESemanticHookVisualReviewController::class, 'large'])
    ->middleware(ValidateSignature::relative())
    ->name('review.step20e.visual.large');

Route::get('/review/semantic-hook-visual-system-step20e-latest.txt', function () {
    $path = storage_path('app/greplio/review/semantic-hook-visual-system-step20e-latest.txt');
    if (! file_exists($path)) {
        return response('No Step 20E artifact available yet.', 200, [
            'Content-Type' => 'text/plain; charset=utf-8',
        ]);
    }

    return response(file_get_contents($path), 200, [
        'Content-Type' => 'text/plain; charset=utf-8',
        'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
        'Pragma' => 'no-cache',
        'Expires' => '0',
    ]);
});

Route::get('/greplio-review/step20f-real-end-to-end', [Step20FRealRunReviewController::class, 'show'])
    ->middleware(ValidateSignature::relative())
    ->name('review.step20f.realrun');

Route::get('/greplio-review/step20f-real-end-to-end/print', [Step20FRealRunReviewController::class, 'print'])
    ->middleware(ValidateSignature::relative())
    ->name('review.step20f.realrun.print');

Route::get('/greplio-review/step20f-real-end-to-end/contact-sheet', [Step20FRealRunReviewController::class, 'contactSheet'])
    ->middleware(ValidateSignature::relative())
    ->name('review.step20f.realrun.contact');

Route::get('/review/step20f-real-5-location-run-latest.txt', function () {
    $path = storage_path('app/greplio/review/step20f-real-5-location-run-latest.txt');
    if (! file_exists($path)) {
        return response('No Step 20F artifact available yet.', 200, [
            'Content-Type' => 'text/plain; charset=utf-8',
        ]);
    }

    return response(file_get_contents($path), 200, [
        'Content-Type' => 'text/plain; charset=utf-8',
        'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
        'Pragma' => 'no-cache',
        'Expires' => '0',
    ]);
});

Route::get('/greplio-review/step20g-premium-abstract', [Step20GPremiumAbstractReviewController::class, 'show'])
    ->middleware(ValidateSignature::relative())
    ->name('review.step20g.visual');

Route::get('/greplio-review/step20g-premium-abstract/print', [Step20GPremiumAbstractReviewController::class, 'print'])
    ->middleware(ValidateSignature::relative())
    ->name('review.step20g.visual.print');

Route::get('/greplio-review/step20g-premium-abstract/contact/{sheet}', [Step20GPremiumAbstractReviewController::class, 'contact'])
    ->middleware(ValidateSignature::relative())
    ->name('review.step20g.contact');

Route::get('/greplio-review/step20g-premium-abstract/evidence/{file}', [Step20GPremiumAbstractReviewController::class, 'evidence'])
    ->middleware(ValidateSignature::relative())
    ->name('review.step20g.evidence');

Route::get('/review/premium-abstract-editorial-step20g-latest.txt', function () {
    $path = storage_path('app/greplio/review/premium-abstract-editorial-step20g-latest.txt');
    if (! file_exists($path)) {
        return response('No Step 20G artifact available yet.', 200, [
            'Content-Type' => 'text/plain; charset=utf-8',
        ]);
    }

    return response(file_get_contents($path), 200, [
        'Content-Type' => 'text/plain; charset=utf-8',
        'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
        'Pragma' => 'no-cache',
        'Expires' => '0',
    ]);
});

Route::get('/greplio-review/step20i-simple-prompt-experiment', [Step20ISimplePromptReviewController::class, 'show'])
    ->middleware(ValidateSignature::relative())
    ->name('review.step20i.simple');

Route::get('/greplio-review/step20i-simple-prompt-experiment/print', [Step20ISimplePromptReviewController::class, 'print'])
    ->middleware(ValidateSignature::relative())
    ->name('review.step20i.simple.print');

Route::get('/greplio-review/step20i-simple-prompt-experiment/contact/{sheet}', [Step20ISimplePromptReviewController::class, 'contact'])
    ->middleware(ValidateSignature::relative())
    ->name('review.step20i.simple.contact');

Route::get('/review/simple-image-prompt-experiment-step20i-latest.txt', function () {
    $path = storage_path('app/greplio/review/simple-image-prompt-experiment-step20i-latest.txt');
    if (! file_exists($path)) {
        return response('No Step 20I artifact available yet.', 200, [
            'Content-Type' => 'text/plain; charset=utf-8',
        ]);
    }

    return response(file_get_contents($path), 200, [
        'Content-Type' => 'text/plain; charset=utf-8',
        'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
        'Pragma' => 'no-cache',
        'Expires' => '0',
    ]);
});

Route::get('/greplio-review/step20k-safe-visual-focus-experiment', [Step20KSafeVisualFocusReviewController::class, 'show'])
    ->middleware(ValidateSignature::relative())
    ->name('review.step20k.safe');

Route::get('/greplio-review/step20k-safe-visual-focus-experiment/print', [Step20KSafeVisualFocusReviewController::class, 'print'])
    ->middleware(ValidateSignature::relative())
    ->name('review.step20k.safe.print');

Route::get('/greplio-review/step20k-safe-visual-focus-experiment/contact/{sheet}', [Step20KSafeVisualFocusReviewController::class, 'contact'])
    ->middleware(ValidateSignature::relative())
    ->name('review.step20k.safe.contact');

Route::get('/review/safe-visual-focus-experiment-step20k-latest.txt', function () {
    $path = storage_path('app/greplio/review/safe-visual-focus-experiment-step20k-latest.txt');
    if (! file_exists($path)) {
        return response('No Step 20K artifact available yet.', 200, [
            'Content-Type' => 'text/plain; charset=utf-8',
        ]);
    }

    return response(file_get_contents($path), 200, [
        'Content-Type' => 'text/plain; charset=utf-8',
        'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
        'Pragma' => 'no-cache',
        'Expires' => '0',
    ]);
});

Route::get('/greplio-review/step20l-sanitized-full-meaning-experiment', [Step20LSanitizedFullMeaningReviewController::class, 'show'])
    ->middleware(ValidateSignature::relative())
    ->name('review.step20l.sanitized');

Route::get('/greplio-review/step20l-sanitized-full-meaning-experiment/print', [Step20LSanitizedFullMeaningReviewController::class, 'print'])
    ->middleware(ValidateSignature::relative())
    ->name('review.step20l.sanitized.print');

Route::get('/greplio-review/step20l-sanitized-full-meaning-experiment/contact/{sheet}', [Step20LSanitizedFullMeaningReviewController::class, 'contact'])
    ->middleware(ValidateSignature::relative())
    ->name('review.step20l.sanitized.contact');

Route::get('/review/sanitized-full-meaning-photo-step20l-latest.txt', function () {
    $path = storage_path('app/greplio/review/sanitized-full-meaning-photo-step20l-latest.txt');
    if (! file_exists($path)) {
        return response('No Step 20L artifact available yet.', 200, [
            'Content-Type' => 'text/plain; charset=utf-8',
        ]);
    }

    return response(file_get_contents($path), 200, [
        'Content-Type' => 'text/plain; charset=utf-8',
        'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
        'Pragma' => 'no-cache',
        'Expires' => '0',
    ]);
});

Route::get('/greplio-review/step20m-category-post-theme-experiment', [Step20MCategoryPostThemeReviewController::class, 'show'])
    ->middleware(ValidateSignature::relative())
    ->name('review.step20m.category');

Route::get('/greplio-review/step20m-category-post-theme-experiment/print', [Step20MCategoryPostThemeReviewController::class, 'print'])
    ->middleware(ValidateSignature::relative())
    ->name('review.step20m.category.print');

Route::get('/greplio-review/step20m-category-post-theme-experiment/contact/{sheet}', [Step20MCategoryPostThemeReviewController::class, 'contact'])
    ->middleware(ValidateSignature::relative())
    ->name('review.step20m.category.contact');

Route::get('/review/category-post-theme-photo-step20m-latest.txt', function () {
    $path = storage_path('app/greplio/review/category-post-theme-photo-step20m-latest.txt');
    if (! file_exists($path)) {
        return response('No Step 20M artifact available yet.', 200, [
            'Content-Type' => 'text/plain; charset=utf-8',
        ]);
    }

    return response(file_get_contents($path), 200, [
        'Content-Type' => 'text/plain; charset=utf-8',
        'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
        'Pragma' => 'no-cache',
        'Expires' => '0',
    ]);
});

Route::get('/greplio-review/step20m1-consumer-side-experiment', [Step20M1ConsumerSideReviewController::class, 'show'])
    ->middleware(ValidateSignature::relative())
    ->name('review.step20m1.consumer');

Route::get('/greplio-review/step20m1-consumer-side-experiment/print', [Step20M1ConsumerSideReviewController::class, 'print'])
    ->middleware(ValidateSignature::relative())
    ->name('review.step20m1.consumer.print');

Route::get('/greplio-review/step20m1-consumer-side-experiment/contact/{sheet}', [Step20M1ConsumerSideReviewController::class, 'contact'])
    ->middleware(ValidateSignature::relative())
    ->name('review.step20m1.consumer.contact');

Route::get('/review/category-post-theme-photo-step20m1-latest.txt', function () {
    $path = storage_path('app/greplio/review/category-post-theme-photo-step20m1-latest.txt');
    if (! file_exists($path)) {
        return response('No Step 20M.1 artifact available yet.', 200, [
            'Content-Type' => 'text/plain; charset=utf-8',
        ]);
    }

    return response(file_get_contents($path), 200, [
        'Content-Type' => 'text/plain; charset=utf-8',
        'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
        'Pragma' => 'no-cache',
        'Expires' => '0',
    ]);
});

Route::get('/greplio-review/step20m2-primary-theme-experiment', [Step20M2PrimaryThemeReviewController::class, 'show'])
    ->middleware(ValidateSignature::relative())
    ->name('review.step20m2.primary');

Route::get('/greplio-review/step20m2-primary-theme-experiment/print', [Step20M2PrimaryThemeReviewController::class, 'print'])
    ->middleware(ValidateSignature::relative())
    ->name('review.step20m2.primary.print');

Route::get('/greplio-review/step20m2-primary-theme-experiment/contact/{sheet}', [Step20M2PrimaryThemeReviewController::class, 'contact'])
    ->middleware(ValidateSignature::relative())
    ->name('review.step20m2.primary.contact');

Route::get('/review/category-post-theme-photo-step20m2-latest.txt', function () {
    $path = storage_path('app/greplio/review/category-post-theme-photo-step20m2-latest.txt');
    if (! file_exists($path)) {
        return response('No Step 20M.2 artifact available yet.', 200, [
            'Content-Type' => 'text/plain; charset=utf-8',
        ]);
    }

    return response(file_get_contents($path), 200, [
        'Content-Type' => 'text/plain; charset=utf-8',
        'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
        'Pragma' => 'no-cache',
        'Expires' => '0',
    ]);
});

Route::get('/greplio-review/step20m3-theme-first-experiment', [Step20M3ThemeFirstReviewController::class, 'show'])
    ->middleware(ValidateSignature::relative())
    ->name('review.step20m3.theme-first');

Route::get('/greplio-review/step20m3-theme-first-experiment/print', [Step20M3ThemeFirstReviewController::class, 'print'])
    ->middleware(ValidateSignature::relative())
    ->name('review.step20m3.theme-first.print');

Route::get('/greplio-review/step20m3-theme-first-experiment/contact/{sheet}', [Step20M3ThemeFirstReviewController::class, 'contact'])
    ->middleware(ValidateSignature::relative())
    ->name('review.step20m3.theme-first.contact');

Route::get('/review/theme-first-photo-step20m3-latest.txt', function () {
    $path = storage_path('app/greplio/review/theme-first-photo-step20m3-latest.txt');
    if (! file_exists($path)) {
        return response('No Step 20M.3 artifact available yet.', 200, [
            'Content-Type' => 'text/plain; charset=utf-8',
        ]);
    }

    return response(file_get_contents($path), 200, [
        'Content-Type' => 'text/plain; charset=utf-8',
        'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
        'Pragma' => 'no-cache',
        'Expires' => '0',
    ]);
});

Route::get('/greplio-review/step20n-real-m3-production-run', [Step20NProductionReviewController::class, 'show'])
    ->middleware(ValidateSignature::relative())
    ->name('review.step20n.production');

Route::get('/greplio-review/step20n-real-m3-production-run/print', [Step20NProductionReviewController::class, 'print'])
    ->middleware(ValidateSignature::relative())
    ->name('review.step20n.production.print');

Route::get('/greplio-review/step20n-real-m3-production-run/contact/{sheet}', [Step20NProductionReviewController::class, 'contact'])
    ->middleware(ValidateSignature::relative())
    ->name('review.step20n.production.contact');

Route::get('/review/step20n-real-m3-production-run-latest.txt', function () {
    $path = storage_path('app/greplio/review/step20n-real-m3-production-run-latest.txt');
    if (! file_exists($path)) {
        return response('No Step 20N artifact available yet.', 200, [
            'Content-Type' => 'text/plain; charset=utf-8',
        ]);
    }

    return response(file_get_contents($path), 200, [
        'Content-Type' => 'text/plain; charset=utf-8',
        'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
        'Pragma' => 'no-cache',
        'Expires' => '0',
    ]);
});

Route::get('/review/suggestions-step4-latest.txt', function () {
    $path = storage_path('app/greplio/review/suggestions-step4-latest.txt');
    if (! file_exists($path)) {
        return response('No Suggestions Step 4 artifact available yet.', 200, [
            'Content-Type' => 'text/plain; charset=utf-8',
        ]);
    }

    return response(file_get_contents($path), 200, [
        'Content-Type' => 'text/plain; charset=utf-8',
        'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
        'Pragma' => 'no-cache',
        'Expires' => '0',
    ]);
});

Route::get('/review/suggestions-step4-samples-latest.txt', function () {
    $path = storage_path('app/greplio/review/suggestions-step4-samples-latest.txt');
    if (! file_exists($path)) {
        return response('No Suggestions Step 4 samples artifact available yet.', 200, [
            'Content-Type' => 'text/plain; charset=utf-8',
        ]);
    }

    return response(file_get_contents($path), 200, [
        'Content-Type' => 'text/plain; charset=utf-8',
        'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
        'Pragma' => 'no-cache',
        'Expires' => '0',
    ]);
});

Route::get('/review/google-post-bundle-sample-latest.txt', function () {
    $path = storage_path('app/greplio/review/google-post-bundle-sample-latest.txt');
    if (! file_exists($path)) {
        return response('No sanitized Google post Bundle sample available yet.', 200, [
            'Content-Type' => 'text/plain; charset=utf-8',
        ]);
    }

    return response(file_get_contents($path), 200, [
        'Content-Type' => 'text/plain; charset=utf-8',
        'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
        'Pragma' => 'no-cache',
        'Expires' => '0',
    ]);
});

Route::get('/review-requests/opt-out/{token}', ReviewRequestOptOutController::class)
    ->name('review-requests.opt-out');

Route::get('/review-reply-approvals/{approval}', [ReviewReplyApprovalMagicLinkController::class, 'show'])
    ->middleware('signed')
    ->name('review-reply-approvals.magic');

Route::post('/review-reply-approvals/{approval}/approve', [ReviewReplyApprovalMagicLinkController::class, 'approve'])
    ->middleware('signed')
    ->name('review-reply-approvals.magic.approve');

Route::post('/review-reply-approvals/{approval}/reject', [ReviewReplyApprovalMagicLinkController::class, 'reject'])
    ->middleware('signed')
    ->name('review-reply-approvals.magic.reject');

Route::get('/review-reply-approvals/{approval}/result', [ReviewReplyApprovalMagicLinkController::class, 'result'])
    ->middleware('signed')
    ->name('review-reply-approvals.magic.result');

Route::get('/r/{publicKey}', ReviewRequestAssetScanController::class)
    ->name('review-request-asset.scan');

Route::get('/r/t/{token}', ReviewRequestTrackedLinkController::class)
    ->name('review-request-campaign.tracked-link');

Route::post('/webhooks/twilio/review-requests/stop', ReviewRequestTwilioStopWebhookController::class)
    ->withoutMiddleware([VerifyCsrfToken::class, PreventRequestForgery::class])
    ->name('webhooks.twilio.review-requests.stop');

/*
 * Greplio corporate marketing webhook (bundle.social, org-level).
 * Signature-verified with BUNDLE_SOCIAL_WEBHOOK_SECRET.
 */
Route::post('/webhooks/bundle-social', MarketingBundleSocialWebhookController::class)
    ->withoutMiddleware([VerifyCsrfToken::class, PreventRequestForgery::class])
    ->name('webhooks.bundle-social');

/*
 * Single allow-listed download of the newest Greplio marketing forensic ZIP.
 * No path or file parameter is accepted; platform admin only.
 */
Route::get('/admin/marketing/forensic-archive', function () {
    abort_unless((bool) auth()->user()?->isAdmin(), 403);

    $files = collect(File::glob(storage_path('app/private/greplio/marketing-forensics/*/*.zip')))
        ->sort()
        ->values();

    abort_if($files->isEmpty(), 404);

    return response()->download($files->last());
})->middleware('auth')->name('admin.marketing.forensic-archive');

Route::get('/dashboard', function (UserDashboardService $dashboardService) {
    return redirect($dashboardService->getUserDashboardUrl(Auth::user()));
})->name('dashboard')->middleware('auth');

Route::post('/dashboard/{tenant:uuid}/review-request-campaigns/{campaign}/import-leads', ReviewRequestCampaignLeadImportController::class)
    ->middleware('auth')
    ->name('dashboard.review-request-campaigns.import-leads');

Route::middleware(['auth', 'web'])->group(function (): void {
    Route::post('/web-push/subscribe', [WebPushSubscriptionController::class, 'subscribe'])->name('web-push.subscribe');
    Route::post('/web-push/unsubscribe', [WebPushSubscriptionController::class, 'unsubscribe'])->name('web-push.unsubscribe');
    Route::get('/web-push/state', [WebPushSubscriptionController::class, 'state'])->name('web-push.state');

    Route::get('/dashboard/{tenant:uuid}/ntfy/state', [NtfyMobileAppController::class, 'state'])->name('ntfy.state');
    Route::post('/dashboard/{tenant:uuid}/ntfy/setup', [NtfyMobileAppController::class, 'setup'])->name('ntfy.setup');
    Route::post('/dashboard/{tenant:uuid}/ntfy/rotate', [NtfyMobileAppController::class, 'rotate'])->name('ntfy.rotate');
    Route::post('/dashboard/{tenant:uuid}/ntfy/disconnect', [NtfyMobileAppController::class, 'disconnect'])->name('ntfy.disconnect');
    Route::post('/dashboard/{tenant:uuid}/ntfy/preference', [NtfyMobileAppController::class, 'preference'])->name('ntfy.preference');
    Route::post('/dashboard/{tenant:uuid}/ntfy/test', [NtfyMobileAppController::class, 'test'])->name('ntfy.test');
    Route::get('/dashboard/{tenant:uuid}/ntfy/health', [NtfyMobileAppController::class, 'health'])->name('ntfy.health');
});

Route::get('/dashboard/{tenant:uuid}/advanced-monitoring/json/{type}/{record}', AdvancedMonitoringJsonController::class)
    ->middleware('auth')
    ->name('dashboard.advanced-monitoring.json');

/*
 * Step 25A.2 — single allow-listed forensic archive download. No path or file
 * parameter is accepted; authorisation is tenant admin only.
 */
Route::get('/dashboard/{tenant:uuid}/review-reply-forensic-archive', ReviewReplyForensicArchiveDownloadController::class)
    ->middleware('auth')
    ->name('dashboard.review-reply-forensic-archive.download');

/*
 * Step 25C.0 — single allow-listed live regeneration archive download. No path
 * or file parameter is accepted; authorisation is tenant admin only.
 */
Route::get('/dashboard/{tenant:uuid}/review-reply-live-archive', ReviewReplyLiveArchiveDownloadController::class)
    ->middleware('auth')
    ->name('dashboard.review-reply-live-archive.download');

/*
 * Step 26A.1 — single allow-listed Customer Issue Intelligence forensic archive
 * download. No path or file parameter is accepted; tenant admin/owner only.
 */
Route::get('/dashboard/{tenant:uuid}/customer-issue-archive', CustomerIssueArchiveDownloadController::class)
    ->middleware('auth')
    ->name('dashboard.customer-issue-archive.download');

Route::get('/dashboard/{tenant:uuid}/reportability-archive', ReportabilityArchiveDownloadController::class)
    ->middleware('auth')
    ->name('dashboard.reportability-archive.download');

Route::get('/dashboard/{tenant:uuid}/google-profile-manager-archive', GoogleProfileManagerArchiveDownloadController::class)
    ->middleware('auth')
    ->name('dashboard.google-profile-manager-archive.download');

/*
 * Step 29A — single allow-listed Content Ideas forensic archive download. No
 * path or file parameter is accepted; tenant admin/owner only.
 */
Route::get('/dashboard/{tenant:uuid}/content-ideas-archive', ContentIdeasArchiveDownloadController::class)
    ->middleware('auth')
    ->name('dashboard.content-ideas-archive.download');

/*
 * Step 31A — single allow-listed Local Visibility forensic archive download.
 * Same contract: code-owned path, tenant admin/owner only.
 */
Route::get('/dashboard/{tenant:uuid}/local-visibility-archive', LocalVisibilityArchiveDownloadController::class)
    ->middleware('auth')
    ->name('dashboard.local-visibility-archive.download');

/*
 * Step 31C — single allow-listed Local Visibility Action Manager forensic
 * archive download. Same contract: code-owned path, tenant admin/owner only.
 */
Route::get('/dashboard/{tenant:uuid}/local-visibility-action-archive', LocalVisibilityActionManagerArchiveDownloadController::class)
    ->middleware('auth')
    ->name('dashboard.local-visibility-action-archive.download');

/*
 * Step 36A — single allow-listed Dashboard orchestration forensic archive
 * download. Same contract: code-owned path, tenant admin/owner only.
 */
Route::get('/dashboard/{tenant:uuid}/dashboard-archive', DashboardArchiveDownloadController::class)
    ->middleware('auth')
    ->name('dashboard.dashboard-archive.download');

/*
 * Step 32C — single allow-listed Review Growth Manager forensic archive
 * download. Same contract: code-owned path, tenant admin/owner only.
 */
Route::get('/dashboard/{tenant:uuid}/review-growth-archive', ReviewGrowthArchiveDownloadController::class)
    ->middleware('auth')
    ->name('dashboard.review-growth-archive.download');

/*
 * Step 33A — single allow-listed Reports executive audit archive download.
 * Same contract: code-owned path, tenant admin/owner only.
 */
Route::get('/dashboard/{tenant:uuid}/reports-archive', ReportsArchiveDownloadController::class)
    ->middleware('auth')
    ->name('dashboard.reports-archive.download');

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
