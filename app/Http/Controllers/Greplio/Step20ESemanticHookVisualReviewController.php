<?php

namespace App\Http\Controllers\Greplio;

use App\Models\Location;
use App\Models\LocationSeoSuggestion;
use App\Services\Greplio\VisualSynthesis\GreplioStep20EVisualPilotService;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Step 20E semantic-hook review aid (internal, signature protected).
 *
 * Shows STEP20D FAILED vs STEP20E NEW for every pilot location, plus one
 * large individual review page per post. No provider calls on render.
 */
class Step20ESemanticHookVisualReviewController
{
    private const POST_IDS = [4207, 4208, 4209, 4210, 4211];

    public function show(): View
    {
        $rows = $this->rows();

        return view('greplio.step20e-semantic-hook-visual-review', [
            'rows' => $rows,
            'contactSheetUrl' => \URL::signedRoute('review.step20e.visual.image', ['kind' => 'contact', 'file' => 'sheet'], null, false),
        ]);
    }

    public function large(int $postId): View
    {
        $row = $this->rowFor($postId);
        abort_unless($row !== null, 404);

        return view('greplio.step20e-large-review', ['row' => $row]);
    }

    public function image(Request $request, string $kind, string $file): BinaryFileResponse
    {
        if ($kind === 'contact' && $file === 'sheet') {
            $path = storage_path('app/greplio/review/semantic-hook-visual-system-step20e-contact-sheet.png');
            abort_unless(is_file($path), 404);

            return $this->png($path);
        }

        if ($kind === 'evidence') {
            $postId = $this->postIdFromFile($file);
            $post = $postId !== null ? LocationSeoSuggestion::query()->find($postId) : null;
            $metadata = is_array($post?->metadata) ? $post->metadata : [];
            $run = is_array($metadata[GreplioStep20EVisualPilotService::STEP] ?? null)
                ? $metadata[GreplioStep20EVisualPilotService::STEP]
                : [];
            $evidence = (string) ($run['previous_image_evidence_path'] ?? '');
            if ($post === null || $evidence === '' || str_starts_with($evidence, 'missing:') || basename($evidence) !== $file) {
                abort(404);
            }
            $path = storage_path('app/'.$evidence);
            abort_unless(is_file($path), 404);

            return $this->png($path);
        }

        abort(404);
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
        $run = is_array($metadata[GreplioStep20EVisualPilotService::STEP] ?? null)
            ? $metadata[GreplioStep20EVisualPilotService::STEP]
            : [];
        $gate = is_array($run['gate'] ?? null) ? $run['gate'] : [];
        $evidence = (string) ($run['previous_image_evidence_path'] ?? '');
        /** @var Location|null $location */
        $location = $post->location;
        $oldUrl = $evidence !== '' && ! str_starts_with($evidence, 'missing:')
            ? \URL::signedRoute('review.step20e.visual.image', ['kind' => 'evidence', 'file' => basename($evidence)], null, false)
            : (filled($post->post_image_url) ? (string) $post->post_image_url : null);
        $evaluation = is_array($run['evaluation'] ?? null) ? $run['evaluation'] : [];

        return [
            'post_id' => (int) $post->id,
            'location_name' => (string) ($location?->name ?? ''),
            'copy' => (string) $post->suggested_post_text,
            'accepted' => (bool) ($run['accepted'] ?? false),
            'status' => (string) ($run['status'] ?? 'not_run'),
            'reason' => (string) ($run['reason'] ?? ''),
            'old_image_url' => $oldUrl,
            'new_image_url' => filled($post->post_image_url) ? (string) $post->post_image_url : null,
            'kernel' => $run['kernel'] ?? [],
            'visual_hook' => $run['visual_hook'] ?? [],
            'mode_plan' => $run['representation_mode_plan'] ?? [],
            'mode' => (string) ($run['representation_mode'] ?? ''),
            'unique_idea' => (string) ($run['unique_visual_idea'] ?? ''),
            'concept' => $run['selected_concept'] ?? null,
            'gate' => $gate,
            'visible_evidence' => array_map('strval', (array) ($evaluation['visible_evidence'] ?? [])),
            'attempts' => (int) ($run['attempts'] ?? 0),
            'images_generated' => (int) ($run['images_generated'] ?? 0),
            'images_rejected' => (int) ($run['images_rejected'] ?? 0),
            'diversity' => $run['diversity'] ?? [],
            'large_url' => \URL::signedRoute('review.step20e.visual.large', ['postId' => (int) $post->id], null, false),
        ];
    }

    private function postIdFromFile(string $file): ?int
    {
        if (! preg_match('/^post-(\d+)-(?:step20d|step20e)-/', $file, $matches)) {
            return null;
        }

        return (int) $matches[1];
    }

    private function png(string $path): BinaryFileResponse
    {
        return response()->file($path, [
            'Content-Type' => 'image/png',
            'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
            'Pragma' => 'no-cache',
        ]);
    }
}
