<?php

namespace App\Console\Commands\Greplio;

use App\Constants\LocationStatus;
use App\Models\Location;
use App\Models\LocationSeoSuggestion;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Greplio\Access\LocationAccessService;
use App\Services\Greplio\BundleGooglePostPublisher;
use App\Services\Greplio\GreplioContentFamilyDiversityService;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Step 20N.1 — content diversity + dynamic fact hygiene dry run.
 *
 * No copy generation, no image generation, no persistence: reports the
 * candidates that WOULD be selected next for each active location using the
 * evidence-first content-family diversity layer.
 */
class Step20N1ContentDiversityDryRunCommand extends Command
{
    protected $signature = 'greplio:step20n1-content-diversity-dry-run
                            {email=tomtoe6600@gmail.com : Exact user email}';

    protected $description = 'Step 20N.1 content-family diversity dry run (read-only, no AI, no writes)';

    public function __construct(
        private readonly LocationAccessService $locationAccess,
        private readonly GreplioContentFamilyDiversityService $diversityService,
    ) {
        parent::__construct();
    }

    public function handle(): int
    {
        $user = User::query()->where('email', $this->argument('email'))->first();
        if ($user === null) {
            $this->error('USER_NOT_FOUND');

            return self::FAILURE;
        }
        $locations = $this->authorizedActiveLocations($user);
        if ($locations->isEmpty()) {
            $this->error('NO_ACTIVE_AUTHORIZED_LOCATIONS');

            return self::FAILURE;
        }

        $this->auditStep20N($locations);

        $candidatesByLocation = [];
        foreach ($locations as $location) {
            $candidatesByLocation[$location->id] = collect($this->freshCandidatesFor($location));
        }
        $batch = $this->diversityService->selectBatch($locations->values(), $candidatesByLocation);

        $this->line('=== DRY RUN — next topic WOULD BE selected as follows (nothing persisted) ===');
        foreach ($locations as $location) {
            $row = $batch['selected'][$location->id] ?? null;
            if ($row === null) {
                $this->line('  '.$location->id.' '.$location->name.' | NO STRONG CANDIDATE');

                continue;
            }
            $recent = $this->diversityService->recentFamilies($location);
            $this->line('== '.$location->id.' '.$location->name);
            $this->line('   CANDIDATE_TOPICS_AVAILABLE: '.count($candidatesByLocation[$location->id]));
            $this->line('   SELECTED_TOPIC: '.Str::limit((string) $row['candidate']->title, 140));
            $this->line('   CONTENT_FAMILY: '.$row['family']);
            $this->line('   CUSTOMER_VALUE_REASON: '.$row['value_reason']);
            $this->line('   EVIDENCE: candidate '.$row['candidate']->id.' | type '.$row['candidate']->suggestion_type.' | signals '.implode(',', $row['signals'] ?: ['none']));
            $this->line('   RECENT_FAMILIES: '.implode(' > ', $recent ?: ['none']));
            $this->line('   DIVERSITY_ADJUSTMENT: '.$row['diversity_penalty']);
            $this->line('   WHY_WINNER: '.$row['why']);
        }

        $this->info('LOCATION_COUNT: '.$locations->count());
        $this->info('SELECTED_CONTENT_FAMILIES: '.implode(' | ', $batch['families']));
        $this->info('UNIQUE_FAMILIES: '.$batch['concentration']['unique_count']);
        $this->info('BATCH_CONTENT_FAMILY_CONCENTRATION: '.$batch['concentration']['concentration']);
        $feedbackCount = count(array_filter($batch['families'], fn (string $family): bool => $family === GreplioContentFamilyDiversityService::FAMILY_REPUTATION_FEEDBACK));
        $this->info('REVIEW_FEEDBACK_FAMILY_COUNT: '.$feedbackCount);
        $this->info('NEW_POSTS: 0 · NEW_IMAGES: 0 · GOOGLE_PUBLICATIONS: 0');

        return self::SUCCESS;
    }

