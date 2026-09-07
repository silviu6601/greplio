<?php

namespace App\Http\Controllers\Greplio;

use App\Console\Commands\Greplio\Step20NRealM3ProductionRunCommand;
use App\Models\BusinessProfileSnapshot;
use App\Models\Location;
use App\Models\LocationSeoSuggestion;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Step 20N real M.3 production run review aid (internal, signature
 * protected). Shows ONLY the new Step 20N production posts. Render performs
 * no provider calls.
 */
class Step20NProductionReviewController
{
    public function show(): View
    {
        return view('greplio.step20n-production-review', [
            'rows' => $this->rows(),
        ]);
    }

    public function print(): View
    {
        return view('greplio.step20n-print-review', [
            'rows' => $this->rows(),
        ]);
    }

    public function contact(Request $request, string $sheet): BinaryFileResponse
    {
        $fileName = match ($sheet) {
            'sheet' => 'step20n-only-contact-sheet.png',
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
        $posts = LocationSeoSuggestion::query()
            ->with('location')
            ->where('metadata->pilot->marker', Step20NRealM3ProductionRunCommand::MARKER)
            ->whereIn('publish_status', ['draft', 'ready', 'scheduled'])
            ->orderBy('location_id')
            ->get();
        $rows = [];
        foreach ($posts as $post) {
            /** @var Location|null $postLocation */
            $postLocation = $post->location;
            $metadata = is_array($post->metadata) ? $post->metadata : [];
            $manager = is_array($metadata['manager'] ?? null) ? $metadata['manager'] : [];
            $imageMeta = is_array($manager['image'] ?? null) ? $manager['image'] : [];
            $imageRecords = is_array($metadata[Step20NRealM3ProductionRunCommand::STEP.'.images'] ?? null)
                ? $metadata[Step20NRealM3ProductionRunCommand::STEP.'.images']
                : [];
            $imageRecord = is_array(end($imageRecords)) ? end($imageRecords) : [];
            $corrections = is_array($metadata[Step20NRealM3ProductionRunCommand::STEP.'.corrections'] ?? null)
                ? $metadata[Step20NRealM3ProductionRunCommand::STEP.'.corrections']
                : [];
            $correction = is_array(end($corrections)) ? end($corrections) : [];
            $copyCorrection = is_array($metadata['copy_corrections'] ?? null) ? $metadata['copy_corrections'] : [];
            $copyCorrectionRow = is_array(end($copyCorrection)) ? end($copyCorrection) : [];
            $snapshot = BusinessProfileSnapshot::query()
                ->where('location_id', $post->location_id)
                ->latest('id')
                ->first();
            $imagePath = (string) ($post->generated_image_path ?? '');
            $rows[] = [
                'post_id' => (int) $post->id,
                'location_id' => (int) $post->location_id,
                'location_name' => (string) ($postLocation?->name ?? ''),
                'business_category' => (string) ($snapshot?->primary_category ?? ''),
                'language_code' => (string) ($post->language_code ?? ''),
                'topic' => (string) $post->title,
                'post_text' => (string) $post->suggested_post_text,
                'scheduled_for' => $post->scheduled_for !== null
                    ? Carbon::parse((string) $post->scheduled_for)->toDateTimeString()
                    : null,
                'publish_status' => (string) $post->publish_status,
                'category_context' => (string) ($imageMeta['category_context'] ?? ''),
                'primary_post_theme' => (string) ($imageMeta['primary_post_theme'] ?? ''),
                'image_strategy' => (string) ($imageMeta['image_strategy'] ?? ''),
                'exact_prompt' => (string) ($imageRecord['exact_prompt'] ?? ''),
                'image_source' => (string) ($imageMeta['image_source'] ?? ''),
                'image_model' => (string) ($imageMeta['image_model'] ?? ''),
                'image_quality' => (string) ($imageMeta['image_quality'] ?? ''),
                'image_size' => (string) ($imageMeta['image_size'] ?? ''),
                'image_attempts' => (int) ($imageMeta['attempts'] ?? 0),
                'image_sha256' => $imagePath !== '' ? hash_file('sha256', (string) Storage::disk('public')->path($imagePath)) : null,
                'image_url' => $imagePath !== '' ? Storage::disk('public')->url($imagePath) : null,
                'previous_image_url' => (string) ($correction['previous_image_url'] ?? $imageMeta['previous_image_url'] ?? '') !== ''
                    ? Storage::disk('public')->url((string) ($correction['previous_image_path'] ?? $imageMeta['previous_image_path'] ?? ''))
                    : null,
                'previous_copy' => (string) ($copyCorrectionRow['previous_copy'] ?? ''),
            ];
        }

        return $rows;
    }
}
