<?php

namespace App\Services\BusinessTwin;

use App\Models\BusinessPublicReview;
use App\Models\BusinessTwinRun;
use App\Models\BusinessTwinVersion;
use App\Models\Location;
use App\Models\ProviderPurchase;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** The one place future features read a business from. */
class BusinessTwinService
{
    public const SCHEMA_VERSION = 2;

    /** Contract field => provider field(s). */
    private const FIELDS = [
        'name' => 'title', 'original_title' => 'original_title', 'description' => 'description', 'snippet' => 'snippet',
        'categories.primary' => 'category', 'categories.additional' => 'additional_categories', 'categories.category_ids' => 'category_ids',
        'contact.phone' => 'phone', 'contact.website' => 'url', 'contact.domain' => 'domain', 'contact.contact_url' => 'contact_url', 'contact.booking_url' => 'book_online_url',
        'location.address' => 'address', 'location.address_info' => 'address_info', 'location.latitude' => 'latitude', 'location.longitude' => 'longitude',
        'reputation.rating' => 'rating.value', 'reputation.review_total' => 'rating.votes_count', 'reputation.rating_distribution' => 'rating_distribution',
        'operations.work_time' => 'work_time.work_hours.timetable', 'operations.is_claimed' => 'is_claimed', 'operations.attributes' => 'attributes', 'operations.popular_times' => 'popular_times',
        'media.logo' => 'logo', 'media.main_image' => 'main_image', 'media.photo_count' => 'total_photos',
        'place_topics' => 'place_topics', 'people_also_search' => 'people_also_search',
    ];

    /** A change in one of these makes a new version. Live figures such as popular times do not. */
    private const TRACKED = [
        'name', 'description', 'categories.primary', 'categories.additional', 'contact.phone', 'contact.website', 'location.address',
        'reputation.rating', 'reputation.review_total', 'operations.work_time', 'operations.is_claimed', 'operations.attributes', 'media.photo_count',
    ];

    /**
     * What Home says while the first collection runs, read from the recorded attempts only.
     * Null when there is nothing to tell.
     *
     * @return ?array{state: string, rows: array<int, array{label: string, state: string, count: ?int}>}
     */
    public function progress(Location $location): ?array
    {
        if (! $location->isGoogleConnected()) {
            return null;
        }
        $runs = BusinessTwinRun::query()->where('location_id', $location->getKey())->where('google_location_id', $location->google_location_id)
            ->latest('id')->limit(40)->get()->unique('operation')->keyBy('operation');
        $connectedAt = $location->google_connected_at ? Carbon::parse($location->google_connected_at) : null;

        // A business connected long ago with nothing recorded is not "importing".
        if ($runs->isEmpty() && ! $connectedAt?->gt(now()->subHour())) {
            return null;
        }
        $state = fn (?BusinessTwinRun $run): string => match (true) {
            $run === null => 'waiting',
            in_array($run->status, BusinessTwinRun::OPEN, true) => 'importing',
            in_array($run->status, ['completed', 'partial', 'paused'], true) => $run->status,
            default => 'failed',
        };
        $rows = [
            ['label' => 'Importing business information', 'state' => $state($runs->get('public_profile')), 'count' => null],
            ['label' => 'Gathering recent customer reviews', 'state' => $state($runs->get('public_reviews')), 'count' => $runs->get('public_reviews')?->persisted_count],
        ];
        $states = array_column($rows, 'state');
        $overall = match (true) {
            array_intersect($states, ['waiting', 'importing']) !== [] => 'importing',
            in_array('paused', $states, true) => 'paused',
            in_array('failed', $states, true) => $states === ['failed', 'failed'] ? 'failed' : 'partial',
            in_array('partial', $states, true) => 'partial',
            default => 'ready',
        };

        // Once everything arrived, the card stays for a day and then makes way.
        if ($overall === 'ready' && ! $runs->max('completed_at')?->gt(now()->subDay())) {
            return null;
        }

        return ['state' => $overall, 'rows' => $rows];
    }

    public function latest(Location $location): ?BusinessTwinVersion
    {
        return BusinessTwinVersion::query()->where('location_id', $location->getKey())->latest('version')->first();
    }

