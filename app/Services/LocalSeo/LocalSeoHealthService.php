<?php

namespace App\Services\LocalSeo;

use App\Constants\GreplioLocalVisibilityDecision;
use App\Filament\Dashboard\Pages\GoogleProfileHealth;
use App\Models\BusinessProfileSnapshot;
use App\Models\LocalSeoCompetitorSnapshot;
use App\Models\LocalVisibilityActionDecision;
use App\Models\Location;
use App\Models\Tenant;
use App\Services\Greplio\ProfileManager\ProfileHealthCustomerContract;
use Illuminate\Support\Carbon;

/**
 * Step 36B — the canonical deterministic Local SEO health engine.
 *
 * One engine, reused by Google Profile Health and the Dashboard. It consumes
 * persisted manager truth (Profile Health predicates, Local Visibility
 * measurements, owner profile snapshots, recurring competitor snapshots) and
 * never calls a provider, never calls AI, and never invents a score.
 */
class LocalSeoHealthService
{
    public const STRONG = 'strong';

    public const OPPORTUNITY = 'opportunity';

    public const NEEDS_ATTENTION = 'needs_attention';

    public const INSUFFICIENT_DATA = 'insufficient_data';

    public const OWNER_PROFILE_HEALTH = 'Google Profile Health';

    public const OWNER_REVIEW_GROWTH = 'Review Growth';

    public const OWNER_LOCAL_VISIBILITY = 'Local Visibility';

    public const OWNER_GOOGLE_POSTS = 'Content Ideas / Google Posts';

    public const OWNER_REVIEWS = 'Reviews';

