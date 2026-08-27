<?php

namespace App\Services\Greplio;

use App\Models\Location;
use App\Models\LocationContentIdea;
use App\Models\LocationGrowthPlan;
use App\Models\LocationSeoSnapshot;
use App\Models\LocationSeoSuggestion;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Greplio\Access\LocationAccessService;
use App\Services\Greplio\LocationSeoSuggestions\ProfileFieldNormalizer;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

class LocationSeoSuggestionQueueService
{
    public const MAX_PER_LOCATION = 5;

    public const CATEGORY_POST_IDEA = 'post_idea';

    public const CATEGORY_LOCAL_OPPORTUNITY = 'local_opportunity';

    public const CATEGORY_PROFILE_IMPROVEMENT = 'profile_improvement';

    public const CATEGORY_PHOTO_OPPORTUNITY = 'photo_opportunity';

    /**
     * Customer-facing CONTENT suggestion types: actual topics a customer can
     * publish (Create Google post). Profile-health diagnostics live elsewhere.
     */
    public const CONTENT_TYPES = [
        'google_post',
        'review_driven_content',
        'seasonal_content',
        'local_event_content',
        'event',
        'offer',
        'product_service',
        'article',
    ];

    /**
     * Profile-health suggestion types: missing fields, photo inventory, and
     * other Google Business Profile hygiene signals. Not publishable topics.
     */
    public const HEALTH_TYPES = [
        'profile_optimization',
        'photo',
    ];

    /**
     * Multilingual phrase guard for posting-cadence META instructions
     * ("Start a consistent posting routine", "Lansează o serie constantă de
     * postări", "Primul post Google", "Replace test posts"). These describe
     * the ACT of posting, not a publishable topic. Both ASCII and raw
     * diacritic forms are listed because the SQL scope matches raw bytes
     * while the PHP classifier matches ASCII-normalized text.
     */
    public const CADENCE_META_PATTERNS = [
        '%cadence%',
        '%posting rhythm%',
        '%posting baseline%',
        '%posting schedule%',
        '%posting routine%',
        '%posting activity%',
        '%posting consistency%',
        '%routine%',
        '%rutina%',
        '%rutină%',
        '%serie constanta%',
        '%serie constantă%',
        '%serie de postari%',
        '%serie de postări%',
        '%prezenta constanta%',
        '%prezență constantă%',
        '%posteaza regulat%',
        '%postează regulat%',
        '%primul post%',
        '%primul mesaj%',
        '%prima postare%',
        '%first post%',
        '%first google business profile post%',
        '%first google business profile update%',
        '%introductory post%',
        '%welcome post%',
        '%de bun venit%',
        '%post de prezentare%',
        '%post de reactivare%',
        '%postari google%',
        '%postări google%',
        '%postarile demonstrative%',
        '%postările demonstrative%',
        '%publicarea constanta%',
        '%publicarea constantă%',
        '%publicarea regulata%',
        '%publicarea regulată%',
        '%publicare regulata%',
        '%publicare regulată%',
        '%relansarea activitatii%',
        '%relansarea activității%',
        '%activarea profilului%',
        '%reactivarea profilului%',
        '%vizibilitate locala%',
        '%vizibilitate locală%',
        '%replace test%',
        '%replace demo%',
        '%postari de test%',
        '%postări de test%',
        '%postarile de test%',
        '%posturile de test%',
    ];

    private const STOPWORDS = [
        'the', 'a', 'an', 'of', 'for', 'and', 'at', 'in', 'on', 'to', 'with',
        'international', 'annual', 'upcoming', '2023', '2024', '2025', '2026',
        'content', 'post', 'idea', 'ideas', 'plan', 'plans', 'suggestion',
        'suggestions', 'opportunity', 'opportunities', 'event', 'events',
        'day', 'festival', 'fair',
    ];

    /**
     * @var array<int, array<int, string>>
     */
    private array $growthPlanTokens = [];

    /**
     * @var array<int, array<int, string>>
     */
    private array $ideaTokens = [];

    public function __construct(
        private readonly LocationAccessService $locationAccess,
    ) {}

    /**
     * ONE curated customer queue.
     *
     * 3-5 best current suggestions per location: ranked, aggressively
     * deduplicated, fresh, permission-scoped. Raw discovery stays internal.
     *
     * @return Collection<int, LocationSeoSuggestion>
     */
    public function customerQueue(int $tenantId, ?int $locationId = null, ?User $user = null, ?Tenant $tenant = null): Collection
    {
        return $this->queueForTypes(null, $tenantId, $locationId, $user, $tenant);
    }