    /**
     * @param  array<string, mixed>  $identity
     * @param  array<string, mixed>  $item
     * @return array{version: ?int, changed: bool}
     */
    public function recordProfile(Location $location, array $identity, array $item, Carbon $observedAt): array
    {
        $profile = [];
        $status = [];

        foreach (self::FIELDS as $field => $source) {
            $value = data_get($item, $source);
            Arr::set($profile, $field, $value);
            $status[$field] = ! Arr::has($item, $source) || $value === null ? 'not_returned' : (in_array($value, ['', []], true) ? 'empty' : 'observed');
        }
        $used = collect(self::FIELDS)->map(fn (string $source): string => explode('.', $source)[0])->all();
        $profile['extra_allowed_fields'] = Arr::except($item, [...$used, 'type', 'rank_group', 'rank_absolute', 'position', 'xpath', 'place_id', 'cid', 'feature_id']);
        $profile['field_status'] = $status;

        return $this->write($location, function (?BusinessTwinVersion $latest) use ($identity, $profile, $observedAt): ?array {
            if ($latest?->profile_observed_at?->gt($observedAt)) {
                return null;
            }
            $previous = $latest?->public_profile;
            $changes = [];

            // A field the provider left out this time is not a removal: the last observation is kept and marked.
            foreach (self::FIELDS as $field => $source) {
                if (data_get($profile, 'field_status')[$field] === 'not_returned' && data_get($previous, $field) !== null) {
                    Arr::set($profile, $field, data_get($previous, $field));
                    $profile['field_status'][$field] = 'retained';
                }
            }
            $hash = $this->hash($profile);

            if ($previous !== null) {
                foreach (self::TRACKED as $field) {
                    $before = data_get($previous, $field);
                    $after = data_get($profile, $field);

                    if ($this->sorted($before) !== $this->sorted($after)) {
                        $changes[] = ['type' => $field, 'previous' => $before, 'observed' => $after, 'source' => 'dataforseo', 'observed_at' => $observedAt->toIso8601String()];
                    }
                }
            }

            return [
                'new' => $previous === null || $changes !== [],
                'values' => ['identity' => $identity, 'public_profile' => $profile, 'content_hash' => $hash, 'profile_observed_at' => $observedAt],
                'changes' => $changes,
            ];
        });
    }

