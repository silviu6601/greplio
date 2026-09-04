<?php

namespace App\Http\Controllers\Greplio;

use App\Models\Location;
use App\Models\LocationSeoSuggestion;
use App\Services\Greplio\VisualSynthesis\GreplioStep20GVisualPilotService;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Step 20G premium abstract review aid (internal, signature protected).
 */
class Step20GPremiumAbstractReviewController
{
    private const POST_IDS = [4372, 4373, 4374, 4375, 4376];

    public function show(): View
    {
        return view('greplio.step20g-premium-abstract-review', [
            'rows' => $this->rows(),
            'fVsGUrl' => \URL::signedRoute('review.step20g.contact', ['sheet' => 'fvsa'], null, false),
            'aVsBUrl' => \URL::signedRoute('review.step20g.contact', ['sheet' => 'avsb'], null, false),
        ]);
    }

    public function print(): View
    {
        return view('greplio.step20g-print-review', ['rows' => $this->rows()]);
    }

    public function contact(Request $request, string $sheet): BinaryFileResponse
    {
        $path = storage_path('app/greplio/review/step20g-'.($sheet === 'avsb' ? 'no-text-vs-headline' : 'step20f-vs-step20g').'-contact-sheet.png');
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
        $rows = [];
        foreach (self::POST_IDS as $postId) {
            $row = $this->rowFor($postId);
            if ($row !== null) {
                $rows[] = $row;
            }
        }

        return $rows;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function rowFor(int $postId): ?array
    {
        $post = LocationSeoSuggestion::query()->with('location')->find($postId);
        if ($post === null) {
            return null;
        }
        $metadata = is_array($post->metadata) ? $post->metadata : [];
        $run = is_array($metadata[GreplioStep20GVisualPilotService::STEP] ?? null)
            ? $metadata[GreplioStep20GVisualPilotService::STEP]
            : [];
        $concept = is_array($run['selected_concept'] ?? null) ? $run['selected_concept'] : [];
        $gate = is_array($run['gate'] ?? null) ? $run['gate'] : [];
        $evaluation = is_array($run['evaluation'] ?? null) ? $run['evaluation'] : [];
        $composite = is_array($run['composite'] ?? null) ? $run['composite'] : [];
        $evaluations = is_array($run['evaluations'] ?? null) ? $run['evaluations'] : [];
        $evidence = (string) ($run['previous_image_evidence_path'] ?? '');
        /** @var Location|null $location */
        $location = $post->location;
        $step20fUrl = $evidence !== '' && ! str_starts_with($evidence, 'missing:')
            ? \URL::signedRoute('review.step20g.evidence', ['file' => basename($evidence)], null, false)
            : null;

        return [
            'post_id' => (int) $post->id,
            'location_name' => (string) ($location?->name ?? ''),
            'copy' => (string) $post->suggested_post_text,
            'topic' => (string) $post->title,
            'language' => (string) ($post->language_code ?? ''),
            'accepted' => (bool) ($run['accepted'] ?? false),
            'step20f_image_url' => $step20fUrl,
            'background_url' => filled(data_get($run, 'background.url')) ? (string) data_get($run, 'background.url') : null,
            'composite_a_url' => filled($composite['url_a'] ?? null) ? (string) $composite['url_a'] : null,
            'composite_b_url' => filled($composite['url_b'] ?? null) ? (string) $composite['url_b'] : null,
            'final_image_url' => filled($post->post_image_url) ? (string) $post->post_image_url : null,
            'motif_family' => (string) ($run['motif_family'] ?? ''),
            'style_family' => (string) ($concept['style_family'] ?? ''),
            'abstraction_level' => (string) ($concept['abstraction_level'] ?? ''),
            'text_safe_area' => (string) ($concept['text_safe_area'] ?? ''),
            'headline' => (string) ($run['headline'] ?? ''),
            'unique_idea' => (string) ($concept['unique_visual_idea'] ?? ''),
            'visible_evidence' => array_map('strval', (array) ($evaluation['visible_evidence'] ?? [])),
            'gate' => $gate,
            'attempts' => max(1, count($evaluations)),
            'images_generated' => count($evaluations),
            'kernel' => $run['kernel'] ?? [],
        ];
    }

    public function evidence(Request $request, string $file): BinaryFileResponse
    {
        if (! preg_match('/^post-(\d+)-step20f-/', $file, $matches)) {
            abort(404);
        }
        $post = LocationSeoSuggestion::query()->find((int) $matches[1]);
        $metadata = is_array($post?->metadata) ? $post->metadata : [];
        $run = is_array($metadata[GreplioStep20GVisualPilotService::STEP] ?? null)
            ? $metadata[GreplioStep20GVisualPilotService::STEP]
            : [];
        $evidence = (string) ($run['previous_image_evidence_path'] ?? '');
        if ($post === null || $evidence === '' || str_starts_with($evidence, 'missing:') || basename($evidence) !== $file) {
            abort(404);
        }
        $path = storage_path('app/'.$evidence);
        abort_unless(is_file($path), 404);

        return response()->file($path, [
            'Content-Type' => 'image/png',
            'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
            'Pragma' => 'no-cache',
        ]);
    }
}
