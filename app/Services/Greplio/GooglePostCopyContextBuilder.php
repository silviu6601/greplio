<?php

namespace App\Services\Greplio;

use App\Models\BrandVoiceSetting;
use App\Models\BusinessProfileSnapshot;
use App\Models\ContentIdea;
use App\Models\Location;
use App\Models\LocationContentIdea;
use App\Models\LocationGrowthPlan;
use App\Models\LocationSeoSuggestion;
use Illuminate\Support\Carbon;

/**
 * Provider-independent Google post copy grounding.
 *
 * Shared by the legacy manual generator (GooglePostTextGenerator) and the
 * Step 3B.1 manager preparation path so both produce IDENTICAL grounded
 * context. Only approved/customer-supplied context is used: idea, growth-plan
 * guardrails, profile snapshot facts, brand voice, verified event facts.
 * Never invents offers, prices, events, hours, or claims.
 */
class GooglePostCopyContextBuilder
{
    /**
     * @return array<string, mixed>
     */
    public function build(LocationSeoSuggestion $post): array
    {
        /** @var Location|null $location */
        $location = $post->location;

        $growthPlan = $location
            ? LocationGrowthPlan::query()->where('location_id', $location->id)->first()
            : null;

        $snapshot = $location
            ? BusinessProfileSnapshot::query()
                ->where('tenant_id', $location->tenant_id)
                ->where('location_id', $location->id)
                ->latest('synced_at')
                ->first()
            : null;

        $brandVoice = $post->tenant_id
            ? BrandVoiceSetting::query()->where('tenant_id', $post->tenant_id)->first()
            : null;

        $idea = $post->post_source === 'idea_source' && $post->post_source_record_id
            ? LocationContentIdea::query()->find($post->post_source_record_id)
            : null;

        /*
         * Step 29B — a post prepared from a Content Idea carries the approved
         * strategy brief: topic, angle, key points, grounding and visual. The
         * writer translates that brief; it never has to rediscover strategy.
         */
        $contentIdea = $post->post_source === 'content_idea' && $post->post_source_record_id
            ? ContentIdea::query()
                ->where('tenant_id', $post->tenant_id)
                ->whereKey((int) $post->post_source_record_id)
                ->first()
            : null;

        $sourceSuggestion = $post->post_source !== 'content_idea' && $post->post_source_record_id && ! $idea
            ? LocationSeoSuggestion::query()->find($post->post_source_record_id)
            : null;

        $contentStrategyBrief = $contentIdea?->strategyBrief();

        return [
            'content_strategy_brief' => $contentStrategyBrief,
            'post' => [
                'title' => $post->title,
                'summary' => $post->summary,
                'existing_draft' => $post->suggested_post_text,
                'post_type' => $post->post_type ?? 'update',
                'language' => $this->languageFor($location),
            ],
            'location' => $location ? [
                'name' => $location->name,
                'city' => $location->city,
                'state' => $location->state,
                'country' => $location->country,
                'address' => $location->formatted_address,
                'website' => $location->website_url,
            ] : [],
            'business_type' => $snapshot?->primary_category
                ?: ($snapshot?->additional_categories[0] ?? null),
            'business_profile' => $snapshot ? [
                'business_name' => $snapshot->business_name,
                'primary_category' => $snapshot->primary_category,
                'additional_categories' => $snapshot->additional_categories,
                'description' => $snapshot->description,
                'work_hours' => $snapshot->work_hours,
                'rating' => $snapshot->rating,
                'review_count' => $snapshot->review_count,
            ] : [],
            'customer_idea' => $idea ? [
                'content' => $idea->content,
                'source_url' => $idea->source_url,
            ] : null,
            'greplio_suggestion' => $sourceSuggestion ? [
                'title' => $sourceSuggestion->title,
                'summary' => $sourceSuggestion->summary,
                'recommendation' => $sourceSuggestion->suggested_post_text,
                'reason' => $sourceSuggestion->reason,
                'evidence' => $sourceSuggestion->evidence,
                'needs_verification' => $sourceSuggestion->status === 'needs_verification',
                'verify_before_publishing' => $sourceSuggestion->metadata['verify_before_publishing'] ?? null,
            ] : null,
            'approved_business_facts' => $growthPlan ? [
                'services' => $growthPlan->planned_services ?? [],
                'products' => $growthPlan->planned_products ?? [],
                'offers' => $growthPlan->planned_offers ?? [],
                'events' => $growthPlan->planned_events ?? [],
                'notes' => $growthPlan->notes,
            ] : [],
            'review_evidence' => $post->post_source === 'review_driven' || $post->suggestion_type === 'review_driven_content'
                ? [
                    'reason' => $post->reason,
                    'evidence' => $post->evidence,
                ]
                : null,
            'verified_source' => [
                'title' => $post->source_event_title,
                'date' => $post->source_event_date !== null
                    ? Carbon::parse($post->source_event_date)->toDateString()
                    : null,
                'domain' => $post->source_domain,
            ],
            'brand_voice' => $brandVoice ? $brandVoice->summary() : null,
            'dynamic_facts' => app(GooglePostDynamicFactPolicy::class)->annotate($snapshot),
            'approved_capabilities' => $this->capabilitiesFor([
                'idea' => $idea,
                'suggestion' => $sourceSuggestion,
                'growth_plan' => $growthPlan,
                'location' => $location,
                'snapshot' => $snapshot,
            ]),
        ];
    }

