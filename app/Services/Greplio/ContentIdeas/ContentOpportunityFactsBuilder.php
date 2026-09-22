<?php

namespace App\Services\Greplio\ContentIdeas;

use App\Models\BusinessProfileSnapshot;
use App\Models\ContentIdea;
use App\Models\CustomerIssue;
use App\Models\CustomerIssueAnalysis;
use App\Models\GoogleProfileHealthIssue;
use App\Models\Location;
use App\Models\LocationBusinessPost;
use App\Models\LocationContentIdea;
use App\Models\LocationGrowthPlan;
use App\Models\LocationSeoEventOpportunity;
use App\Models\LocationVisibilityTerm;
use App\Models\Review;
use App\Services\Greplio\BrandVoiceSettingsService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Step 29A — compact, verified content signals for the Content Strategist.
 *
 * The engine never invents services, offers, events or business history. This
 * builder supplies only what Greplio can ground: the verified Google profile,
 * customer-confirmed business facts, approved content sources, recent content
 * history, recent positive review themes and discovered local events.
 */
class ContentOpportunityFactsBuilder
{
    public const PROMPT_VERSION = 'content-opportunity:v3';

    public function __construct(
        private readonly BrandVoiceSettingsService $brandVoice,
    ) {}

    /**
     * @return array{
     *     facts: array<string, mixed>,
     *     warnings: array<int, array<string, string>>,
     *     fact_keys: array<int, string>,
     *     fingerprint: string
     * }
     */
    public function build(Location $location): array
    {
        $profile = BusinessProfileSnapshot::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->latest('synced_at')
            ->first();

        $facts = [
            'business' => $this->businessFacts($location, $profile),
            'brand_voice' => $this->brandVoiceFacts($location),
            'confirmed_business_facts' => $this->confirmedBusinessFacts($location),
            'approved_customer_sources' => $this->approvedSourceFacts($location),
            'recent_content_history' => $this->recentContentFacts($location),
            'positive_review_themes' => $this->positiveReviewFacts($location),
            'customer_issue_themes' => $this->customerIssueFacts($location),
            'profile_content_gaps' => $this->profileContentGapFacts($location),
            'local_search_language' => $this->localSearchLanguageFacts($location),
            'local_events' => $this->localEventFacts($location),
            'timing' => $this->timingFacts($location),
        ];

        $warnings = [];

        if ($profile === null) {
            $warnings[] = [
                'code' => 'no_verified_profile_snapshot',
                'message' => 'No recent verified Google profile snapshot: use only the customer-confirmed facts and approved sources.',
            ];
        }

        $facts = array_filter($facts, fn (mixed $section): bool => $section !== [] && $section !== null);

        return [
            'facts' => $facts,
            'warnings' => $warnings,
            'fact_keys' => array_keys($facts),
            'fingerprint' => $this->fingerprint($facts),
        ];
    }

    public function promptVersion(): string
    {
        return self::PROMPT_VERSION;
    }

    /**
     * @return array<string, mixed>
     */
    private function businessFacts(Location $location, ?BusinessProfileSnapshot $profile): array
    {
        $raw = (array) ($profile->raw_payload ?? []);

        return array_filter([
            'name' => (string) $location->name,
            'city' => $location->city,
            'state' => $location->state,
            'country' => $location->country,
            'primary_category' => $profile?->primary_category,
            'additional_categories' => array_slice(array_values((array) ($profile?->additional_categories ?? [])), 0, 6) ?: null,
            'google_description' => filled($profile?->description) ? Str::limit((string) $profile->description, 400) : null,
            'verified_services' => array_slice($this->names($raw['services'] ?? []), 0, 15) ?: null,
            'verified_attributes' => array_slice($this->names($raw['attributes'] ?? ($raw['attributes_available'] ?? [])), 0, 10) ?: null,
            'verified_hours_present' => $profile !== null ? (bool) data_get($profile->work_hours ?? [], 'timetable') : null,
            'booking_link_present' => filled(data_get($raw, 'book_online_url')) ?: null,
            'website' => filled($profile?->website) ? (string) $profile->website : ($location->website_url ?: null),
        ], fn (mixed $value): bool => $value !== null && $value !== [] && $value !== false);
    }

    /**
     * @return array<string, mixed>
     */
    private function brandVoiceFacts(Location $location): array
    {
        $tenant = $location->tenant;

        if ($tenant === null) {
            return [];
        }

        $summary = $this->brandVoice->summaryForTenant($tenant);

        return filled($summary) ? ['summary' => Str::limit((string) $summary, 400)] : [];
    }

