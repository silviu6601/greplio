<?php

namespace App\Http\Controllers\Greplio;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Step 20C human-first GPT-Image-2 visual review aid.
 *
 * Shows the OLD FAILED pilot images next to the NEW human-first corrected
 * images with a human checklist for the new images. Every page and image
 * request is signature-protected; no pilot image is exposed through a
 * predictable public URL and no private customer data is rendered.
 */
class Step20CHumanFirstVisualReviewController
{
    private const OLD_PILOT_DIR = 'greplio/review/step20c-gpt-image-2-pilot';

    private const NEW_PILOT_DIR = 'greplio/review/step20c-human-first-gpt-image-2-pilot';

    private const IMAGE_FILES = [
        'cleaning.png',
        'whitening.png',
        'implants.png',
        'seasonal.png',
    ];

    private const CONTACT_SHEET = 'step20c-human-first-gpt-image-2-contact-sheet.png';

    /**
     * @return array<int, array<string, string>>
     */
    private function pilotRows(): array
    {
        $disk = Storage::disk('local');
        $manifest = json_decode((string) $disk->get(self::NEW_PILOT_DIR.'/manifest.json'), true);
        $images = is_array($manifest['images'] ?? null) ? $manifest['images'] : [];
        $titles = [
            'cleaning' => 'IMAGE 1 — Professional cleaning',
            'whitening' => 'IMAGE 2 — Teeth whitening',
            'implants' => 'IMAGE 3 — Dental implants',
            'seasonal' => 'IMAGE 4 — Seasonal dental reminder',
        ];
        $archetypeLabels = [
            'HUMAN_LIFESTYLE' => 'Human lifestyle',
            'HUMAN_PORTRAIT' => 'Human portrait',
            'FAMILY_LIFESTYLE' => 'Family lifestyle',
            'GENERAL_WELLNESS' => 'General wellness',
            'SEASONAL_LIFESTYLE' => 'Seasonal lifestyle',
            'ABSTRACT_CONCEPT' => 'Abstract concept',
        ];

        $rows = [];
        foreach ($images as $image) {
            $scenario = is_array($image) ? (string) ($image['scenario'] ?? '') : '';
            $file = $scenario.'.png';
            if (! in_array($file, self::IMAGE_FILES, true)) {
                continue;
            }

            $archetype = (string) ($image['visual_archetype'] ?? 'HUMAN_LIFESTYLE');
            $rows[] = [
                'title' => $titles[$scenario] ?? ucfirst($scenario),
                'old_url' => \URL::signedRoute('review.step20c.humanfirst.visual.image', ['set' => 'old', 'image' => $file], null, false),
                'new_url' => \URL::signedRoute('review.step20c.humanfirst.visual.image', ['set' => 'new', 'image' => $file], null, false),
                'topic' => (string) ($image['topic'] ?? ''),
                'archetype' => $archetypeLabels[$archetype] ?? ucwords(strtolower(str_replace('_', ' ', $archetype))),
                'subject' => (string) ($image['subject'] ?? ''),
                'location_mood' => (string) ($image['location_mood'] ?? ''),
                'model' => 'gpt-image-2 · quality high · 1024×1024',
                'specificity' => 'Benefit-first, human-first editorial lifestyle imagery. AI never depicts actual premises, staff, patients, products, results, signage or logos.',
            ];
        }

        return $rows;
    }

    public function show(): View
    {
        return view('greplio.step20c-human-first-gpt-image-2-visual-review', [
            'rows' => $this->pilotRows(),
            'contactSheetUrl' => \URL::signedRoute('review.step20c.humanfirst.visual.image', ['set' => 'contact', 'image' => 'sheet'], null, false),
        ]);
    }

    public function image(Request $request, string $set, string $image): BinaryFileResponse
    {
        $disk = Storage::disk('local');
        $path = match (true) {
            $set === 'old' && in_array($image, self::IMAGE_FILES, true) => self::OLD_PILOT_DIR.'/'.$image,
            $set === 'new' && in_array($image, self::IMAGE_FILES, true) => self::NEW_PILOT_DIR.'/'.$image,
            $set === 'contact' && $image === 'sheet' => 'greplio/review/'.self::CONTACT_SHEET,
            default => null,
        };

        if ($path === null || ! $disk->exists($path)) {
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
