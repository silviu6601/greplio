<?php

namespace App\Http\Controllers\Greplio;

use App\Models\ReviewRequestAsset;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class ReviewRequestAssetScanController
{
    /**
     * Handle a QR scan redirect.
     *
     * Finds the asset by public_key, records the scan if active/valid,
     * and redirects to the review link.
     */
    public function __invoke(Request $request, string $publicKey): RedirectResponse
    {
        $asset = ReviewRequestAsset::query()
            ->where('public_key', $publicKey)
            ->first();

        if ($asset === null || ! $asset->isScannable()) {
            return redirect()->away($this->fallbackUrl());
        }

        $asset->recordScan();

        return redirect()->away($asset->review_link, 302, [
            'Cache-Control' => 'no-cache, no-store, must-revalidate',
            'X-Robots-Tag' => 'noindex',
        ]);
    }

    private function fallbackUrl(): string
    {
        return 'https://www.google.com/search';
    }
}