    /**
     * Customer-confirmed services, products, offers and events.
     *
     * @return array<string, mixed>
     */
    private function confirmedBusinessFacts(Location $location): array
    {
        $plan = LocationGrowthPlan::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->first();

        if ($plan === null) {
            return [];
        }

        return array_filter([
            'services' => array_values((array) $plan->planned_services) ?: null,
            'products' => array_values((array) $plan->planned_products) ?: null,
            'offers' => array_values((array) $plan->planned_offers) ?: null,
            'events' => array_values((array) $plan->planned_events) ?: null,
            'notes' => filled($plan->notes) ? Str::limit((string) $plan->notes, 400) : null,
        ], fn (mixed $value): bool => $value !== null && $value !== []);
    }

    /**
     * Approved content sources the customer added themselves.
     *
     * @return array<int, array<string, mixed>>
     */
    private function approvedSourceFacts(Location $location): array
    {
        return LocationContentIdea::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->where('status', LocationContentIdea::STATUS_AVAILABLE)
            ->orderByDesc('priority')
            ->latest('created_at')
            ->limit(6)
            ->get()
            ->map(fn (LocationContentIdea $idea): array => array_filter([
                'type' => (string) $idea->source_type,
                'fact' => Str::limit((string) $idea->content, 300),
                'link' => filled($idea->source_url) ? (string) $idea->source_url : null,
                'use_soon' => $idea->priority === LocationContentIdea::PRIORITY_USE_SOON ? true : null,
            ]))
            ->values()
            ->all();
    }

    /**
     * What Greplio (and the profile) already published or prepared recently.
     *
     * @return array<string, mixed>
     */
    private function recentContentFacts(Location $location): array
    {
        $published = LocationBusinessPost::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->orderByDesc('post_date')
            ->limit(6)
            ->get()
            ->map(fn (LocationBusinessPost $post): array => array_filter([
                'date' => $this->dateLabel($post->post_date),
                'excerpt' => filled($post->post_text) ? Str::limit((string) $post->post_text, 180) : null,
                'type' => $post->post_type,
            ]))
            ->values()
            ->all();

        $handled = ContentIdea::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->whereIn('status', [ContentIdea::STATUS_USED, ContentIdea::STATUS_DISMISSED])
            ->orderByDesc('updated_at')
            ->limit(10)
            ->get()
            ->map(fn (ContentIdea $idea): string => (string) $idea->title)
            ->values()
            ->all();

        return array_filter([
            'recent_google_posts' => $published ?: null,
            'already_used_or_dismissed_topics' => $handled ?: null,
        ], fn (mixed $value): bool => $value !== null && $value !== []);
    }

    /**
     * Recurring positive themes only. Negative complaints are never turned
     * into promotional claims, so they are excluded here by policy.
     *
     * @return array<int, array<string, mixed>>
     */
    private function positiveReviewFacts(Location $location): array
    {
        return Review::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->where('rating', '>=', 4)
            ->whereNotNull('review_text')
            ->where('review_text', '!=', '')
            ->orderByDesc('reviewed_at')
            ->limit(5)
            ->get()
            ->map(fn (Review $review): array => array_filter([
                'rating' => $review->rating,
                'when' => $this->dateLabel($review->reviewed_at),
                'what_customers_mention' => Str::limit(trim((string) $review->review_text), 220),
            ]))
            ->values()
            ->all();
    }

    /**
     * Recurring customer-issue themes Greplio already understands.
     *
     * @return array<int, array<string, mixed>>
     */
    private function customerIssueFacts(Location $location): array
    {
        $analyses = CustomerIssueAnalysis::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->whereNotNull('primary_issue_code')
            ->orderByDesc('review_occurred_at')
            ->limit(60)
            ->get(['id', 'primary_issue_code', 'primary_issue', 'issue_codes', 'recurrence', 'review_occurred_at']);

        if ($analyses->isEmpty()) {
            return [];
        }

        $openLookup = array_flip(array_map('intval', CustomerIssue::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->whereNull('resolved_at')
            ->whereNull('dismissed_at')
            ->pluck('review_id')
            ->all()));

        $themes = [];

        foreach ($analyses as $analysis) {
            $code = (string) $analysis->primary_issue_code;

            if ($code === '') {
                continue;
            }

            $themes[$code] ??= [
                'code' => $code,
                'label' => $this->humaniseCode($code),
                'occurrences' => 0,
                'latest' => null,
                'open' => 0,
            ];

            $themes[$code]['occurrences']++;
            $latest = $this->dateLabel($analysis->review_occurred_at);
            $themes[$code]['latest'] = $latest ?? $themes[$code]['latest'];

            if (isset($openLookup[(int) $analysis->review_id])) {
                $themes[$code]['open']++;
            }
        }

        $themes = array_values(array_filter($themes, fn (array $theme): bool => $theme['occurrences'] >= 2));
        usort($themes, fn (array $a, array $b): int => $b['occurrences'] <=> $a['occurrences']);

        return array_slice($themes, 0, 4);
    }

