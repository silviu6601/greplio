<?php

namespace App\Http\Controllers\Greplio;

use App\Console\Commands\Greplio\Step20CRealMultiLocationPilotCommand;
use App\Models\BusinessProfileSnapshot;
use App\Models\Location;
use App\Models\LocationSeoSuggestion;
use App\Services\Greplio\GoogleContentManagerDecisionService;
use App\Services\Greplio\GoogleContentManagerVisualServices;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Step 20C real multi-location pilot review aid (internal, signature
 * protected). Shows the pilot drafts with copy, schedule, image source and
 * publish readiness. No customer data, provider payloads or secrets are
 * rendered.
 */
class Step20CRealMultiLocationPilotReviewController
{
    public function __construct(
        private readonly GoogleContentManagerDecisionService $decisionService,
        private readonly GoogleContentManagerVisualServices $visualServices,
    ) {}

    public function show(): View
    {
        $posts = LocationSeoSuggestion::query()
            ->with('location')
            ->where('metadata->pilot->marker', Step20CRealMultiLocationPilotCommand::PILOT_MARKER)
            ->orderBy('location_id')
            ->get();

        $rows = $posts->map(function (LocationSeoSuggestion $post): array {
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
            $manager = is_array($post->metadata['manager'] ?? null) ? $post->metadata['manager'] : [];
            $image = is_array($manager['image'] ?? null) ? $manager['image'] : [];
            $decision = $location !== null ? $this->decisionService->needsContent($location) : [];
            $imageSource = (string) ($image['image_source'] ?? 'NO_IMAGE');
            $media = $post->getMedia('post_image')->first();
            $imageUrl = $media !== null
                ? $media->getUrl()
                : (filled($post->post_image_url)
                    ? (string) $post->post_image_url
                    : (filled($post->generated_image_path)
                        ? Storage::disk('public')->url((string) $post->generated_image_path)
                        : null));

            return [
                'post_id' => (int) $post->id,
                'location_id' => (int) $post->location_id,
                'location_name' => (string) ($location?->name ?? ''),
                'location_city' => (string) ($location?->city ?? ''),
                'vertical' => (string) ($policy['label'] ?? 'General'),
                'topic' => (string) $post->title,
                'copy' => (string) $post->suggested_post_text,
                'scheduled_for' => filled($post->scheduled_for) ? Carbon::parse((string) $post->scheduled_for)->toDateTimeString() : null,
                'status' => (string) ($post->publish_status ?: 'draft'),
                'image_source' => $imageSource,
                'image_model' => (string) ($image['image_model'] ?? 'N/A'),
                'image_quality' => $imageSource === 'NO_IMAGE' ? 'N/A' : (string) config('services.greplio.google_post_image_quality', 'high'),
                'image_archetype' => (string) ($image['visual_archetype'] ?? 'N/A'),
                'image_url' => $imageUrl,
                'can_publish_now' => ($decision['can_publish_now'] ?? false) === true,
                'publish_blocker' => $decision['publish_blocker'] ?? null,
            ];
        })->values();

        return view('greplio.step20c-real-multilocation-pilot-review', [
            'rows' => $rows,
            'allHaveImages' => $rows->every(fn (array $row): bool => $row['image_url'] !== null),
            'contactSheetUrl' => \URL::signedRoute('review.step20c.realpilot.contact', [], null, false),
        ]);
    }

    public function contactSheet(Request $request): BinaryFileResponse
    {
        $path = storage_path('app/greplio/review/real-multilocation-post-pilot-step20c-contact-sheet.png');
        if (! file_exists($path)) {
            abort(404);
        }

        return response()
            ->file($path, [
                'Content-Type' => 'image/png',
                'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
                'Pragma' => 'no-cache',
            ]);
    }
}