    /**
     * Reviews are matched on the provider's identifier. One that no longer appears among the
     * newest is left as it is: that does not mean it was deleted.
     *
     * @param  array<string, mixed>  $result
     * @return array{returned: int, distinct: int, coverage: string, version: ?int, changed: bool}
     */
    public function recordReviews(Location $location, array $result, int $requested, Carbon $observedAt): array
    {
        $items = collect((array) ($result['items'] ?? []))->filter(fn (mixed $row): bool => is_array($row) && filled($row['review_id'] ?? null));
        $distinct = $items->unique('review_id')->values();
        $total = is_numeric($result['reviews_count'] ?? null) ? (int) $result['reviews_count'] : null;
        // Without a total, an empty or short answer does not show how many reviews exist.
        $coverage = match (true) {
            $total !== null => $distinct->count() >= min($requested, $total) ? 'complete' : 'partial',
            $distinct->count() >= $requested => 'complete',
            default => 'unknown',
        };
        $changes = [];
        $known = BusinessPublicReview::query()->where('location_id', $location->getKey())->pluck('review_id')->all();
        $firstImport = $known === [];
        $new = $distinct->pluck('review_id')->diff($known)->count();
        // Nothing in common with what is already held: reviews may have been published in between.
        $gap = ! $firstImport && $distinct->isNotEmpty() && $new === $distinct->count();

        DB::transaction(function () use ($location, $distinct, $observedAt, $firstImport, &$changes): void {
            foreach ($distinct as $row) {
                $values = [
                    'rating' => is_numeric(data_get($row, 'rating.value')) ? (int) round((float) data_get($row, 'rating.value')) : null,
                    'review_text' => $row['review_text'] ?? null,
                    'original_review_text' => $row['original_review_text'] ?? null,
                    'original_language' => $row['original_language'] ?? null,
                    'published_at' => $this->time($row['timestamp'] ?? null),
                    'owner_reply' => $row['owner_answer'] ?? null,
                    'original_owner_reply' => $row['original_owner_answer'] ?? null,
                    'owner_replied_at' => $this->time($row['owner_timestamp'] ?? null),
                    'highlights' => $row['review_highlights'] ?? null,
                    'observed_at' => $observedAt,
                ];
                $review = BusinessPublicReview::query()->where('location_id', $location->getKey())->where('review_id', $row['review_id'])->first();

                if ($review?->observed_at?->gt($observedAt)) {
                    continue;
                }
                $types = [];

                if ($review === null) {
                    $types = $firstImport ? [] : ['new_review'];
                    BusinessPublicReview::query()->create($values + ['tenant_id' => $location->tenant_id, 'location_id' => $location->getKey(), 'review_id' => $row['review_id']]);
                } else {
                    $types = array_keys(array_filter([
                        'review_text_changed' => $review->review_text !== $values['review_text'],
                        'review_rating_changed' => $review->rating !== $values['rating'],
                        'owner_reply_new' => blank($review->owner_reply) && filled($values['owner_reply']),
                        'owner_reply_changed' => filled($review->owner_reply) && $review->owner_reply !== $values['owner_reply'],
                    ]));
                    $review->update($values);
                }
                foreach ($types as $type) {
                    $changes[] = ['type' => $type, 'review_id' => $row['review_id'], 'source' => 'dataforseo', 'observed_at' => $observedAt->toIso8601String()];
                }
            }
        });
        $summary = [
            'requested_count' => $requested, 'provider_total' => $total, 'returned_count' => count((array) ($result['items'] ?? [])),
            'distinct_count' => $distinct->count(), 'coverage' => $coverage, 'observed_at' => $observedAt->toIso8601String(),
            'new_count' => $new, 'updated_count' => collect($changes)->where('type', '!=', 'new_review')->pluck('review_id')->unique()->count(),
            'coverage_gap' => $gap,
        ];
        $written = $this->write($location, fn (?BusinessTwinVersion $latest): array => [
            'new' => $latest === null || $changes !== [],
            'values' => ['review_summary' => $summary] + ($latest === null ? ['identity' => []] : []),
            'changes' => $changes,
        ]);

        return ['returned' => $summary['returned_count'], 'distinct' => $distinct->count(), 'coverage' => $coverage] + $written;
    }

    /** 100 once, then the newest 10; 20 after missed days, a possible gap or a busy day. */
    public function reviewDepth(Location $location, string $trigger = 'daily'): int
    {
        $last = BusinessTwinRun::query()->where('location_id', $location->getKey())->where('operation', 'public_reviews')
            ->where('google_location_id', $location->google_location_id)->whereIn('status', ['completed', 'partial'])->latest('id')->first();

        if ($last === null) {
            return BusinessTwinSync::REVIEW_DEPTH;
        }
        // Asking again by hand the same day repeats the same request, which the ledger answers for free.
        if ($trigger !== 'daily' && $last->requested_count && $last->completed_at->gt(now()->subHours(20))) {
            return (int) $last->requested_count;
        }
        $summary = (array) $this->latest($location)?->review_summary;
        $busy = ($summary['coverage_gap'] ?? false) || ($summary['new_count'] ?? 0) >= 5 || $last->completed_at->lt(now()->subHours(48));

        return (int) config('services.business_twin.'.($busy ? 'gap_review_depth' : 'daily_review_depth'), $busy ? 20 : 10);
    }

    /** @return array<string, mixed> what was concluded from the newest completed analysis, apart from observed facts */
    public function intelligence(Location $location): array
    {
        // The profile audit records its own narrow note here too; it is not the business analysis.
        $assessment = $location->businessAssessments()->where('status', 'completed')->where('trigger', '!=', 'profile_optimization')->latest('id')->first();

        if ($assessment === null) {
            return ['state' => 'not_started', 'artifact_refs' => []];
        }

        return [
            'state' => 'completed', 'artifact_refs' => [$assessment->uuid], 'generated_at' => $assessment->finished_at?->toIso8601String(),
            'kind' => 'ai_inference', 'summary' => $assessment->summary, 'findings' => $assessment->findings,
            'opportunities' => $assessment->opportunities, 'model' => $assessment->model, 'prompt_version' => $assessment->prompt_version,
        ];
    }

