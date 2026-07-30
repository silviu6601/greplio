<?php

namespace App\Http\Controllers\Greplio;

use App\Constants\ReviewRequestAssetStatus;
use App\Models\ReviewRequestAsset;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class ReviewRequestAssetScanController
{
    /**
     * Handle a QR scan redirect.
     *
     * Finds the asset by public_key, records the scan if active/valid,
     * and redirects to the review link.
     */
    public function __invoke(Request $request, string $publicKey): Response
    {
        $asset = ReviewRequestAsset::query()
            ->where('public_key', $publicKey)
            ->first();

        if ($asset === null) {
            return $this->unavailableResponse(404);
        }

        if ($asset->status !== ReviewRequestAssetStatus::ACTIVE) {
            return $this->unavailableResponse(410);
        }

        if (! $asset->isScannable()) {
            return $this->unavailableResponse(404);
        }

        $asset->recordScan();

        return redirect()->away($asset->review_link, 302, [
            'Cache-Control' => 'no-cache, no-store, must-revalidate',
            'X-Robots-Tag' => 'noindex',
        ]);
    }

    private function unavailableResponse(int $status): Response
    {
        return response(
            view('greplio.review-request-assets.unavailable', [
                'status' => $status,
            ]),
            $status,
        );
    }
}
