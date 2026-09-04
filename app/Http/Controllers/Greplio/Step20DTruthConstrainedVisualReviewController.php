<?php

namespace App\Http\Controllers\Greplio;

use App\Models\BusinessProfileSnapshot;
use App\Models\Location;
use App\Models\LocationSeoSuggestion;
use App\Services\Greplio\GoogleContentManagerVisualServices;
use App\Services\Greplio\VisualSynthesis\GreplioStep20DVisualPilotService;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Step 20D truth-constrained visual review aid (internal, signature
 * protected). Shows OLD current image vs NEW truth-constrained candidate for
 * each pilot location with the persisted kernel, concept and gate scores.
 * No provider calls happen on render.
 */
class Step20DTruthConstrainedVisualReviewController
{
    public function __construct(
        private readonly GoogleContentManagerVisualServices $visualServices,
    ) {}

    public function show(): View
    {
        $records = LocationSeoSuggestion::query()
            ->with('location')
            ->whereIn('id', [4207, 4208, 4209, 4210, 4211])
            ->orderBy('location_id')
            ->get();

        $rows = $records->map(function (LocationSeoSuggestion $post): array {
            /** @var Location|null $location */
            $location = $post->location;
            $snapshot = $location !== null
                ? BusinessProfileSnapshot::query()
                    ->where('tenant_id', $post->tenant_id)
                    ->where('location_id', $location->id)
                    ->latest('synced_at')
                    ->first()
                : null;
            $policy = $this->visualServices->verticalPolicy((string) ($snapshot?->primary_category ?: ''));
            $metadata = is_array($post->metadata) ? $post->metadata : [];
            $manager = is_array($metadata['manager'] ?? null) ? $metadata['manager'] : [];
            $image = is_array($manager['image'] ?? null) ? $manager['image'] : [];
            $run = is_array($metadata[GreplioStep20DVisualPilotService::STEP] ?? null)
                ? $metadata[GreplioStep20DVisualPilotService::STEP]
                : [];
            $attempts = is_array($metadata[GreplioStep20DVisualPilotService::STEP.'_attempts'] ?? null)
                ? $metadata[GreplioStep20DVisualPilotService::STEP.'_attempts']
                : [];
            $gate = is_array($run['gate'] ?? null) ? $run['gate'] : [];
            $evidence = (string) ($run['previous_image_evidence_path'] ?? '');
            $oldUrl = $evidence !== '' && ! str_starts_with($evidence, 'missing:')
                ? \URL::signedRoute('review.step20d.visual.image', ['kind' => 'evidence', 'file' => basename($evidence)], null, false)
                : (filled($post->post_image_url) ? (string) $post->post_image_url : null);

            return [
                'post_id' => (int) $post->id,
                'location_id' => (int) $post->location_id,
                'location_name' => (string) ($location?->name ?? ''),
                'vertical' => (string) ($policy['label'] ?? 'General'),
                'copy' => (string) $post->suggested_post_text,
                'old_image_url' => $oldUrl,
                'new_image_url' => filled($post->post_image_url) ? (string) $post->post_image_url : null,
                'new_image_path' => filled($post->generated_image_path) ? (string) $post->generated_image_path : null,
                'accepted' => (bool) ($run['accepted'] ?? false),
                'status' => (string) ($run['status'] ?? 'not_run'),
                'kernel' => $run['kernel'] ?? [],
                'selected_concept' => $run['selected_concept'] ?? null,
                'specificity' => $run['specificity_budget'] ?? [],
                'gate' => $gate,
                'attempts' => (int) ($run['attempts'] ?? 0),
                'images_generated' => (int) ($run['images_generated'] ?? 0),
                'images_rejected' => (int) ($run['images_rejected'] ?? 0),
                'attempt_count' => count($attempts),
                'reason' => (string) ($run['reason'] ?? ''),
                'semantic_score_source' => (string) ($run['semantic_score_source'] ?? 'vlm_judge_v1'),
            ];
        })->values();

        return view('greplio.step20d-truth-constrained-visual-review', [
            'rows' => $rows,
            'contactSheetUrl' => \URL::signedRoute('review.step20d.visual.image', ['kind' => 'contact', 'file' => 'sheet'], null, false),
        ]);
    }

    public function image(Request $request, string $kind, string $file): BinaryFileResponse
    {
        if ($kind === 'contact' && $file === 'sheet') {
            $path = storage_path('app/greplio/review/truth-constrained-visual-synthesis-step20d-contact-sheet.png');
            if (! file_exists($path)) {
                abort(404);
            }

            return $this->png($path);
        }

        if ($kind === 'evidence') {
            $postId = $this->postIdFromEvidenceFile($file);
            $post = $postId !== null ? LocationSeoSuggestion::query()->find($postId) : null;
            $metadata = is_array($post?->metadata) ? $post->metadata : [];
            $run = is_array($metadata[GreplioStep20DVisualPilotService::STEP] ?? null)
                ? $metadata[GreplioStep20DVisualPilotService::STEP]
                : [];
            $evidence = (string) ($run['previous_image_evidence_path'] ?? '');
            if ($post === null || $evidence === '' || str_starts_with($evidence, 'missing:') || basename($evidence) !== $file) {
                abort(404);
            }
            $path = storage_path('app/'.$evidence);
            if (! file_exists($path) || ! is_file($path)) {
                abort(404);
            }

            return $this->png($path);
        }

        abort(404);
    }

    private function postIdFromEvidenceFile(string $file): ?int
    {
        if (! preg_match('/^post-(\d+)-old-/', $file, $matches)) {
            return null;
        }

        return (int) $matches[1];
    }

    private function png(string $path): BinaryFileResponse
    {
        return response()
            ->file($path, [
                'Content-Type' => 'image/png',
                'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
                'Pragma' => 'no-cache',
            ]);
    }
}
