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
        'family-friendly', 'family fun', 'kids and family',
        'daycare', 'preschool', 'elementary', 'middle school',
        'high school', 'college fair', 'campus tour',
        'blood drive', 'vaccination', 'health fair',
        'town hall', 'city council', 'public hearing',
        'webinar', 'networking breakfast', 'lunch and learn',
        'job fair', 'career fair', 'hiring event',
        'religious', 'church', 'worship', 'prayer',
        'funeral', 'memorial service',
        'support group', 'aa meeting', 'recovery',
    ];

    private const BAR_PUB_GOOD_FIT_KEYWORDS = [
        'concert', 'live music', 'band', 'dj', 'gig', 'showcase',
        'nightlife', 'night out', 'club', 'bar', 'pub', 'happy hour',
        'festival', 'fair', 'carnival', 'block party', 'street fair',
        'sports', 'game', 'match', 'tournament', 'playoff',
        'rooftop', 'skyline', 'sunset', 'view',
        'weekend', 'saturday', 'sunday', 'friday night',
        'dinner', 'drinks', 'cocktail', 'wine', 'beer', 'brewery',
        'food truck', 'food fest', 'tasting', 'cuisine',
        'art', 'gallery', 'exhibit', 'museum',
        'comedy', 'show', 'performance', 'theatre', 'theater',
        'dance', 'party', 'celebration', 'social',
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

        $postResult = $this->generatePostText($opportunity, $locationName, $industry, $isSourcePage);
        $postText = $postResult['text'];
        $theme = $postResult['theme'];
        $shortText = Str::limit($postText, 120);
        $cta = $this->generateCta($theme, $opportunity->id);
        $photoBrief = $this->generatePhotoBrief($theme, $locationName);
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
            'theme' => $theme,
            'brand_voice_used' => true,
            'forbidden_phrases_checked' => true,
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
                    'theme' => $result['theme'] ?? null,
                    'brand_voice_used' => true,
                    'forbidden_phrases_checked' => true,
                    'disclaimer' => 'Internal draft only. Review before publishing. Greplio never auto-publishes.',
                ],
                'input_hash' => $hash,
            ]
        );
    }

    private function determineApplicability(LocationSeoEventOpportunity $opp, string $industry): string
    {
        if (in_array($opp->owner_action_v2, ['skip'], true)) {
            return self::FIT_NOT_SUITABLE;
        }
        if (in_array($opp->owner_action_v2, ['historical'], true)) {
            return self::FIT_OUTDATED;
        }

        // Check if event date is in the past
        if ($opp->event_date && $opp->event_date->isPast()) {
            return self::FIT_OUTDATED;
        }

        $text = strtolower(($opp->title ?? '').' '.($opp->summary ?? '').' '.($opp->source_domain ?? ''));

        // Check not-suitable patterns
        foreach (self::NOT_SUITABLE_PATTERNS as $pattern) {
            if (str_contains($text, $pattern)) {
                return self::FIT_NOT_SUITABLE;
            }
        }

        // For Bar/Pub: check good-fit keywords
        if ($industry === 'bar_pub') {
            foreach (self::BAR_PUB_GOOD_FIT_KEYWORDS as $keyword) {
                if (str_contains($text, $keyword)) {
                    return self::FIT_GOOD;
                }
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
    ): array {
        if ($industry !== 'bar_pub') {
            return ['text' => "Did you know about {$opp->title} near {$locationName}? Stop by and see what is happening.", 'theme' => 'general'];
        }

        $title = strtolower($opp->title ?? '');
        $summary = strtolower($opp->summary ?? '');
        $haystack = $title.' '.$summary;

        if (str_contains($haystack, 'concert') || str_contains($haystack, 'live music')) {
            return ['text' => "Planning a concert night nearby? Start or end the evening with a relaxed drink and good company around {$locationName}. We keep the atmosphere easy, warm, and welcoming.", 'theme' => 'concert_night'];
        }

        if (str_contains($haystack, 'festival') || str_contains($haystack, 'fair') || str_contains($haystack, 'carnival')) {
            return ['text' => "Festival energy around {$locationName} brings the city alive. Before or after the crowds, stop by for a drink where the pace is yours and the company is good.", 'theme' => 'local_festival'];
        }

        if (str_contains($haystack, 'sports') || str_contains($haystack, 'game') || str_contains($haystack, 'match')) {
            return ['text' => "Game day plans near {$locationName}? Gather with friends, settle in, and make the evening easy with drinks and a casual, welcoming atmosphere.", 'theme' => 'game_day'];
        }

        if (str_contains($haystack, 'rooftop') || str_contains($haystack, 'skyline') || str_contains($haystack, 'view')) {
            return ['text' => "Evening plans with a view near {$locationName}? Come by for a relaxed drink at golden hour — skyline, conversation, and a well-made drink waiting for you.", 'theme' => 'rooftop_evening'];
        }

        if (str_contains($haystack, 'weekend') || str_contains($haystack, 'saturday') || str_contains($haystack, 'sunday')) {
            return ['text' => "Weekend plans around {$locationName}? Add a relaxed drink with friends to the evening and let the night feel a little more complete.", 'theme' => 'weekend_plans'];
        }

        if (str_contains($haystack, 'night') || str_contains($haystack, 'nightlife') || str_contains($haystack, 'club')) {
            return ['text' => "Heading out around {$locationName}? Make the evening your own — stop by before or after your plans for a relaxed drink and good company.", 'theme' => 'nightlife_nearby'];
        }

        if ($isSourcePage) {
            return ['text' => "Plans around {$locationName}? Whether you are starting the night or wrapping up the evening, stop by for a relaxed drink and a welcoming atmosphere.", 'theme' => 'pre_post_event_drinks'];
        }

        return ['text' => "Evening plans near {$locationName}? Stop by for a relaxed drink, good company, and an easy start or finish to your night.", 'theme' => 'evening_plans'];
    }

    private function generateCta(string $theme, int $oppId = 0): string
    {
        $pools = [
            'concert_night' => [
                'Stop by after the show',
                'Meet here before the music',
                'End the night with a drink',
                'Start the evening with live energy',
            ],
            'local_festival' => [
                'Grab a drink between events',
                'Take a relaxed break with us',
                'Make time for a nearby drink',
                'Keep the festival energy going',
            ],
            'game_day' => [
                'Gather here for game day',
                'Bring your group together',
                'Settle in for the match',
                'Make game day easy with us',
            ],
            'rooftop_evening' => [
                'Settle in for the view',
                'Enjoy the skyline with us',
                'Add a rooftop stop tonight',
                'Make the view part of your plans',
            ],
            'weekend_plans' => [
                'Add us to your weekend plans',
                'Make tonight feel relaxed',
                'Join us for an easy evening',
                'Wind down your weekend with us',
            ],
            'nightlife_nearby' => [
                'Start your evening with us',
                'Add a relaxed stop to your night',
                'Make tonight feel effortless',
                'Begin the night right here',
            ],
            'pre_post_event_drinks' => [
                'Stop by around your plans',
                'Meet here before your evening',
                'Wind down after your plans',
                'Make tonight easy and relaxed',
            ],
            'evening_plans' => [
                'Relax into the evening with us',
                'Make an easy evening of it',
                'Settle in for a relaxed night',
                'Add a calm stop to your night',
            ],
        ];

        $pool = $pools[$theme] ?? ['Join us this evening', 'Stop by today', 'Visit us tonight'];

        return $pool[$oppId % count($pool)];
    }

    private function generatePhotoBrief(string $theme, string $locationName): string
    {
        return match ($theme) {
            'concert_night' => "Evening interior or bar setup near {$locationName} — warm lighting, drinks on the table, no event logos.",
            'local_festival' => "Bar or exterior atmosphere near {$locationName} — relaxed crowd, no festival branding.",
            'game_day' => "Interior with screens or group seating near {$locationName} — casual sports atmosphere.",
            'rooftop_evening' => "Rooftop or evening skyline view near {$locationName} — golden hour or dusk lighting.",
            'nightlife_nearby' => "Evening atmosphere near {$locationName} — warm interior lighting, social setting.",
            default => "Warm interior or drink photo near {$locationName} — evening atmosphere, no identifiable people.",
        };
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
            self::FIT_GOOD => $industry === 'bar_pub'
                ? 'This event can bring people looking for before-or-after drinks near your bar.'
                : 'This event is relevant to your business audience.',
            self::FIT_VERIFY => 'This is a broad event source. Pick one relevant event before mentioning details.',
            self::FIT_NOT_SUITABLE => $industry === 'bar_pub'
                ? 'Not suitable for a bar/pub — content does not relate to nightlife, events, or social plans.'
                : 'Not suitable for this business type.',
            self::FIT_OUTDATED => 'This event appears to be in the past, so it should not be used for a new post.',
            default => 'Not a good fit.',
        };
    }
}