    /**
     * The customer-facing CONTENT queue: only actual publishable topics.
     * Profile-health rows (missing fields, photo inventory) and cadence meta
     * instructions are excluded. Same curation/dedup/ranking as the legacy
     * queue, restricted to content types.
     *
     * @return Collection<int, LocationSeoSuggestion>
     */
    public function contentQueue(int $tenantId, ?int $locationId = null, ?User $user = null, ?Tenant $tenant = null): Collection
    {
        return $this->queueForTypes(self::CONTENT_TYPES, $tenantId, $locationId, $user, $tenant);
    }

    /**
     * @return array<int, int>
     */
    public function contentCuratedIds(int $tenantId, ?int $locationId = null, ?User $user = null, ?Tenant $tenant = null): array
    {
        return $this->contentQueue($tenantId, $locationId, $user, $tenant)->pluck('id')->all();
    }

    /**
     * Customer-visible counts over the curated CONTENT queue only.
     *
     * Semantics: best = total curated visible ideas; ready_now = ideas that
     * do NOT require verification; verify_first = ideas that do. Ready now
     * and Verify first always sum to best (never double-counted).
     *
     * @return array{best: int, ready_now: int, verify_first: int}
     */
    public function contentCounts(int $tenantId, ?User $user = null, ?Tenant $tenant = null): array
    {
        $queue = $this->contentQueue($tenantId, null, $user, $tenant);

        return [
            'best' => $queue->count(),
            'ready_now' => $queue->filter(fn (LocationSeoSuggestion $s): bool => ! $this->requiresVerification($s))->count(),
            'verify_first' => $queue->filter(fn (LocationSeoSuggestion $s): bool => $this->requiresVerification($s))->count(),
        ];
    }

    /**
     * @param  array<int, string>|null  $types  null = all types (legacy queue)
     * @return Collection<int, LocationSeoSuggestion>
     */
    private function queueForTypes(?array $types, int $tenantId, ?int $locationId, ?User $user, ?Tenant $tenant): Collection
    {
        $candidates = $this->candidateRows($tenantId, $locationId, $user, $tenant, $types);

        $winners = [];

        foreach ($candidates->groupBy('location_id') as $group) {
            $winners = array_merge($winners, $this->pickBestForLocationGroup($group));
        }

        return collect($winners)
            ->sortByDesc(fn (LocationSeoSuggestion $s): int => $this->rankScore($s))
            ->values();
    }

    /**
     * @return array<int, int>
     */
    public function curatedIds(int $tenantId, ?int $locationId = null, ?User $user = null, ?Tenant $tenant = null): array
    {
        return $this->customerQueue($tenantId, $locationId, $user, $tenant)->pluck('id')->all();
    }

    /**
     * Customer-visible counts over the CURATED queue only (never the raw
     * suggestion inventory).
     *
     * @return array{best: int, post_ideas: int, verify_first: int, profile_improvements: int}
     */
    public function customerCounts(int $tenantId, ?User $user = null, ?Tenant $tenant = null): array
    {
        $queue = $this->customerQueue($tenantId, null, $user, $tenant);

        return [
            'best' => $queue->count(),
            'post_ideas' => $queue->filter(fn (LocationSeoSuggestion $s): bool => $this->customerCategory($s) === self::CATEGORY_POST_IDEA)->count(),
            'verify_first' => $queue->filter(fn (LocationSeoSuggestion $s): bool => $this->requiresVerification($s))->count(),
            'profile_improvements' => $queue->filter(fn (LocationSeoSuggestion $s): bool => $this->customerCategory($s) === self::CATEGORY_PROFILE_IMPROVEMENT)->count(),
        ];
    }

    public function customerCategory(LocationSeoSuggestion $suggestion): string
    {
        return match ($suggestion->suggestion_type) {
            'profile_optimization' => self::CATEGORY_PROFILE_IMPROVEMENT,
            'photo' => self::CATEGORY_PHOTO_OPPORTUNITY,
            'local_event_content', 'event' => self::CATEGORY_LOCAL_OPPORTUNITY,
            default => self::CATEGORY_POST_IDEA,
        };
    }

    public function customerCategoryLabel(LocationSeoSuggestion $suggestion): string
    {
        return match ($this->customerCategory($suggestion)) {
            self::CATEGORY_POST_IDEA => __('Post idea'),
            self::CATEGORY_LOCAL_OPPORTUNITY => __('Local opportunity'),
            self::CATEGORY_PROFILE_IMPROVEMENT => __('Profile improvement'),
            self::CATEGORY_PHOTO_OPPORTUNITY => __('Photo opportunity'),
        };
    }

    public function primaryActionLabel(LocationSeoSuggestion $suggestion): string
    {
        return match ($this->customerCategory($suggestion)) {
            self::CATEGORY_POST_IDEA => __('Create Google post'),
            self::CATEGORY_LOCAL_OPPORTUNITY => __('Review & create post'),
            default => __('Review suggestion'),
        };
    }

