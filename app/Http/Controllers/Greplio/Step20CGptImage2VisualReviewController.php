<?php

namespace App\Http\Controllers\Greplio;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Step 20C GPT-Image-2 human visual review aid.
 *
 * The page and every image are reached only through signed routes; no pilot
 * image is exposed through a predictable public storage URL. The page shows
 * only safe bounded context (topic, vertical, business style, location mood,
 * model, specificity rule) and a human review checklist. It never shows API
 * keys, provider payloads, filesystem paths or private customer data.
 */
class Step20CGptImage2VisualReviewController
{
    private const PILOT_DIR = 'greplio/review/step20c-gpt-image-2-pilot';

    private const IMAGE_FILES = [
        'cleaning.png',
        'whitening.png',
        'implants.png',
        'seasonal.png',
        'step20c-gpt-image-2-contact-sheet.png',
    ];

    /**
     * @return array<int, array<string, string>>
     */
    private function pilotImages(): array
    {
        $disk = Storage::disk('local');
        $manifestPath = self::PILOT_DIR.'/manifest.json';

        if (! $disk->exists($manifestPath)) {
            return [];
        }

        $manifest = json_decode((string) $disk->get($manifestPath), true);
        $images = is_array($manifest['images'] ?? null) ? $manifest['images'] : [];
        $scenarioTitles = [
            'cleaning' => 'IMAGE 1 — Professional cleaning',
            'whitening' => 'IMAGE 2 — Teeth whitening',
            'implants' => 'IMAGE 3 — Dental implants',
            'seasonal' => 'IMAGE 4 — Seasonal / local dental post',
        ];

        $rows = [];
        foreach ($images as $image) {
            $key = is_array($image) ? (string) ($image['scenario'] ?? '') : '';
            $file = $key.'.png';

            if (! in_array($file, ['cleaning.png', 'whitening.png', 'implants.png', 'seasonal.png'], true)) {
                continue;
            }

            $rows[] = [
                'title' => $scenarioTitles[str_replace('.png', '', $file)] ?? ucfirst(str_replace('.png', '', $file)),
                'topic' => (string) ($image['topic'] ?? ''),
                'vertical' => (string) ($image['vertical'] ?? 'dental'),
                'business_style' => (string) ($image['business_style'] ?? ''),
                'location_mood' => (string) ($image['location_mood'] ?? ''),
                'model' => (string) ($image['model'] ?? 'gpt-image-2'),
                'specificity' => 'AI LEVELS 1-3 (post topic, industry, business + location mood only). AI must not invent actual premises, staff, products, results, signage or logos.',
                'url' => \URL::signedRoute('review.step20c.gpt2.visual.image', ['image' => $file], null, false),
            ];
        }

        return $rows;
    }

    public function show(): View
    {
        return view('greplio.step20c-gpt-image-2-visual-review', [
            'images' => $this->pilotImages(),
            'contactSheetUrl' => \URL::signedRoute('review.step20c.gpt2.visual.image', ['image' => 'step20c-gpt-image-2-contact-sheet.png'], null, false),
        ]);
    }

    public function image(Request $request, string $image): BinaryFileResponse
    {
        if (! in_array($image, self::IMAGE_FILES, true)) {
            abort(404);
        }

        $disk = Storage::disk('local');
        $path = $image === 'step20c-gpt-image-2-contact-sheet.png'
            ? 'greplio/review/'.$image
            : self::PILOT_DIR.'/'.$image;

        if (! $disk->exists($path)) {
            abort(404);
        }

        return response()
            ->file($disk->path($path), [
                'Content-Type' => 'image/png',
                'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
                'Pragma' => 'no-cache',
            ]);
    }
}