    /** @param  array<string, mixed>  $profile */
    private function hash(array $profile): string
    {
        return hash('sha256', (string) json_encode(array_map(fn (string $field): mixed => $this->sorted(data_get($profile, $field)), self::TRACKED)));
    }

    /**
     * The provider's answers exactly as received, for the newest collection of each kind. Administrators only.
     *
     * @return array<string, ?array<string, mixed>>
     */
    public function originals(Location $location): array
    {
        $runs = BusinessTwinRun::query()->where('location_id', $location->getKey())->where('source', 'dataforseo')
            ->whereNotNull('provider_task_id')->latest('id')->limit(100)->get();

        return collect(['public_profile', 'public_reviews'])->mapWithKeys(fn (string $operation): array => [
            // A newer run can reuse a purchase whose answer was not kept, so take the newest answer there is.
            $operation => ProviderPurchase::query()
                ->whereIn('task_id', $runs->where('operation', $operation)->pluck('provider_task_id'))
                ->latest('fetched_at')->latest('id')->get()
                ->map(fn (ProviderPurchase $purchase): mixed => $purchase->envelope())
                ->first(fn (mixed $envelope): bool => $envelope !== null),
        ])->all();
    }

    /**
     * The logical representation. Reviews stay in their own table and are assembled here.
     *
     * @return array<string, mixed>
     */
    public function json(Location $location): array
    {
        $version = $this->latest($location);
        $profile = (array) $version?->public_profile;
        $status = (array) Arr::pull($profile, 'field_status', []);
        $summary = (array) $version?->review_summary;
        $runs = BusinessTwinRun::query()->where('location_id', $location->getKey())->latest('id')->limit(100)->get();
        $describe = fn (BusinessTwinRun $run): array => [
            'status' => $run->status, 'requested_at' => $run->requested_at->toIso8601String(), 'completed_at' => $run->completed_at?->toIso8601String(), 'run_id' => $run->uuid,
        ];
        $reviews = BusinessPublicReview::query()->where('location_id', $location->getKey())->latest('published_at')->limit(BusinessTwinSync::REVIEW_DEPTH)->get();
        $authorized = $location->profileSnapshots()->where('provider', 'bundle_social')->where('status', '!=', 'failed')->latest('captured_at')->first();
        $observedAt = $version?->profile_observed_at?->toIso8601String();
        $open = $runs->where('source', '!=', 'greplio')->whereIn('status', BusinessTwinRun::OPEN);
        $hasProfile = $version?->public_profile !== null;

        return [
            'schema_version' => self::SCHEMA_VERSION,
            'twin_id' => $version ? 'location-'.$location->getKey() : null,
            'location_id' => $location->getKey(),
            'revision' => $version?->version,
            'state' => match (true) {
                $open->isNotEmpty() => 'importing',
                $hasProfile && $summary !== [] => 'ready',
                $version !== null || $authorized !== null => 'partial',
                default => $runs->isEmpty() ? 'not_started' : 'unavailable',
            },
            'generated_at' => now()->toIso8601String(),
            'identity' => ($version?->identity ?: ['place_id' => null, 'cid' => null, 'feature_id' => null, 'match_status' => 'pending', 'match_method' => null])
                + ['greplio_location_id' => $location->getKey(), 'bundle_social_account_id' => $location->google_account_id, 'google_location_resource' => $location->google_location_id],
            'owner_confirmed' => (object) app(BusinessIntelligenceContext::class)->ownerConfirmed($location),
            'business_context' => app(BusinessIntelligenceContext::class)->build($location),
            'public_profile' => ['source' => 'dataforseo', 'snapshot_id' => $hasProfile ? $version->version : null, 'observed_at' => $observedAt] + $profile,
            'public_reviews' => ['source' => 'dataforseo', 'snapshot_id' => $summary !== [] ? $version->version : null] + $summary + [
                'newest_review_at' => $reviews->max('published_at')?->toIso8601String(), 'oldest_review_at' => $reviews->min('published_at')?->toIso8601String(),
                'coverage' => 'pending', 'items' => $reviews->isEmpty() ? null : $reviews->map(fn (BusinessPublicReview $review): array => [
                    'review_id' => $review->review_id, 'source' => 'dataforseo', 'rating' => $review->rating, 'review_text' => $review->review_text,
                    'original_review_text' => $review->original_review_text, 'original_language' => $review->original_language,
                    'published_at' => $review->published_at?->toIso8601String(), 'observed_at' => $review->observed_at->toIso8601String(),
                    'owner_reply' => ['text' => $review->owner_reply, 'original_text' => $review->original_owner_reply, 'published_at' => $review->owner_replied_at?->toIso8601String()],
                    'review_highlights' => $review->highlights,
                ])->all()],
            'authorized_management' => [
                'source' => 'bundle_social', 'connection_status' => $location->googleStatus()->value, 'profile_ref' => $authorized?->uuid,
                'review_store_ref' => 'business_reviews', 'observed_at' => $authorized?->captured_at?->toIso8601String(), 'expires_at' => $authorized?->expires_at?->toIso8601String(),
                'data' => $authorized === null ? null : (array) $authorized->normalized,
            ],
            'profile_changes' => (array) $version?->changes,
            'data_quality' => [
                'public_profile' => $hasProfile ? 'observed' : 'unavailable',
                'authorized_profile' => $authorized === null ? 'unavailable' : $authorized->status,
                'public_reviews' => $summary === [] ? 'unknown' : $summary['coverage'],
            ],
            'field_provenance' => array_map(fn (string $state): array => ['source' => 'dataforseo', 'observed_at' => $observedAt, 'status' => $state], $status),
            'synchronization' => [
                'latest_attempts' => (object) $runs->unique('operation')->mapWithKeys(fn (BusinessTwinRun $run): array => [$run->operation => $describe($run)])->all(),
                'latest_successes' => (object) $runs->whereIn('status', ['completed', 'partial'])->unique('operation')->mapWithKeys(fn (BusinessTwinRun $run): array => [$run->operation => $describe($run)])->all(),
                'pending_tasks' => $open->map($describe)->values()->all(),
            ],
            'intelligence' => $this->intelligence($location),
        ];
    }