    /**
     * Verify-first is preserved, never silently converted into established
     * fact: uncertain local events stay "Verify first".
     */
    public function requiresVerification(LocationSeoSuggestion $suggestion): bool
    {
        if ($suggestion->status === 'needs_verification') {
            return true;
        }

        if ($suggestion->suggestion_type === 'local_event_content' && blank($suggestion->source_event_date)) {
            return true;
        }

        if (in_array($suggestion->suggestion_type, ['local_event_content', 'seasonal_content', 'offer', 'event', 'product_service'], true)) {
            return true;
        }

        if (str_starts_with((string) $suggestion->suggested_post_text, 'If this is planned and approved')) {
            return true;
        }

        return false;
    }

    /**
     * Deterministic customer-facing "Why now" for a curated suggestion.
     */
    public function whyNow(LocationSeoSuggestion $suggestion): string
    {
        if ($this->requiresVerification($suggestion)) {
            if ($suggestion->suggestion_type === 'local_event_content' && blank($suggestion->source_event_date)) {
                return __('Verify the event source before creating content.');
            }

            return __('Verify the details first, then publish.');
        }

        if (filled($suggestion->suggested_timing)) {
            return (string) $suggestion->suggested_timing;
        }

        if (filled($suggestion->reason)) {
            return str((string) $suggestion->reason)->limit(90, '')->toString();
        }

        return match ($suggestion->suggestion_type) {
            'profile_optimization' => __('Incomplete profiles rank lower in local search.'),
            'photo' => __('Photos increase customer engagement and trust.'),
            'review_driven_content' => __('Customer themes make authentic, trustworthy content.'),
            'local_event_content' => __('Local events drive nearby customer interest.'),
            default => __('Timely content connects with local customers.'),
        };
    }

    /**
     * How many raw active candidates collapsed into this curated suggestion
     * (same normalized topic, same location, any run/type). Used for the
     * step artifact and support diagnostics.
     */
    public function deduplicatedFromCount(LocationSeoSuggestion $winner, ?User $user = null, ?Tenant $tenant = null): int
    {
        $candidates = $this->candidateRows((int) $winner->tenant_id, $winner->location_id, $user, $tenant, null);
        $key = $this->topicKey($winner);

        return $candidates->filter(fn (LocationSeoSuggestion $s): bool => $this->topicKey($s) === $key)->count();
    }

    /**
     * @param  array<int, string>|null  $types
     * @return Collection<int, LocationSeoSuggestion>
     */
    private function candidateRows(int $tenantId, ?int $locationId, ?User $user, ?Tenant $tenant, ?array $types): Collection
    {
        $query = LocationSeoSuggestion::query()
            ->with(['location', 'eventOpportunity'])
            ->where('tenant_id', $tenantId)
            ->whereIn('status', ['suggested', 'planned', 'needs_verification'])
            ->where('suggestion_type', '!=', 'event_post_draft')
            ->where('generated_at', '>=', now()->subDays(60))
            ->where(function ($q): void {
                $q->whereNull('source_event_date')->orWhereDate('source_event_date', '>=', now()->startOfDay());
            })
            ->where(function ($q): void {
                $q->whereNull('content_quality_flags')
                    ->orWhereJsonDoesntContain('content_quality_flags', 'not_suitable_for_bar_pub');
            });

        if ($locationId !== null) {
            $query->where('location_id', $locationId);
        } elseif ($user !== null && $tenant !== null) {
            $accessible = $this->locationAccess->accessibleLocationIds($user, $tenant);
            $query->whereIn('location_id', $accessible->isEmpty() ? [0] : $accessible);
        }

        $rows = $query->get();

        if ($types === null) {
            return $rows;
        }

        return $rows
            ->filter(fn (LocationSeoSuggestion $s): bool => in_array($s->suggestion_type, $types, true)
                && ! $this->isCadenceMetaContent($s))
            ->values();
    }

    /**
     * @param  Collection<int, LocationSeoSuggestion>  $group
     * @return array<int, LocationSeoSuggestion>
     */
    private function pickBestForLocationGroup(Collection $group): array
    {
        /** @var Location|null $location */
        $location = $group->first()?->location;

        if ($location === null) {
            return [];
        }

        $handledKeys = $this->recentlyHandledTopicKeys($location);
        $bestByKey = [];

        foreach ($group as $suggestion) {
            $key = $this->topicKey($suggestion);

            if ($key === '') {
                continue;
            }

            if (in_array($key, $handledKeys, true) || in_array('source:'.$suggestion->id, $handledKeys, true)) {
                continue;
            }

            if (! isset($bestByKey[$key]) || $this->isBetter($suggestion, $bestByKey[$key])) {
                $bestByKey[$key] = $suggestion;
            }
        }

        return collect($bestByKey)
            ->sortByDesc(fn (LocationSeoSuggestion $s): int => $this->rankScore($s))
            ->take(self::MAX_PER_LOCATION)
            ->values()
            ->all();
    }

