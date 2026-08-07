<?php

namespace App\Services\Greplio;

use App\Models\Location;
use App\Models\LocationSeoEventOpportunity;
use App\Models\LocationSeoSuggestion;
use App\Models\Tenant;
use Illuminate\Support\Str;

/**
 * Simple per-opportunity SEO post draft generator.
 *
 * Evaluates one event opportunity, decides applicability,
 * and generates a Brand Voice-aware draft if applicable.
 */
class LocationSeoEventPostDraftService
{
    public const FIT_GOOD = 'good_fit';

    public const FIT_VERIFY = 'verify_first';

    public const FIT_NOT_SUITABLE = 'not_suitable';

    public const FIT_OUTDATED = 'outdated';

    public const STATUS_DRAFT_READY = 'draft_ready';

    public const STATUS_NEEDS_REVIEW = 'needs_review';

    public const STATUS_NOT_SUITABLE = 'not_suitable';

    public const STATUS_NOT_GENERATED = 'not_generated';

    public const STATUS_DISMISSED = 'dismissed';

    public const SUGGESTION_TYPE = 'event_post_draft';

    /**
     * Bar/Pub hidden patterns — if the source title/summary contains these, it's not suitable.
     */
    private const NOT_SUITABLE_PATTERNS = [
        'back to school', 'children', 'kids', 'school', 'classroom',
        'parent-teacher', 'medical', 'doctor', 'dental', 'clinic',
        'legal', 'government', 'seminar', 'workshop', 'conference',
        'toddler', 'baby', 'pediatric', 'real estate', 'mortgage',
    ];

    /**
     * Evaluate and generate a draft for one opportunity.
     */
    public function evaluate(
        LocationSeoEventOpportunity $opportunity,
        Location $location,
        Tenant $tenant,
    ): array {
        $industry = $tenant->industryOnboardingSetting?->industry ?? 'other';
        $brandVoice = $tenant->brandVoiceSetting;
        $tone = $brandVoice?->tone ?? 'calm-warm-casual-professional';

        // Step 1: determine applicability
        $applicability = $this->determineApplicability($opportunity, $industry);

        if ($applicability === self::FIT_NOT_SUITABLE) {
            return $this->notSuitableResult($opportunity, $industry);
        }

        if ($applicability === self::FIT_OUTDATED) {
            return $this->outdatedResult($opportunity);
        }

        // Step 2: generate draft
        $isSourcePage = $opportunity->event_record_type === 'event_source_page';
        $needsSourceCheck = $isSourcePage || $applicability === self::FIT_VERIFY;
        $locationName = $location->name ?? 'your area';
        $sourceTitle = $opportunity->title ?? '';
        $sourceDomain = $opportunity->source_domain ?? '';

        $postText = $this->generatePostText($opportunity, $locationName, $industry, $isSourcePage);
        $shortText = Str::limit($postText, 120);
        $cta = $this->generateCta($industry, $isSourcePage);
        $photoBrief = $this->generatePhotoBrief($locationName, $industry);
        $whatToVerify = $this->generateWhatToVerify($isSourcePage);

        $draftStatus = $needsSourceCheck ? self::STATUS_NEEDS_REVIEW : self::STATUS_DRAFT_READY;

        return [
            'applicability' => $applicability,
            'applicability_reason' => $this->applicabilityReason($applicability, $industry, $sourceTitle),
            'draft_status' => $draftStatus,
            'suggested_post_text' => $postText,
            'suggested_post_short_text' => $shortText,
            'suggested_cta' => $cta,
            'suggested_photo_brief' => $photoBrief,
            'what_to_verify' => $whatToVerify,
            'needs_source_check' => $needsSourceCheck,
            'skipped_reason' => null,
            'brand_voice_business_type' => $industry,
            'brand_voice_tone' => $tone,
        ];
    }

    /**
     * Persist the draft as a LocationSeoSuggestion.
     */
    public function persist(int $tenantId, LocationSeoEventOpportunity $opportunity, array $result): void
    {
        if ($result['draft_status'] === self::STATUS_NOT_SUITABLE) {
            return; // Don't persist drafts for not-suitable rows
        }

        $hash = md5(json_encode([
            $tenantId,
            $opportunity->id,
            $result['applicability'],
            $result['suggested_post_text'] ?? '',
        ]));

        LocationSeoSuggestion::query()->updateOrCreate(
            [
                'tenant_id' => $tenantId,
                'location_seo_event_opportunity_id' => $opportunity->id,
                'suggestion_type' => self::SUGGESTION_TYPE,
            ],
            [
                'location_id' => $opportunity->location_id,
                'title' => $opportunity->title,
                'summary' => $result['applicability_reason'] ?? '',
                'suggested_post_text' => $result['suggested_post_text'] ?? null,
                'suggested_post_short_text' => $result['suggested_post_short_text'] ?? null,
                'suggested_cta' => $result['suggested_cta'] ?? null,
                'suggested_photo_brief' => $result['suggested_photo_brief'] ?? null,
                'source_event_title' => $opportunity->title,
                'source_domain' => $opportunity->source_domain,
                'ai_provider' => 'rule_based_simple_v1',
                'generated_at' => now(),
                'status' => $result['draft_status'] === self::STATUS_DRAFT_READY ? 'suggested' : 'needs_verification',
                'priority' => $result['draft_status'] === self::STATUS_DRAFT_READY ? 5 : 3,
                'metadata' => [
                    'event_post_simple_v1' => true,
                    'applicability' => $result['applicability'],
                    'applicability_reason' => $result['applicability_reason'],
                    'what_to_verify' => $result['what_to_verify'],
                    'needs_source_check' => $result['needs_source_check'],
                    'brand_voice_business_type' => $result['brand_voice_business_type'],
                    'brand_voice_tone' => $result['brand_voice_tone'],
                    'disclaimer' => 'Internal draft only. Review before publishing. Greplio never auto-publishes.',
                ],
                'input_hash' => $hash,
            ]
        );
    }

