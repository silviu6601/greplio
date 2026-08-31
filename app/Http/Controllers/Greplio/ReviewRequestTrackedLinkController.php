<?php

namespace App\Http\Controllers\Greplio;

use App\Http\Controllers\Controller;
use App\Services\Greplio\ReviewRequestTrackedLinkService;
use Symfony\Component\HttpFoundation\Response;

/**
 * Step 8A — privacy-conscious tracked review link redirect.
 *
 * Records one click for the opaque token and immediately redirects to the
 * canonical Google review destination for that campaign. A click never means
 * a review was submitted; no sentiment gating happens here.
 */
class ReviewRequestTrackedLinkController extends Controller
{
    public function __invoke(string $token, ReviewRequestTrackedLinkService $trackedLinkService): Response
    {
        $campaign = $trackedLinkService->recordClick($token);

        if ($campaign === null || ! filled($campaign->review_url)) {
            return response(
                view('greplio.review-request-assets.unavailable', ['status' => 404]),
                404,
            );
        }

        return redirect()->away($campaign->review_url, 302, [
            'Cache-Control' => 'no-cache, no-store, must-revalidate',
            'X-Robots-Tag' => 'noindex',
        ]);
    }
}