    private function isBetter(LocationSeoSuggestion $candidate, LocationSeoSuggestion $current): bool
    {
        $candidateScore = $this->rankScore($candidate);
        $currentScore = $this->rankScore($current);

        if ($candidateScore !== $currentScore) {
            return $candidateScore > $currentScore;
        }

        $candidateDate = $candidate->generated_at?->timestamp ?? 0;
        $currentDate = $current->generated_at?->timestamp ?? 0;

        if ($candidateDate !== $currentDate) {
            return $candidateDate > $currentDate;
        }

        return $candidate->id < $current->id;
    }

    /**
     * Deterministic ranking from real evidence only. No fake AI score.
     */
    private function rankScore(LocationSeoSuggestion $suggestion): int
    {
        $score = 0;
        $priority = ['critical' => 60, 'high' => 40, 'medium' => 20, 'low' => 0];
        $score += $priority[$suggestion->priority] ?? 10;

        if ($suggestion->generated_at !== null) {
            $days = (int) $suggestion->generated_at->diffInDays(now(), false);

            if ($days <= 3) {
                $score += 20;
            } elseif ($days <= 7) {
                $score += 15;
            } elseif ($days <= 14) {
                $score += 10;
            } elseif ($days <= 30) {
                $score += 5;
            }
        }

        if (filled($suggestion->evidence)) {
            $score += 5;
        }

        if (filled($suggestion->suggested_post_text)) {
            $score += 8;
        }

        if (str_starts_with((string) $suggestion->ai_provider, 'openai')) {
            $score += 5;
        }

        if ($suggestion->suggestion_type === 'review_driven_content') {
            $score += 8;
        }

        if ($this->hasBusinessFactRelevance($suggestion)) {
            $score += 25;
        }

        if ($this->hasIdeaRelevance($suggestion)) {
            $score += 20;
        }

        if (in_array($suggestion->suggestion_type, ['local_event_content', 'event'], true)) {
            $score += $this->eventTimingScore($suggestion);
        }

        if ($suggestion->suggestion_type === 'seasonal_content' && $suggestion->suggested_posting_date !== null) {
            $daysTo = (int) now()->startOfDay()->diffInDays($suggestion->suggested_posting_date, false);

            if ($daysTo >= 0 && $daysTo <= 14) {
                $score += 10;
            } elseif ($daysTo <= 30) {
                $score += 5;
            }
        }

        if ($this->requiresVerification($suggestion)) {
            $score -= 8;
        }

        return $score;
    }

    private function eventTimingScore(LocationSeoSuggestion $suggestion): int
    {
        if ($suggestion->source_event_date === null) {
            return 0;
        }

        $daysTo = (int) now()->startOfDay()->diffInDays($suggestion->source_event_date, false);

        if ($daysTo >= 0 && $daysTo <= 7) {
            return 15;
        }

        if ($daysTo <= 14) {
            return 12;
        }

        if ($daysTo <= 30) {
            return 8;
        }

        return 0;
    }

    private function hasBusinessFactRelevance(LocationSeoSuggestion $suggestion): bool
    {
        $locationId = (int) $suggestion->location_id;

        if (! isset($this->growthPlanTokens[$locationId])) {
            $plan = LocationGrowthPlan::query()->where('location_id', $locationId)->first();
            $this->growthPlanTokens[$locationId] = $plan === null
                ? []
                : $this->normalizeTokens(implode(' ', array_merge(
                    (array) ($plan->planned_services ?? []),
                    (array) ($plan->planned_products ?? []),
                    (array) ($plan->planned_offers ?? []),
                    (array) ($plan->planned_events ?? []),
                    [$plan->notes],
                )));
        }

        return $this->tokensOverlap($this->growthPlanTokens[$locationId], $suggestion);
    }

    private function hasIdeaRelevance(LocationSeoSuggestion $suggestion): bool
    {
        $locationId = (int) $suggestion->location_id;

        if (! isset($this->ideaTokens[$locationId])) {
            $this->ideaTokens[$locationId] = LocationContentIdea::query()
                ->where('location_id', $locationId)
                ->where('status', '!=', 'archived')
                ->get()
                ->flatMap(fn (LocationContentIdea $idea): array => $this->normalizeTokens((string) $idea->content))
                ->unique()
                ->values()
                ->all();
        }

        return $this->tokensOverlap($this->ideaTokens[$locationId], $suggestion);
    }

