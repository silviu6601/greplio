<?php

namespace App\Http\Controllers\Greplio;

use App\Models\Location;
use App\Models\LocationSeoSuggestion;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Step 20M.2 primary post theme refinement review aid (internal, signature
 * protected). Render performs no provider calls.
 */
class Step20M2PrimaryThemeReviewController
{
    private const POST_IDS = [4372, 4373, 4374, 4375, 4376];

    public function show(): View
    {
        return view('greplio.step20m2-primary-theme-review', [
            'rows' => $this->rows(),
        ]);
    }

    public function print(): View
    {
        return view('greplio.step20m2-print-review', [
            'rows' => $this->rows(),
        ]);
    }

    public function contact(Request $request, string $sheet): BinaryFileResponse
    {
        $fileName = match ($sheet) {
            'm2-only' => 'step20m2-only-contact-sheet.png',
            'm1-vs-m2' => 'step20m1-vs-step20m2-comparison-contact-sheet.png',
            default => null,
        };
        if ($fileName === null) {
            abort(404);
        }
        $path = storage_path('app/greplio/review/'.$fileName);
        abort_unless(is_file($path), 404);

        return response()->file($path, [
            'Content-Type' => 'image/png',
            'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
            'Pragma' => 'no-cache',
        ]);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function rows(): array
    {
        $records = $this->manifestRecords('greplio/review/step20m2/current/manifest.json');
        $m1Records = $this->manifestRecords('greplio/review/step20m1/current/manifest.json');
        $rows = [];
        foreach (self::POST_IDS as $postId) {
            $post = LocationSeoSuggestion::query()->with('location')->find($postId);
            if ($post === null) {
                continue;
            }
            $record = $records[$postId] ?? [];
            $m1Record = $m1Records[$postId] ?? [];
            /** @var Location|null $location */
            $location = $post->location;
            $imagePath = (string) ($record['image_path'] ?? '');
            $m1ImagePath = (string) ($m1Record['image_path'] ?? '');
            $rows[] = [
                'post_id' => (int) $post->id,
                'location_name' => (string) ($location?->name ?? ''),
                'post_text' => (string) $post->suggested_post_text,
                'business_category' => (string) ($record['business_category'] ?? ''),
                'category_context' => (string) ($record['category_context'] ?? ''),
                'old_post_theme' => (string) ($m1Record['post_theme'] ?? ''),
                'primary_post_theme' => (string) ($record['primary_post_theme'] ?? ''),
                'exact_prompt' => (string) ($record['exact_final_prompt'] ?? ''),
                'prompt_version' => (string) ($record['prompt_version'] ?? ''),
                'old_image_url' => $m1ImagePath !== '' ? Storage::disk('public')->url($m1ImagePath) : null,
                'image_url' => $imagePath !== '' ? Storage::disk('public')->url($imagePath) : null,
                'image_sha256' => (string) ($record['image_sha256'] ?? ''),
                'generated_at' => (string) ($record['generated_at'] ?? ''),
                'theme_provider' => (string) ($record['theme_provider'] ?? ''),
                'theme_model' => (string) ($record['theme_model'] ?? ''),
                'theme_calls' => (int) ($record['theme_calls'] ?? 0),
                'model' => (string) ($record['model'] ?? ''),
                'quality' => (string) ($record['quality'] ?? ''),
                'size' => (string) ($record['size'] ?? ''),
            ];
        }

        return $rows;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function manifestRecords(string $path): array
    {
        $fullPath = storage_path('app/'.$path);
        if (! is_file($fullPath)) {
            return [];
        }
        $payload = json_decode((string) file_get_contents($fullPath), true);
        $records = [];
        foreach ((array) ($payload['records'] ?? []) as $record) {
            if (is_array($record)) {
                $records[(int) ($record['post_id'] ?? 0)] = $record;
            }
        }

        return $records;
    }
}
