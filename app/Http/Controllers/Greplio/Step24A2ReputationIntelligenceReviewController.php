<?php

namespace App\Http\Controllers\Greplio;

use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Step 24A.2 reputation distribution + location intelligence review aid
 * (signed URL). Screenshot package only — no database access, no provider
 * calls.
 */
class Step24A2ReputationIntelligenceReviewController
{
    private const DIRECTORY = 'app/greplio/review/step24a2-dashboard';

    /**
     * @var array<int, string>
     */
    private const FILES = [
        'live-desktop-top.png',
        'live-desktop-full.png',
        'live-desktop-distribution.png',
        'live-desktop-locations.png',
        'live-desktop-location-expanded.png',
        'live-mobile-top.png',
        'live-mobile-distribution.png',
        'live-mobile-locations.png',
        'demo-desktop-top.png',
        'single-desktop-top.png',
        'single-desktop-distribution.png',
        'single-mobile-top.png',
        'contact-sheet.png',
    ];

    public function show(): View
    {
        $images = [];

        foreach (self::FILES as $file) {
            $key = str_replace(['-', '.png'], ['_', ''], $file);
            $images[$key] = \URL::signedRoute('review.step24a2.dashboard.image', ['file' => $file], null, false);
        }

        return view('greplio.step24a2-reputation-intelligence-review', ['images' => $images]);
    }

    public function image(Request $request, string $file): BinaryFileResponse
    {
        abort_unless(in_array($file, self::FILES, true), 404);

        $path = storage_path(self::DIRECTORY.'/'.$file);
        abort_unless(is_file($path), 404);

        return response()->file($path, [
            'Content-Type' => 'image/png',
            'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
        ]);
    }
}