    /**
     * @param  array<int, string>  $contextTokens
     */
    private function tokensOverlap(array $contextTokens, LocationSeoSuggestion $suggestion): bool
    {
        if ($contextTokens === []) {
            return false;
        }

        $suggestionTokens = $this->normalizeTokens(
            implode(' ', array_filter([
                (string) $suggestion->title,
                (string) $suggestion->summary,
                (string) $suggestion->source_event_title,
            ])),
        );

        foreach ($contextTokens as $token) {
            if (in_array($token, $suggestionTokens, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * A normalized identity key per location topic so duplicate events,
     * seasonal ideas, review themes, profile fixes, and repeated runs all
     * collapse to ONE customer suggestion.
     */
    private function topicKey(LocationSeoSuggestion $suggestion): string
    {
        return match ($suggestion->suggestion_type) {
            'profile_optimization' => 'profile:'.implode(',', ProfileFieldNormalizer::canonicalProfileFields($suggestion)),
            'photo' => 'photo:1',
            'review_driven_content' => 'content:'.$this->reviewThemeKey($suggestion),
            'local_event_content', 'event' => $this->contentKey($suggestion, (string) $suggestion->source_event_title),
            'seasonal_content' => filled($suggestion->source_event_title)
                ? $this->contentKey($suggestion, (string) $suggestion->source_event_title)
                : $this->contentKey($suggestion, (string) $suggestion->title),
            'google_post' => $this->isCadenceMetaContent($suggestion)
                ? 'cadence:1'
                : $this->contentKey($suggestion, (string) $suggestion->title),
            default => $this->contentKey($suggestion, (string) $suggestion->title),
        };
    }

    /**
     * Cadence META instructions ("Start a consistent posting routine",
     * "Lansează o serie constantă de postări", "Primul post Google",
     * "Replace test posts") are health signals, not publishable content
     * topics. A REAL topic generated because cadence is stale ("Share an
     * August dental-care update", "Highlight Sunday brunch") remains content.
     *
     * Classification is primarily structural/evidence-based with a small
     * multilingual phrase guard as a safety net:
     * 1) phrase guard on the title (and only the title, so real topics whose
     *    summary mentions cadence are never excluded);
     * 2) post_cadence evidence + posting-act title + no concrete content
     *    source (seasonal/local/growth-plan) => meta instruction.
     */
    public function isCadenceMetaContent(LocationSeoSuggestion $suggestion): bool
    {
        if ($suggestion->suggestion_type !== 'google_post') {
            return false;
        }

        $title = mb_strtolower(Str::ascii(trim((string) $suggestion->title)));

        // 1) Multilingual phrase guard (safety net).
        foreach (self::CADENCE_META_PATTERNS as $pattern) {
            if (str_contains($title, mb_strtolower(Str::ascii(trim($pattern, '%'))))) {
                return true;
            }
        }

        // 2) Structural rule: post_cadence-evidenced rows whose topic is the
        //    act of posting itself, with no concrete content source.
        if (! $this->hasEvidenceSource($suggestion, 'post_cadence')) {
            return false;
        }

        if ($this->hasEvidenceSource($suggestion, ['seasonal_calendar', 'local_event', 'growth_plan'])) {
            return false;
        }

        return $this->isPostingActTitle($title);
    }

    private function isPostingActTitle(string $title): bool
    {
        if ($title === '') {
            return false;
        }

        return preg_match(
            '/\b(first|initial|introductory|welcome|launch|start|begin|establish|maintain|create|publish|replace|inlocuieste|inlocuiti|lansati|lanseaza|lansa|reincepe|reia|reluati|relua|reluarea)\b.{0,60}\b(post|posting|postare|postari|postarile|mesaj|publicare|publicarea|routine|rutina|cadence|serie|activity|posts)\b'
            .'|'.'\b(first|initial|introductory)\b.{0,60}\b(update|post|posting)\b'
            .'|'.'\b(primul|prima)\b.{0,60}\b(post|postare|postari|mesaj)\b'
            .'|'.'\b(post de prezentare|post de reactivare|relansarea activitatii|activarea profilului|reactivarea profilului|vizibilitate locala|serie constanta|serie de postari|postari de test|postari google|postarile demonstrative)\b/i',
            $title,
        ) === 1;
    }

    /**
     * @param  array<int, string>|string  $source
     */
    private function hasEvidenceSource(LocationSeoSuggestion $suggestion, array|string $source): bool
    {
        $sources = collect($suggestion->evidence ?? [])
            ->pluck('source')
            ->filter()
            ->map(fn (mixed $value): string => (string) $value)
            ->all();

        foreach ((array) $source as $needle) {
            if (in_array($needle, $sources, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Canonical review-theme key: normalized, sorted, noise-free theme tokens.
     * Near-equivalent themes ("service, food, atmosphere", "atmosphere,
     * service and food quality") collapse to ONE key per location while
     * genuinely different themes stay separate.
     */
    private function reviewThemeKey(LocationSeoSuggestion $suggestion): string
    {
        $tokens = $this->normalizeTokens($this->reviewTheme($suggestion));
        $canonical = [];

        foreach ($tokens as $token) {
            $mapped = $this->canonicalReviewToken($token);

            if ($mapped !== null) {
                $canonical[] = $mapped;
            }
        }

        $canonical = array_values(array_unique($canonical));
        sort($canonical);

        if ($canonical === []) {
            return $this->normalizeText($this->reviewTheme($suggestion));
        }

        return implode('-', $canonical);
    }

    /**
     * Collapse equivalent theme spellings ("food quality" vs "food_quality")
     * and drop context-only tokens so near-equivalent review themes share one
     * key. Returns null for tokens that describe context, not the topic.
     */
    private function canonicalReviewToken(string $token): ?string
    {
        return match ($token) {
            'food', 'food_quality', 'foodquality' => 'food',
            'service', 'service_quality' => 'service',
            'atmosphere', 'ambience' => 'atmosphere',
            'price', 'pricing' => 'price',
            'staff', 'staff_friendliness', 'personnel' => 'staff',
            'wait', 'wait_time', 'waiting', 'cleanliness', 'avoidance',
            'location', 'low', 'rating', 'low_rating', 'punctuality',
            'quality', 'value', 'and', 'the', 'positive', 'review', 'topics',
            'include', 'issues', 'time', 'also', 'among', 'mention',
            'mentioned', 'with', 'are', 'available', 'recent', 'latest',
            'post', 'posts', 'previews', 'described', 'live', 'demo', 'test',
            'dev', 'three', 'account', 'used', 'testing', 'ignored', 'state',
            'stated', 'updates', 'appear' => null,
            default => $token,
        };
    }

    private function contentKey(LocationSeoSuggestion $suggestion, string $preferred): string
    {
        $normalized = $this->normalizeText($preferred);

        if ($normalized === '') {
            $normalized = $this->normalizeText((string) $suggestion->summary);
        }

        return $normalized === '' ? '' : 'content:'.$normalized;
    }

    private function reviewTheme(LocationSeoSuggestion $suggestion): string
    {
        foreach ((array) $suggestion->evidence as $row) {
            if (($row['source'] ?? null) === 'review_topics' && filled($row['detail'] ?? null)) {
                return (string) $row['detail'];
            }
        }

        $theme = Str::after((string) $suggestion->title, 'Turn recurring review praise into content:');

        return trim($theme === (string) $suggestion->title ? (string) $suggestion->title : $theme);
    }

    /**
     * @return array<int, string>
     */
    private function recentlyHandledTopicKeys(Location $location): array
    {
        $posts = LocationSeoSuggestion::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->where('suggestion_type', 'google_post')
            ->whereIn('publish_status', [
                'ready', 'submitted', 'scheduled', 'publishing', 'published', 'waiting_for_google',
            ])
            ->get(['id', 'title', 'summary', 'source_event_title', 'post_source_record_id']);

        $keys = [];

        foreach ($posts as $post) {
            if ($post->post_source_record_id !== null) {
                $keys[] = 'source:'.$post->post_source_record_id;
            }

            $key = $this->topicKey($post);

            if ($key !== '') {
                $keys[] = $key;
            }
        }

        return array_values(array_unique($keys));
    }

    /**
     * @return array<int, string>
     */
    private function normalizeTokens(string $text): array
    {
        $normalized = $this->normalizeText($text);

        return $normalized === '' ? [] : (preg_split('/\s+/', $normalized) ?: []);
    }

    private function normalizeText(string $text): string
    {
        $lower = mb_strtolower(Str::ascii(trim($text)));
        $lower = preg_replace('/[^\p{L}\p{N}\s]+/u', ' ', $lower) ?? $lower;
        $words = preg_split('/\s+/', trim($lower)) ?: [];
        $words = array_diff($words, self::STOPWORDS);

        return implode(' ', $words);
    }

    /**
     * Return curated default queue suggestion IDs for a tenant.
     *
     * Rules per location:
     * - Max 1 profile_optimization (prefer critical, OpenAI, latest)
     * - Max 1 content post (google_post or review_driven_content, prefer OpenAI, latest)
     * - Max 1 photo (prefer OpenAI, latest)
     * - Max 1 verification item (seasonal/local_event/offer/event/product_service, with quality checks)
     * - Local events without source_event_date excluded from default queue
     * - Generic local event titles excluded
     * - No duplicate action labels per location
     *
     * @return array<int, int>
     */
    public function getDefaultQueueIds(int $tenantId, bool $latestRunOnly = true): array
    {
        $query = LocationSeoSuggestion::query()
            ->where('tenant_id', $tenantId)
            ->whereIn('status', ['suggested', 'planned']);

        if ($latestRunOnly) {
            $maxDate = (clone $query)->max('generated_at');
            if ($maxDate !== null) {
                $query->whereDate('generated_at', '>=', Carbon::parse($maxDate)->startOfDay());
            }
        }

        $all = $query->with(['location'])->get();

        $ids = [];

        foreach ($all->groupBy('location_id') as $locationId => $locationGroup) {
            $ids = array_merge($ids, $this->pickBestForLocation($locationGroup));
        }

        return array_values(array_unique($ids));
    }

    /**
     * @param  Collection<int, LocationSeoSuggestion>  $group
     * @return array<int, int>
     */
    private function pickBestForLocation(Collection $group): array
    {
        $ids = [];
        $seenActions = [];

        // Bucket 1: Profile optimization — consolidate into one
        $profiles = $group->where('suggestion_type', 'profile_optimization');
        // Exclude suggestions whose claimed missing fields are now present in stored profile data.
        $profiles = $profiles->filter(function (LocationSeoSuggestion $s): bool {
            $claimedFields = ProfileFieldNormalizer::canonicalProfileFields($s);

            if (empty($claimedFields)) {
                return false;
            }

            $snapshot = LocationSeoSnapshot::query()
                ->where('tenant_id', $s->tenant_id)
                ->where('location_id', $s->location_id)
                ->latest('synced_at')
                ->first();

            $missingSnapshotFields = $snapshot?->missing_profile_fields ?? [];

            // Only include the suggestion if ALL claimed fields are still missing per the snapshot.
            foreach ($claimedFields as $field) {
                $snapshotField = match ($field) {
                    'business_hours' => 'hours',
                    'logo' => 'main_image',
                    'photos' => 'photo',
                    default => $field,
                };

                if (! in_array($snapshotField, $missingSnapshotFields, true)) {
                    return false;
                }
            }

            return true;
        });
        if ($profiles->isNotEmpty()) {
            $best = $this->rankAndPick($profiles);
            if ($best !== null) {
                $ids[] = $best->id;
                $seenActions[] = 'profile';
            }
        }

        // Bucket 2: Content post (google_post or review_driven_content)
        $content = $group->whereIn('suggestion_type', ['google_post', 'review_driven_content'])
            ->filter(fn (LocationSeoSuggestion $s): bool => filled($s->suggested_post_text));
        if ($content->isNotEmpty()) {
            $best = $this->rankAndPick($content, preferTypes: ['review_driven_content', 'google_post']);
            if ($best !== null) {
                $ids[] = $best->id;
            }
        }

        // Bucket 3: Photo
        $photos = $group->where('suggestion_type', 'photo');
        if ($photos->isNotEmpty()) {
            $best = $this->rankAndPick($photos);
            if ($best !== null) {
                $ids[] = $best->id;
            }
        }

        // Bucket 4: Verification item — strict quality
        $verify = $group->whereIn('suggestion_type', ['local_event_content', 'seasonal_content', 'offer', 'event', 'product_service'])
            ->filter(function (LocationSeoSuggestion $s): bool {
                // Exclude local events without date
                if ($s->suggestion_type === 'local_event_content' && blank($s->source_event_date)) {
                    return false;
                }

                // Exclude generic local event titles
                if ($s->suggestion_type === 'local_event_content' && in_array($s->source_event_title, [
                    'Events', 'Calendar', 'Event Listings', 'Upcoming Public Events', "What's Happening",
                ], true)) {
                    return false;
                }

                return true;
            });

        if ($verify->isNotEmpty()) {
            $best = $this->rankAndPick($verify);
            if ($best !== null) {
                $ids[] = $best->id;
            }
        }

        return $ids;
    }

    /**
     * @param  Collection<int, LocationSeoSuggestion>  $candidates
     * @param  array<int, string>  $preferTypes
     */
    private function rankAndPick(Collection $candidates, array $preferTypes = []): ?LocationSeoSuggestion
    {
        if ($candidates->isEmpty()) {
            return null;
        }

        return $candidates
            ->sort(function (LocationSeoSuggestion $a, LocationSeoSuggestion $b) use ($preferTypes): int {
                // 1. OpenAI before fallback
                $aIsOai = str_starts_with((string) $a->ai_provider, 'openai') ? 0 : 1;
                $bIsOai = str_starts_with((string) $b->ai_provider, 'openai') ? 0 : 1;
                if ($aIsOai !== $bIsOai) {
                    return $aIsOai <=> $bIsOai;
                }

                // 2. Preferred types first
                if ($preferTypes !== []) {
                    $aTypeRank = array_search($a->suggestion_type, $preferTypes, true);
                    $bTypeRank = array_search($b->suggestion_type, $preferTypes, true);
                    $aTypeRank = $aTypeRank === false ? 999 : $aTypeRank;
                    $bTypeRank = $bTypeRank === false ? 999 : $bTypeRank;
                    if ($aTypeRank !== $bTypeRank) {
                        return $aTypeRank <=> $bTypeRank;
                    }
                }

                // 3. Priority: critical > high > medium > low
                $prio = ['critical' => 0, 'high' => 1, 'medium' => 2, 'low' => 3];
                $aP = $prio[$a->priority] ?? 4;
                $bP = $prio[$b->priority] ?? 4;
                if ($aP !== $bP) {
                    return $aP <=> $bP;
                }

                // 4. Latest first
                return $b->generated_at?->timestamp <=> $a->generated_at?->timestamp;
            })
            ->first();
    }

    /**
     * Consolidated profile action label for a location.
     * Combines multiple missing fields into one label.
     *
     * @param  Collection<int, LocationSeoSuggestion>  $profileSuggestions
     */
    public function consolidatedProfileActionLabel(Collection $profileSuggestions): ?string
    {
        if ($profileSuggestions->isEmpty()) {
            return null;
        }

        $fields = $this->detectMissingFields($profileSuggestions);

        if (empty($fields)) {
            return __('Complete missing Google Business Profile details');
        }

        if (count($fields) === 1) {
            return self::fieldLabel(reset($fields));
        }

        if (count($fields) === 2) {
            return __('Add :first and :second to Google Business Profile', [
                'first' => self::fieldName(reset($fields)),
                'second' => self::fieldName(end($fields)),
            ]);
        }

        $last = array_pop($fields);
        $list = implode(', ', array_map(fn ($f) => self::fieldName($f), $fields));

        return __('Add :list, and :last to Google Business Profile', [
            'list' => $list,
            'last' => self::fieldName($last),
        ]);
    }

    /**
     * @param  Collection<int, LocationSeoSuggestion>  $suggestions
     * @return array<int, string>
     */
    private function detectMissingFields(Collection $suggestions): array
    {
        $detected = [];
        $seen = [];

        foreach ($suggestions as $s) {
            $fields = ProfileFieldNormalizer::extractFields($s);

            foreach ($fields as $field) {
                // Map normalizer field names to queue service names
                $mapped = match ($field) {
                    'business_hours' => 'hours',
                    'logo' => 'main image',
                    'photos' => 'photo',
                    default => $field,
                };

                if (! isset($seen[$mapped])) {
                    $detected[] = $mapped;
                    $seen[$mapped] = true;
                }
            }
        }

        $order = ['website', 'phone', 'hours', 'address', 'business description', 'business categories', 'main image', 'photo'];
        usort($detected, fn (string $a, string $b): int => array_search($a, $order) <=> array_search($b, $order));

        return $detected;
    }

    /**
     * @param  array<int, string>  $patterns
     */
    private function matchesAny(string $haystack, array $patterns): bool
    {
        foreach ($patterns as $pattern) {
            if (str_contains($haystack, $pattern)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<string, array<int, string>>
     */
    private static function fieldPatterns(): array
    {
        return [
            'website' => ['website', 'site', 'site web'],
            'phone' => ['phone', 'telefon', 'numar de telefon', 'nr. telefon'],
            'hours' => ['hours', 'program', 'ore', 'orar', 'functionare', 'orar de functionare'],
            'address' => ['address', 'adresa'],
            'business description' => ['description', 'descriere', 'descrierea afacerii'],
            'business categories' => ['categories', 'categorie', 'categorii'],
            'main image' => ['logo', 'main image', 'identitate vizuala', 'imagine principala'],
            'photo' => ['photo', 'photos', 'fotografii', 'poze', 'image', 'imagine'],
        ];
    }

    public static function fieldLabel(string $field): string
    {
        return ProfileFieldNormalizer::fieldLabel(
            match ($field) {
                'hours' => 'business_hours',
                'main image' => 'logo',
                'photo' => 'photos',
                default => $field,
            }
        );
    }

    public static function fieldName(string $field): string
    {
        return ProfileFieldNormalizer::fieldName(
            match ($field) {
                'hours' => 'business_hours',
                'main image' => 'logo',
                'photo' => 'photos',
                default => $field,
            }
        );
    }
}