    public function __construct(
        private readonly ProfileHealthCustomerContract $profileHealth,
        private readonly LocalSeoCompetitorResolver $competitorResolver,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function forLocation(Location $location): array
    {
        $owner = $this->ownerFacts($location);
        $competitors = $this->competitorEvidence($location);
        $profileHealth = $this->profileHealth->detail($location);

        $dimensions = [
            'profile_basics' => $this->profileBasics($owner, $profileHealth),
            'relevance' => $this->relevance($owner, $profileHealth),
            'reputation' => $this->reputation($owner, $competitors, $location),
            'visual_presence' => $this->visualPresence($owner, $competitors),
            'services_attributes' => $this->servicesAndAttributes($owner, $profileHealth),
            'local_visibility' => $this->localVisibility($location),
        ];

        $overall = $this->overallState($dimensions);
        $opportunity = $this->topOpportunity($location, $dimensions, $owner, $competitors, $profileHealth);

        return [
            'location_id' => $location->id,
            'location_name' => $location->name,
            'overall_state' => $overall,
            'overall_label' => $this->label($overall),
            'dimensions' => $dimensions,
            'top_opportunity' => $opportunity,
            'canonical_owner' => $opportunity['canonical_owner'] ?? null,
            'cta_label' => $opportunity['cta_label'] ?? $this->ctaFor($overall),
            'cta_url' => $opportunity['cta_url'] ?? $this->healthUrl($location),
            'evidence' => $this->evidence($owner, $competitors),
            'last_checked_at' => $owner['observed_at'],
            'data_freshness' => $owner['freshness'] ?? 'unknown',
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function portfolio(Tenant $tenant): array
    {
        return Location::query()
            ->where('tenant_id', $tenant->id)
            ->orderBy('name')
            ->get()
            ->map(fn (Location $location): array => $this->forLocation($location))
            ->sortBy(fn (array $row): array => [$this->sortRank($row['overall_state']), $row['location_name']])
            ->values()
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    private function ownerFacts(Location $location): array
    {
        $snapshot = BusinessProfileSnapshot::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->latest('synced_at')
            ->first();

        /** @var array<string, array<string, mixed>> $facts */
        $facts = is_array($snapshot?->seo_facts) ? $snapshot->seo_facts : [];

        $observedAt = $snapshot?->synced_at;
        $ageDays = $observedAt !== null ? Carbon::parse((string) $observedAt)->diffInDays(now()) : null;

        return [
            'snapshot' => $snapshot,
            'facts' => $facts,
            'phone' => $facts['contact']['phone'] ?? $snapshot?->phone,
            'website' => $facts['contact']['website'] ?? $snapshot?->website,
            'booking_url' => $facts['contact']['booking_url'] ?? null,
            'description' => $facts['profile']['description'] ?? $snapshot?->description,
            'primary_category' => $facts['profile']['primary_category'] ?? $snapshot?->primary_category,
            'additional_categories' => $facts['profile']['additional_categories'] ?? $snapshot?->additional_categories ?? [],
            'is_claimed' => $facts['profile']['is_claimed'] ?? $snapshot?->is_claimed,
            'hours' => $facts['hours']['work_hours'] ?? $snapshot?->work_hours,
            'logo_present' => $facts['visual']['logo_present'] ?? null,
            'main_image_present' => $facts['visual']['main_image_present'] ?? null,
            'total_photos' => $facts['visual']['total_photos'] ?? $snapshot?->total_photos,
            'services' => $facts['capabilities']['services'] ?? [],
            'attributes' => $facts['capabilities']['available_attributes'] ?? [],
            'rating' => $facts['reputation']['rating'] ?? $snapshot?->rating,
            'review_count' => $facts['reputation']['review_count'] ?? $snapshot?->review_count,
            'rating_distribution' => $facts['reputation']['rating_distribution'] ?? $snapshot?->rating_distribution,
            'place_topics' => $facts['customer_language']['place_topics'] ?? [],
            'observed_at' => $observedAt !== null ? Carbon::parse((string) $observedAt)->toIso8601String() : null,
            'freshness' => $ageDays === null ? 'unknown' : ($ageDays <= 14 ? 'fresh' : 'stale'),
        ];
    }

    /**
     * @return array{usable: array<int, LocalSeoCompetitorSnapshot>, count: int, median_rating: float|null, median_review_count: float|null, rating_range: array{0: float, 1: float}|null, median_photos: float|null, references: array<int, string>}
     */
    private function competitorEvidence(Location $location): array
    {
        $snapshots = LocalSeoCompetitorSnapshot::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->usable()
            ->orderByDesc('recurrence')
            ->orderBy('best_observed_position')
            ->get();

        $ratings = $snapshots->pluck('rating')->filter(fn ($value): bool => is_numeric($value))->map(fn ($value): float => (float) $value)->values();
        $reviewCounts = $snapshots->pluck('review_count')->filter(fn ($value): bool => is_numeric($value))->map(fn ($value): float => (float) $value)->values();
        $photos = $snapshots->pluck('total_photos')->filter(fn ($value): bool => is_numeric($value))->map(fn ($value): float => (float) $value)->values();

        return [
            'usable' => $snapshots->all(),
            'count' => $snapshots->count(),
            'median_rating' => $this->median($ratings->all()),
            'median_review_count' => $this->median($reviewCounts->all()),
            'rating_range' => $ratings->count() >= 2 ? [(float) $ratings->min(), (float) $ratings->max()] : null,
            'median_photos' => $this->median($photos->all()),
            'references' => $snapshots->pluck('name')->all(),
        ];
    }

    /**
     * @param  array<string, mixed>  $owner
     * @param  array<string, mixed>  $profileHealth
     * @return array<string, mixed>
     */
    private function profileBasics(array $owner, array $profileHealth): array
    {
        $missing = [];

        if (blank($owner['phone'])) {
            $missing[] = __('phone');
        }

        if (blank($owner['website'])) {
            $missing[] = __('website');
        }

        if (blank($owner['primary_category'])) {
            $missing[] = __('primary category');
        }

        if (blank($owner['hours'])) {
            $missing[] = __('opening hours');
        }

        $primary = $profileHealth['primary'] ?? null;
        $primaryIsContactProblem = $primary !== null
            && ($primary['group'] ?? null) === 'contact_details'
            && ($primary['state'] ?? null) === ProfileHealthCustomerContract::STATE_NEEDS_YOU;

        if ($primaryIsContactProblem && $missing === []) {
            $missing[] = __('contact details');
        }

        return [
            'state' => $missing === [] ? self::STRONG : self::NEEDS_ATTENTION,
            'summary' => $missing === []
                ? __('Phone, website, category and hours are published on Google.')
                : __('Missing or unusable on Google: :fields.', ['fields' => implode(', ', $missing)]),
            'evidence' => ['missing' => $missing],
            'owner' => self::OWNER_PROFILE_HEALTH,
        ];
    }

    /**
     * @param  array<string, mixed>  $owner
     * @param  array<string, mixed>  $profileHealth
     * @return array<string, mixed>
     */
    private function relevance(array $owner, array $profileHealth): array
    {
        $hasCategory = filled($owner['primary_category']);
        $description = trim((string) ($owner['description'] ?? ''));
        $categoryCount = count((array) $owner['additional_categories']);

        if (! $hasCategory) {
            return [
                'state' => self::NEEDS_ATTENTION,
                'summary' => __('Google has no primary category for this business.'),
                'evidence' => ['primary_category' => null],
                'owner' => self::OWNER_PROFILE_HEALTH,
            ];
        }

        if (mb_strlen($description) < 40 || $categoryCount === 0) {
            return [
                'state' => self::OPPORTUNITY,
                'summary' => mb_strlen($description) < 40
                    ? __('The Google description is missing or too short to describe the business.')
                    : __('Google shows one category; additional relevant categories may be available.'),
                'evidence' => ['description_length' => mb_strlen($description), 'additional_categories' => $categoryCount],
                'owner' => self::OWNER_PROFILE_HEALTH,
            ];
        }

        return [
            'state' => self::STRONG,
            'summary' => __('Category, description and additional categories describe the business.'),
            'evidence' => ['additional_categories' => $categoryCount],
            'owner' => self::OWNER_PROFILE_HEALTH,
        ];
    }

    /**
     * @param  array<string, mixed>  $owner
     * @param  array<string, mixed>  $competitors
     * @return array<string, mixed>
     */
    private function reputation(array $owner, array $competitors, Location $location): array
    {
        $rating = $owner['rating'];
        $reviewCount = $owner['review_count'];

        if (! is_numeric($rating) || ! is_numeric($reviewCount)) {
            return [
                'state' => self::INSUFFICIENT_DATA,
                'summary' => __('Greplio has no authoritative Google rating for this location yet.'),
                'evidence' => [],
                'owner' => self::OWNER_REVIEW_GROWTH,
            ];
        }

        $summary = __('Your Google rating is :rating with :count reviews.', [
            'rating' => number_format((float) $rating, 1),
            'count' => (int) $reviewCount,
        ]);
        $evidence = ['owner_rating' => (float) $rating, 'owner_review_count' => (int) $reviewCount];

        if ($competitors['count'] >= 2) {
            $summary .= ' '.__('Across :count recurring businesses observed for your tracked searches, the median is :median reviews (range :min–:max).', [
                'count' => $competitors['count'],
                'median' => (int) round((float) ($competitors['median_review_count'] ?? 0)),
                'min' => (int) floor((float) ($competitors['rating_range'][0] ?? 0) * 10) / 10,
                'max' => (float) ($competitors['rating_range'][1] ?? 0),
            ]);
            $evidence['competitor_median_review_count'] = $competitors['median_review_count'];
            $evidence['competitor_rating_range'] = $competitors['rating_range'];
        } elseif ($competitors['count'] === 1) {
            $summary .= ' '.__('One recurring business observed nearby has :count reviews.', ['count' => (int) ($competitors['usable'][0]->review_count ?? 0)]);
        }

        $lowerThanMarket = $competitors['count'] >= 2
            && is_numeric($competitors['median_review_count'])
            && (float) $reviewCount < (float) $competitors['median_review_count'];

        return [
            'state' => $lowerThanMarket ? self::OPPORTUNITY : self::STRONG,
            'summary' => $summary,
            'evidence' => $evidence,
            'owner' => $lowerThanMarket ? self::OWNER_REVIEW_GROWTH : null,
        ];
    }

    /**
     * @param  array<string, mixed>  $owner
     * @param  array<string, mixed>  $competitors
     * @return array<string, mixed>
     */
    private function visualPresence(array $owner, array $competitors): array
    {
        $photos = $owner['total_photos'];
        $logo = $owner['logo_present'];
        $mainImage = $owner['main_image_present'];

        if ($photos === null && $logo === null && $mainImage === null) {
            return [
                'state' => self::INSUFFICIENT_DATA,
                'summary' => __('Greplio has no visual facts for this profile yet.'),
                'evidence' => [],
                'owner' => null,
            ];
        }

        if ($logo === false || $mainImage === false || ($photos !== null && (int) $photos === 0)) {
            return [
                'state' => self::NEEDS_ATTENTION,
                'summary' => $logo === false
                    ? __('The Google profile has no logo.')
                    : ($mainImage === false ? __('The Google profile has no main image.') : __('The Google profile shows no photos.')),
                'evidence' => ['logo_present' => $logo, 'main_image_present' => $mainImage, 'total_photos' => $photos],
                'owner' => self::OWNER_PROFILE_HEALTH,
            ];
        }

        $summary = __('Your profile currently shows :count photos.', ['count' => (int) $photos]);
        $evidence = ['total_photos' => $photos];
        $lighter = false;

        if ($competitors['count'] >= 2 && is_numeric($competitors['median_photos'])) {
            $summary .= ' '.__('The median across :count recurring businesses is :median.', [
                'count' => $competitors['count'],
                'median' => (int) round((float) $competitors['median_photos']),
            ]);
            $evidence['competitor_median_photos'] = $competitors['median_photos'];
            $lighter = (float) $photos < (float) $competitors['median_photos'];
        }

        return [
            'state' => $lighter ? self::OPPORTUNITY : self::STRONG,
            'summary' => $summary,
            'evidence' => $evidence,
            'owner' => $lighter ? self::OWNER_PROFILE_HEALTH : null,
        ];
    }

    /**
     * @param  array<string, mixed>  $owner
     * @param  array<string, mixed>  $profileHealth
     * @return array<string, mixed>
     */
    private function servicesAndAttributes(array $owner, array $profileHealth): array
    {
        $services = (array) $owner['services'];
        $attributes = (array) $owner['attributes'];

        if ($services === [] && $attributes === []) {
            $primary = $profileHealth['primary'] ?? null;
            $group = $primary['group'] ?? null;

            if ($group === 'business_information') {
                return [
                    'state' => self::NEEDS_ATTENTION,
                    'summary' => __('Services and features are not represented on the Google profile.'),
                    'evidence' => ['services' => 0, 'attributes' => 0],
                    'owner' => self::OWNER_PROFILE_HEALTH,
                ];
            }

            return [
                'state' => self::INSUFFICIENT_DATA,
                'summary' => __('Greplio has no verified services or attributes for this profile yet.'),
                'evidence' => [],
                'owner' => null,
            ];
        }

        return [
            'state' => self::STRONG,
            'summary' => __('Google shows :services services and :attributes features for this profile.', [
                'services' => count($services),
                'attributes' => count($attributes),
            ]),
            'evidence' => ['services' => count($services), 'attributes' => count($attributes)],
            'owner' => null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function localVisibility(Location $location): array
    {
        $decision = LocalVisibilityActionDecision::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->whereNull('superseded_at')
            ->latest('id')
            ->first();

        if ($decision === null) {
            return [
                'state' => self::INSUFFICIENT_DATA,
                'summary' => __('No local visibility measurement is stored yet for this location.'),
                'evidence' => [],
                'owner' => self::OWNER_LOCAL_VISIBILITY,
            ];
        }

        $state = match ($decision->decision) {
            GreplioLocalVisibilityDecision::NO_ACTION_MONITOR => self::STRONG,
            GreplioLocalVisibilityDecision::CUSTOMER_INFO_REQUIRED => self::OPPORTUNITY,
            GreplioLocalVisibilityDecision::FIX_PROFILE,
            GreplioLocalVisibilityDecision::START_REVIEW_GROWTH => self::OPPORTUNITY,
            default => self::OPPORTUNITY,
        };

        return [
            'state' => $state,
            'summary' => (string) ($decision->customer_title ?? __('Local visibility measured.')),
            'evidence' => ['decision' => $decision->decision, 'measured_at' => $decision->generated_at !== null ? Carbon::parse((string) $decision->generated_at)->toIso8601String() : null],
            'owner' => $decision->decision === GreplioLocalVisibilityDecision::NO_ACTION_MONITOR
                ? null
                : self::OWNER_LOCAL_VISIBILITY,
        ];
    }

    /**
     * @param  array<string, array<string, mixed>>  $dimensions
     */
    private function overallState(array $dimensions): string
    {
        $states = array_map(fn (array $dimension): string => $dimension['state'], $dimensions);

        if (in_array(self::NEEDS_ATTENTION, $states, true)) {
            return self::NEEDS_ATTENTION;
        }

        if (in_array(self::OPPORTUNITY, $states, true)) {
            return self::OPPORTUNITY;
        }

        $sufficient = count(array_filter($states, fn (string $state): bool => $state !== self::INSUFFICIENT_DATA));

        return $sufficient >= 3 ? self::STRONG : self::INSUFFICIENT_DATA;
    }

    /**
     * @param  array<string, array<string, mixed>>  $dimensions
     * @param  array<string, mixed>  $owner
     * @param  array<string, mixed>  $competitors
     * @param  array<string, mixed>  $profileHealth
     * @return array<string, mixed>|null
     */
    private function topOpportunity(
        Location $location,
        array $dimensions,
        array $owner,
        array $competitors,
        array $profileHealth,
    ): ?array {
        /* 1. Factual correctness first, owned by Profile Health. */
        if ($dimensions['profile_basics']['state'] === self::NEEDS_ATTENTION) {
            $primary = $profileHealth['primary'] ?? null;

            return $this->opportunity(
                (string) ($primary['action'] ?? __('Complete your Google profile')),
                (string) ($primary['why'] ?? $dimensions['profile_basics']['summary']),
                $dimensions['profile_basics']['evidence'],
                self::OWNER_PROFILE_HEALTH,
                (string) ($primary['action_label'] ?? __('Fix in Google')),
                $this->healthUrl($location),
            );
        }

        /* 2. Already-prepared work waiting for the customer. */
        if (($profileHealth['primary']['state'] ?? null) === ProfileHealthCustomerContract::STATE_READY_FOR_YOU) {
            $primary = $profileHealth['primary'];

            return $this->opportunity(
                (string) ($primary['action'] ?? __('Review prepared profile wording')),
                (string) ($primary['why'] ?? ''),
                ['prepared_work' => true],
                self::OWNER_PROFILE_HEALTH,
                (string) ($primary['action_label'] ?? __('Review suggestion')),
                $this->healthUrl($location),
            );
        }

        /* 3./4./5. Dimension-specific opportunities in priority order. */
        foreach ([
            'relevance' => self::OWNER_PROFILE_HEALTH,
            'services_attributes' => self::OWNER_PROFILE_HEALTH,
            'visual_presence' => self::OWNER_PROFILE_HEALTH,
            'reputation' => self::OWNER_REVIEW_GROWTH,
            'local_visibility' => self::OWNER_LOCAL_VISIBILITY,
        ] as $key => $owner) {
            if ($dimensions[$key]['state'] === self::OPPORTUNITY || $dimensions[$key]['state'] === self::NEEDS_ATTENTION) {
                return $this->opportunity(
                    $this->opportunityTitle($key),
                    (string) $dimensions[$key]['summary'],
                    (array) $dimensions[$key]['evidence'],
                    $owner,
                    $this->opportunityCta($key),
                    $this->healthUrl($location),
                );
            }
        }

        return null;
    }

    private function opportunityTitle(string $dimension): string
    {
        return match ($dimension) {
            'relevance' => __('Strengthen how Google describes your business'),
            'services_attributes' => __('Represent your services on your Google profile'),
            'visual_presence' => __('Review your photo presence'),
            'reputation' => __('Grow your review base'),
            'local_visibility' => __('Improve local search visibility'),
            default => __('Improve your Google presence'),
        };
    }

    private function opportunityCta(string $dimension): string
    {
        return match ($dimension) {
            'reputation' => __('Open Review Growth'),
            'local_visibility' => __('Open Local Visibility'),
            default => __('Open Google Profile Health'),
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function opportunity(string $title, string $reason, array $evidence, string $owner, string $ctaLabel, ?string $url): array
    {
        return [
            'title' => $title,
            'reason' => $reason,
            'evidence' => $evidence,
            'canonical_owner' => $owner,
            'cta_label' => $ctaLabel,
            'cta_url' => $url,
        ];
    }

    /**
     * @param  array<string, mixed>  $owner
     * @param  array<string, mixed>  $competitors
     * @return array<int, array<string, mixed>>
     */
    private function evidence(array $owner, array $competitors): array
    {
        $references = $competitors['references'];

        return array_values(array_filter([
            [
                'kind' => 'owner_profile',
                'summary' => __('Owner profile facts observed at :at.', ['at' => (string) ($owner['observed_at'] ?? __('unknown'))]),
                'values' => [
                    'rating' => $owner['rating'],
                    'review_count' => $owner['review_count'],
                    'total_photos' => $owner['total_photos'],
                    'services' => count((array) $owner['services']),
                    'attributes' => count((array) $owner['attributes']),
                    'place_topics' => count((array) $owner['place_topics']),
                ],
            ],
            $competitors['count'] > 0 ? [
                'kind' => 'recurring_competitors',
                'summary' => $competitors['count'] >= 2
                    ? __(':count recurring businesses observed for your tracked searches.', ['count' => $competitors['count']])
                    : __('One recurring business observed for your tracked searches.'),
                'values' => ['names' => $references],
            ] : null,
        ]));
    }

    public function label(string $state): string
    {
        return match ($state) {
            self::STRONG => __('Strong'),
            self::OPPORTUNITY => __('Opportunity'),
            self::NEEDS_ATTENTION => __('Needs attention'),
            default => __('Insufficient data'),
        };
    }

    public function sortRank(string $state): int
    {
        return match ($state) {
            self::NEEDS_ATTENTION => 0,
            self::OPPORTUNITY => 1,
            self::INSUFFICIENT_DATA => 2,
            default => 3,
        };
    }

    private function ctaFor(string $state): string
    {
        return $state === self::STRONG ? __('View health') : __('Open Google Profile Health');
    }

    private function healthUrl(Location $location): ?string
    {
        $tenant = $location->tenant;

        if ($tenant === null) {
            return null;
        }

        try {
            return GoogleProfileHealth::getUrl([], true, 'dashboard', tenant: $tenant);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @param  array<int, float>  $values
     */
    private function median(array $values): ?float
    {
        if ($values === []) {
            return null;
        }

        sort($values);
        $count = count($values);
        $middle = intdiv($count, 2);

        return $count % 2 === 0
            ? (($values[$middle - 1] + $values[$middle]) / 2)
            : $values[$middle];
    }
}