    /**
     * Profile gaps Greplio could honestly address with content.
     *
     * @return array<int, array<string, mixed>>
     */
    private function profileContentGapFacts(Location $location): array
    {
        return GoogleProfileHealthIssue::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->where('status', 'needs_action')
            ->whereIn('issue_key', ['missing_description', 'missing_hours', 'missing_photos', 'missing_logo', 'publish_google_post'])
            ->orderBy('issue_role')
            ->limit(4)
            ->get(['id', 'issue_key', 'title', 'issue_role'])
            ->map(fn (GoogleProfileHealthIssue $issue): array => [
                'gap' => (string) $issue->issue_key,
                'title' => Str::limit((string) $issue->title, 120, ''),
            ])
            ->values()
            ->all();
    }

    /**
     * The audience/topic language Greplio already measures for this location.
     * Never a ranking claim: only the words customers search with.
     *
     * @return array<int, array<string, string>>
     */
    private function localSearchLanguageFacts(Location $location): array
    {
        return LocationVisibilityTerm::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->where('is_active', true)
            ->orderBy('id')
            ->limit(6)
            ->get(['term', 'metadata'])
            ->map(fn (LocationVisibilityTerm $term): array => array_filter([
                'term' => (string) $term->term,
                'intent' => (string) data_get($term->metadata, 'intent_class', ''),
            ], fn (string $value): bool => $value !== ''))
            ->values()
            ->all();
    }

    private function humaniseCode(string $code): string
    {
        return Str::headline(str_replace('_', ' ', mb_strtolower($code)));
    }

    /**
     * Only real, dated, upcoming local events reach the strategist.
     *
     * A usable local event must come from a discovered source, carry a date and
     * be in the future. Undated listing pages, past events and Greplio's own
     * seasonal prompt records are discovery bookkeeping, not events; passing
     * them on as "local events" is what makes a model invent one.
     *
     * @return array<int, array<string, string>>
     */
    private function localEventFacts(Location $location): array
    {
        return LocationSeoEventOpportunity::query()
            ->where('tenant_id', $location->tenant_id)
            ->where('location_id', $location->id)
            ->where('default_queue_visible', true)
            ->whereNotNull('title')
            ->whereNotNull('source_domain')
            ->whereNotNull('parsed_event_start_date')
            ->where('parsed_event_start_date', '>=', now()->startOfDay()->toDateString())
            ->where(function ($query): void {
                $query->whereNull('event_record_type')
                    ->orWhere('event_record_type', '!=', 'seasonal_prompt');
            })
            ->orderBy('parsed_event_start_date')
            ->limit(4)
            ->get()
            ->map(fn (LocationSeoEventOpportunity $event): array => array_filter([
                'title' => Str::limit((string) $event->title, 160),
                'when' => $this->dateLabel($event->parsed_event_start_date),
                'where' => filled($event->city) ? Str::limit((string) $event->city, 120) : null,
            ], fn (mixed $value): bool => filled($value)))
            ->values()
            ->all();
    }

    /**
     * @return array<string, string>
     */
    private function timingFacts(Location $location): array
    {
        $now = Carbon::now($location->timezone ?: config('app.timezone'));

        return [
            'today' => $now->toDateString(),
            'month' => $now->format('F'),
            'season' => $this->season($now),
        ];
    }

    private function dateLabel(mixed $value): ?string
    {
        return filled($value) ? Carbon::parse((string) $value)->toDateString() : null;
    }

    private function season(Carbon $now): string
    {
        return match (true) {
            $now->month >= 3 && $now->month <= 5 => 'spring',
            $now->month >= 6 && $now->month <= 8 => 'summer',
            $now->month >= 9 && $now->month <= 11 => 'autumn',
            default => 'winter',
        };
    }

    /**
     * @param  array<int, mixed>  $items
     * @return array<int, string>
     */
    private function names(array $items): array
    {
        $names = [];

        foreach ($items as $item) {
            $name = is_array($item)
                ? (string) ($item['name'] ?? $item['title'] ?? '')
                : (string) $item;

            $name = trim($name);

            if ($name !== '') {
                $names[] = Str::limit($name, 80, '');
            }
        }

        return array_values(array_unique($names));
    }

    /**
     * Weekly bucket so the opportunity pool refreshes at most once a week for
     * unchanged signals, and immediately when a real input changes.
     *
     * @param  array<string, mixed>  $facts
     */
    private function fingerprint(array $facts): string
    {
        $stable = $facts;
        unset($stable['timing']['today']);
        $stable['timing']['week'] = now()->format('o-W');

        return hash('sha256', json_encode([self::PROMPT_VERSION, $stable], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '');
    }
}