    /**
     * Approved transactional capabilities derived ONLY from customer-supplied
     * or profile context. Website presence alone is never booking/ordering
     * capability; a phone field is required for CALL.
     *
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    public function capabilitiesFor(array $context): array
    {
        $idea = $context['idea'] ?? null;
        $suggestion = $context['suggestion'] ?? null;
        $growthPlan = $context['growth_plan'] ?? null;
        $location = $context['location'] ?? null;
        $snapshot = $context['snapshot'] ?? null;

        $approvedText = collect([
            $idea?->content,
            $idea?->source_url,
            $suggestion?->title,
            $suggestion?->summary,
            $suggestion?->suggested_post_text,
            $growthPlan?->planned_services,
            $growthPlan?->planned_products,
            $growthPlan?->planned_offers,
            $growthPlan?->notes,
            $snapshot?->description,
        ])
            ->flatten()
            ->filter(fn ($value): bool => filled($value))
            ->implode(' ');

        $lower = mb_strtolower((string) $approvedText);

        $verifiedUrls = array_values(array_filter([
            $location?->website_url,
            $idea?->source_url,
            $snapshot?->website,
        ], fn ($url): bool => $this->isUsableBusinessUrl($url)));

        return [
            'booking' => $this->mentions($lower, ['reserv', 'book a table', 'book your', 'book online', 'booking']),
            'ordering' => $this->mentions($lower, ['order online', 'place an order', 'ordering', 'orders', 'delivery', 'takeaway', 'takeout']),
            'signup' => $this->mentions($lower, ['sign up', 'sign-up', 'signup', 'register']),
            'tickets' => $this->mentions($lower, ['ticket', 'buy tickets']),
            'shop' => $this->mentions($lower, ['shop', 'store']) && $verifiedUrls !== [],
            'call' => filled($location?->phone) || filled($snapshot?->phone),
            'verified_urls' => $verifiedUrls,
            'approved_context_text' => $approvedText,
        ];
    }

    /**
     * Strip unsupported transactional sentences (e.g. "Reserve your table")
     * when the corresponding capability is not present in approved context.
     * Natural grounded calls such as "Visit us this Sunday" are preserved.
     *
     * @param  array<string, mixed>  $capabilities
     */
    public function sanitizeTransactionalClaims(string $text, array $capabilities): string
    {
        if (blank($text)) {
            return '';
        }

        $rules = [
            'booking' => ['reserve', 'reservation', 'book now', 'book your', 'book a table'],
            'ordering' => ['order now', 'order today', 'place an order'],
            'tickets' => ['buy ticket', 'buy your ticket', 'buy tickets'],
            'signup' => ['sign up', 'sign-up'],
            'shop' => ['shop now'],
        ];

        $sentences = preg_split('/(?<=[.!?])\s+/', trim($text)) ?: [trim($text)];

        $kept = array_filter($sentences, function (string $sentence) use ($rules, $capabilities): bool {
            $lower = mb_strtolower($sentence);

            foreach ($rules as $capability => $phrases) {
                if ($capabilities[$capability] ?? false) {
                    continue;
                }

                foreach ($phrases as $phrase) {
                    if (str_contains($lower, $phrase)) {
                        return false;
                    }
                }
            }

            return true;
        });

        return trim(implode(' ', $kept));
    }

    public function languageFor(?Location $location): string
    {
        $country = strtoupper((string) ($location?->country));

        return match ($country) {
            'RO' => 'ro',
            'DE' => 'de',
            'FR' => 'fr',
            'IT' => 'it',
            'ES' => 'es',
            default => 'en',
        };
    }

    /**
     * @param  array<string>  $needles
     */
    private function mentions(string $haystack, array $needles): bool
    {
        foreach ($needles as $needle) {
            if (str_contains($haystack, $needle)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Demo/test URLs are never treated as verified business destinations.
     */
    private function isUsableBusinessUrl(mixed $url): bool
    {
        if (! is_string($url) || blank($url)) {
            return false;
        }

        $lower = mb_strtolower($url);

        return ! str_contains($lower, 'example.com')
            && ! str_contains($lower, 'example.org')
            && ! str_contains($lower, '.test')
            && ! str_contains($lower, 'localhost');
    }
}