    private function determineApplicability(LocationSeoEventOpportunity $opp, string $industry): string
    {
        if (in_array($opp->owner_action_v2, ['skip', 'historical'], true)) {
            return $opp->owner_action_v2 === 'historical' ? self::FIT_OUTDATED : self::FIT_NOT_SUITABLE;
        }

        $text = strtolower(($opp->title ?? '').' '.($opp->summary ?? '').' '.($opp->source_domain ?? ''));

        foreach (self::NOT_SUITABLE_PATTERNS as $pattern) {
            if (str_contains($text, $pattern)) {
                return self::FIT_NOT_SUITABLE;
            }
        }

        if ($opp->event_record_type === 'event_source_page') {
            return self::FIT_VERIFY;
        }

        return self::FIT_GOOD;
    }

    private function notSuitableResult(LocationSeoEventOpportunity $opp, string $industry): array
    {
        $reason = $industry === 'bar_pub'
            ? 'Not suitable for a bar/pub — content is not related to nightlife, events, or social plans.'
            : 'Not suitable for this business type.';

        if (in_array($opp->owner_action_v2, ['skip'], true)) {
            $reason = 'Marked as not suitable.';
        }

        return [
            'applicability' => self::FIT_NOT_SUITABLE,
            'applicability_reason' => $reason,
            'draft_status' => self::STATUS_NOT_SUITABLE,
            'suggested_post_text' => null,
            'suggested_post_short_text' => null,
            'suggested_cta' => null,
            'suggested_photo_brief' => null,
            'what_to_verify' => null,
            'needs_source_check' => false,
            'skipped_reason' => $reason,
            'brand_voice_business_type' => $industry,
            'brand_voice_tone' => null,
        ];
    }

    private function outdatedResult(LocationSeoEventOpportunity $opp): array
    {
        return [
            'applicability' => self::FIT_OUTDATED,
            'applicability_reason' => 'Historical or past event — no longer relevant.',
            'draft_status' => self::STATUS_NOT_SUITABLE,
            'suggested_post_text' => null,
            'suggested_post_short_text' => null,
            'suggested_cta' => null,
            'suggested_photo_brief' => null,
            'what_to_verify' => null,
            'needs_source_check' => false,
            'skipped_reason' => 'Historical or past event.',
            'brand_voice_business_type' => null,
            'brand_voice_tone' => null,
        ];
    }

    private function generatePostText(
        LocationSeoEventOpportunity $opp,
        string $locationName,
        string $industry,
        bool $isSourcePage,
    ): string {
        if ($industry !== 'bar_pub') {
            $source = $opp->title ?? 'local events';

            return "Did you know about {$source} near {$locationName}? Stop by and make the most of what is happening in the area.";
        }

        $title = strtolower($opp->title ?? '');
        $summary = strtolower($opp->summary ?? '');

        if (str_contains($title.$summary, 'concert') || str_contains($title.$summary, 'live music')) {
            return "Planning a concert night nearby? Start or end the evening with a relaxed drink and good company around {$locationName}. We keep the atmosphere easy, warm, and welcoming.";
        }

        if (str_contains($title.$summary, 'festival') || str_contains($title.$summary, 'fair')) {
            return "Festival energy around {$locationName} brings the city alive. Before or after the crowds, stop by for a drink where the pace is yours and the company is good.";
        }

        if (str_contains($title.$summary, 'weekend') || str_contains($title.$summary, 'saturday') || str_contains($title.$summary, 'sunday')) {
            return "Making weekend plans around {$locationName}? Add a relaxed drink with friends to the evening and let the night feel a little more complete.";
        }

        if (str_contains($title.$summary, 'sports') || str_contains($title.$summary, 'game')) {
            return "Game day plans around {$locationName}? Gather friends, grab a drink, and settle into the atmosphere — whether you are celebrating a win or just enjoying the evening.";
        }

        if (str_contains($title.$summary, 'rooftop') || str_contains($title.$summary, 'skyline') || str_contains($title.$summary, 'view')) {
            return "Evening plans with a view near {$locationName}? Come by for a relaxed drink at golden hour — skyline, conversation, and a well-made drink waiting for you.";
        }

        if ($isSourcePage) {
            return "Heading out around {$locationName}? Make the evening your own — stop by for a relaxed drink, good company, and an easy start or finish to your plans.";
        }

        return "Something is happening near {$locationName} — and that is a good reason to step out. Whether you are wrapping up the day or just getting started, a relaxed drink in good company makes the evening better.";
    }

    private function generateCta(string $industry, bool $isSourcePage): string
    {
        return $industry === 'bar_pub'
            ? 'Stop by this evening'
            : 'Visit us today';
    }

    private function generatePhotoBrief(string $locationName, string $industry): string
    {
        return $industry === 'bar_pub'
            ? "Warm interior or drink photo near {$locationName}"
            : "Storefront or interior photo near {$locationName}";
    }

    private function generateWhatToVerify(bool $isSourcePage): string
    {
        if ($isSourcePage) {
            return 'Do not mention a specific event or date unless verified. Confirm content fits your business. Publish manually only.';
        }

        return 'Confirm details before publishing. Publish manually only.';
    }

    private function applicabilityReason(string $fit, string $industry, string $sourceTitle): string
    {
        return match ($fit) {
            self::FIT_GOOD => 'This event is relevant to your business audience.',
            self::FIT_VERIFY => 'Based on a general event source — verify details before relying on it.',
            default => 'Not a good fit.',
        };
    }
}
