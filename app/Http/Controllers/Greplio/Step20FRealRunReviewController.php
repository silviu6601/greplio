<?php

namespace App\Http\Controllers\Greplio;

use App\Console\Commands\Greplio\Step20FRealEndToEndRunCommand;
use App\Models\Location;
use App\Models\LocationSeoSuggestion;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Step 20F real run review aid (internal, signature protected). Shows the
 * five new drafts with copy + Step20E image pipeline results. No provider
 * calls on render.
 */
class Step20FRealRunReviewController
{
    public function show(): View
    {
        return view('greplio.step20f-real-run-review', ['rows' => $this->rows()]);
    }

    public function print(): View
    {
        return view('greplio.step20f-print-review', ['rows' => $this->rows()]);
    }

    public function contactSheet(Request $request): BinaryFileResponse
    {
        $path = storage_path('app/greplio/review/step20f-real-5-location-contact-sheet.png');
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
            ->where('metadata->pilot->marker', Step20FRealEndToEndRunCommand::MARKER)
            ->orderBy('location_id')
            ->get();

        return $posts->map(function (LocationSeoSuggestion $post): array {
            $metadata = is_array($post->metadata) ? $post->metadata : [];
            $run = is_array($metadata['step20e_semantic_hook_visual_system_v1'] ?? null)
                ? $metadata['step20e_semantic_hook_visual_system_v1']
                : [];
            $gate = is_array($run['gate'] ?? null) ? $run['gate'] : [];
            $evaluation = is_array($run['evaluation'] ?? null) ? $run['evaluation'] : [];
            /** @var Location|null $location */
            $location = $post->location;

            return [
                'post_id' => (int) $post->id,
                'location_id' => (int) $post->location_id,
                'location_name' => (string) ($location?->name ?? ''),
                'topic' => (string) $post->title,
                'copy' => (string) $post->suggested_post_text,
                'language' => (string) ($post->language_code ?? ''),
                'scheduled_for' => $post->scheduled_for !== null ? Carbon::parse((string) $post->scheduled_for)->toDateTimeString() : null,
                'status' => (string) ($post->publish_status ?: 'draft'),
                'image_url' => filled($post->post_image_url) ? (string) $post->post_image_url : null,
                'image_model' => (string) config('services.greplio.google_post_image_model', 'gpt-image-2'),
                'image_quality' => (string) config('services.greplio.google_post_image_quality', 'high'),
                'image_attempts' => (int) ($run['attempts'] ?? 0),
                'kernel' => $run['kernel'] ?? [],
                'visual_hook' => $run['visual_hook'] ?? [],
                'mode' => (string) ($run['representation_mode'] ?? ''),
                'unique_idea' => (string) ($run['unique_visual_idea'] ?? ''),
                'concept' => $run['selected_concept'] ?? null,
                'gate' => $gate,
                'visible_evidence' => array_map('strval', (array) ($evaluation['visible_evidence'] ?? [])),
                'text_provider' => (string) $post->ai_provider,
                'text_model' => (string) $post->ai_model,
                'text_attempts' => (int) data_get($post->metadata, 'pilot.text_attempts', 1),
            ];
        })->values()->all();
    }
}