    /**
     * @param  Collection<int, Location>  $locations
     */
    private function auditStep20N(Collection $locations): void
    {
        $posts = LocationSeoSuggestion::query()
            ->with('location')
            ->where('tenant_id', $locations->first()?->tenant_id ?? 2)
            ->where('metadata->pilot->marker', 'STEP20N_REAL_M3_PRODUCTION_20260907')
            ->orderBy('location_id')
            ->get();
        $this->line('=== STEP20N POST AUDIT (4836-4840) ===');
        foreach ($posts as $post) {
            /** @var Location|null $postLocation */
            $postLocation = $post->location;
            $source = $post->post_source_record_id ? LocationSeoSuggestion::query()->find($post->post_source_record_id) : null;
            $family = $source !== null ? $this->diversityService->classify($source)['family'] : 'n/a';
            $this->line('  post '.$post->id.' | '.($postLocation?->name ?? '-').' | source='.($source?->id ?? '-').' | source_type='.($source?->suggestion_type ?? '-').' | family='.$family);
            $this->line('     source_title: '.Str::limit((string) ($source?->title ?? '-'), 120));
        }
        $this->line('WHY_FEEDBACK_DOMINATED: candidate queue titles are heavily review/service themed and the Step 20N operator ranked candidates by title usefulness keywords with no content-family memory and no diversity penalty; recent published/scheduled content history was not considered in the operator ranking.');
    }

    /**
     * @return Collection<int, Location>
     */
    private function authorizedActiveLocations(User $user): Collection
    {
        $locations = collect();
        foreach ($user->tenants as $tenant) {
            /** @var Tenant $tenant */
            if (! $this->locationAccess->canViewAllLocations($user, $tenant)) {
                continue;
            }
            $locations = $locations->merge(
                Location::query()
                    ->where('tenant_id', $tenant->id)
                    ->where('status', LocationStatus::ACTIVE)
                    ->orderBy('id')
                    ->get(),
            );
        }

        return $locations->unique('id')->values();
    }

    /**
     * @return array<int, LocationSeoSuggestion>
     */
    private function freshCandidatesFor(Location $location): array
    {
        $consumed = LocationSeoSuggestion::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->whereIn('publish_status', [
                BundleGooglePostPublisher::STATUS_DRAFT,
                BundleGooglePostPublisher::STATUS_READY,
                BundleGooglePostPublisher::STATUS_SCHEDULED,
                BundleGooglePostPublisher::STATUS_SUBMITTED,
                BundleGooglePostPublisher::STATUS_PUBLISHED,
            ])
            ->whereNotNull('post_source_record_id')
            ->pluck('post_source_record_id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();

        $pilotSourceIds = LocationSeoSuggestion::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->where('metadata->pilot->marker', 'like', 'STEP20%')
            ->get()
            ->map(fn (LocationSeoSuggestion $post): ?int => data_get($post->metadata, 'pilot.candidate_id'))
            ->filter()
            ->map(fn (mixed $id): int => (int) $id)
            ->all();

        $recentTitles = $this->recentTitleFingerprints($location);
        $found = [];
        $candidates = LocationSeoSuggestion::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->whereIn('suggestion_type', ['google_post', 'review_driven_content', 'event_post_draft', 'seasonal_content', 'product_service', 'offer', 'local_event_content'])
            ->where('status', 'suggested')
            ->whereNull('publish_status')
            ->orderByDesc('id')
            ->limit(80)
            ->get();

        foreach ($candidates as $candidate) {
            if (count($found) >= 12) {
                break;
            }
            if (in_array((int) $candidate->id, $consumed, true)
                || in_array((int) $candidate->id, $pilotSourceIds, true)
                || $this->isNearDuplicateTitle((string) $candidate->title, $recentTitles)) {
                continue;
            }
            $found[] = $candidate;
        }

        return $found;
    }

    /**
     * @param  array<int, string>  $fingerprints
     */
    private function isNearDuplicateTitle(string $title, array $fingerprints): bool
    {
        $tokens = $this->tokens($title);
        if ($tokens === []) {
            return false;
        }
        foreach ($fingerprints as $fingerprint) {
            $other = json_decode((string) $fingerprint, true);
            if (! is_array($other)) {
                continue;
            }
            $intersection = count(array_intersect($tokens, $other));
            $union = count(array_unique(array_merge($tokens, $other)));
            if ($union > 0 && ($intersection / $union) >= 0.58) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<int, string>
     */
    private function recentTitleFingerprints(Location $location): array
    {
        $titles = LocationSeoSuggestion::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->whereNotNull('title')
            ->where(function ($query): void {
                $query->whereNotNull('publish_status')
                    ->orWhere('metadata->pilot->marker', 'like', 'STEP20%');
            })
            ->orderByDesc('id')
            ->limit(120)
            ->pluck('title')
            ->map(fn (mixed $title): string => (string) $title);

        return $titles->map(fn (string $title): string => json_encode($this->tokens($title)))->values()->all();
    }

    /**
     * @return array<int, string>
     */
    private function tokens(string $text): array
    {
        $words = preg_split('/[\s\p{P}]+/u', mb_strtolower($text)) ?: [];

        return array_values(array_filter(array_map('trim', $words), fn (string $word): bool => $word !== '' && mb_strlen($word) > 2));
    }
}
