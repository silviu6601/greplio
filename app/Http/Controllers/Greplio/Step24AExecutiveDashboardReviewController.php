<?php

namespace App\Http\Controllers\Greplio;

use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Step 24A at-a-glance executive dashboard review aid (internal, signed URL).
 *
 * Serves the BEFORE/AFTER screenshot package and a deterministic contact
 * sheet for human visual review. No database access, no provider calls.
 */
class Step24AExecutiveDashboardReviewController
{
    private const DIRECTORY = 'app/greplio/review/step24a-dashboard';

    /**
     * @var array<int, string>
     */
    private const FILES = [
        'before-live-desktop.png',
        'before-live-mobile.png',
        'after-live-desktop.png',
        'after-live-desktop-full.png',
        'after-live-mobile.png',
        'after-demo-desktop.png',
        'after-demo-mobile.png',
        'after-single-desktop.png',
        'after-single-mobile.png',
        'contact-sheet.png',
    ];

    public function show(): View
    {
        return view('greplio.step24a-executive-dashboard-review', [
            'images' => [
                'before_live_desktop' => $this->imageUrl('before-live-desktop.png'),
                'before_live_mobile' => $this->imageUrl('before-live-mobile.png'),
                'after_live_desktop' => $this->imageUrl('after-live-desktop.png'),
                'after_live_desktop_full' => $this->imageUrl('after-live-desktop-full.png'),
                'after_live_mobile' => $this->imageUrl('after-live-mobile.png'),
                'after_demo_desktop' => $this->imageUrl('after-demo-desktop.png'),
                'after_demo_mobile' => $this->imageUrl('after-demo-mobile.png'),
                'after_single_desktop' => $this->imageUrl('after-single-desktop.png'),
                'after_single_mobile' => $this->imageUrl('after-single-mobile.png'),
                'contact_sheet' => $this->imageUrl('contact-sheet.png'),
            ],
        ]);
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

    private function imageUrl(string $file): string
    {
        return \URL::signedRoute('review.step24a.dashboard.image', ['file' => $file], null, false);
    }
}