    /**
     * @param  callable(?BusinessTwinVersion): ?array{new: bool, values: array<string, mixed>, changes: array<int, mixed>}  $build
     * @return array{version: ?int, changed: bool}
     */
    private function write(Location $location, callable $build): array
    {
        return DB::transaction(function () use ($location, $build): array {
            // One writer per business, so versions stay in order.
            Location::query()->whereKey($location->getKey())->lockForUpdate()->first();
            $latest = $this->latest($location);
            $write = $build($latest);

            if ($write === null) {
                return ['version' => $latest?->version, 'changed' => false];
            }
            if (! $write['new']) {
                $latest->update($write['values']);

                return ['version' => $latest->version, 'changed' => false];
            }
            $carried = $latest === null ? [] : [
                'identity' => $latest->identity, 'public_profile' => $latest->public_profile, 'review_summary' => $latest->review_summary,
                'content_hash' => $latest->content_hash, 'profile_observed_at' => $latest->profile_observed_at,
            ];
            $version = BusinessTwinVersion::query()->create($write['values'] + $carried + [
                'tenant_id' => $location->tenant_id, 'location_id' => $location->getKey(), 'version' => (int) $latest?->version + 1, 'changes' => $write['changes'],
            ]);

            return ['version' => $version->version, 'changed' => true];
        });
    }

    private function sorted(mixed $value): mixed
    {
        if (! is_array($value)) {
            return is_int($value) ? (float) $value : $value;
        }
        $value = array_map($this->sorted(...), $value);
        array_is_list($value) ? sort($value) : ksort($value);

        return $value;
    }

    private function time(mixed $value): ?Carbon
    {
        try {
            return is_string($value) && $value !== '' ? Carbon::parse($value)->utc() : null;
        } catch (\Throwable) {
            return null;
        }
    }
}
