<?php

namespace App\Services\Greplio;

use App\Constants\IndustryBusinessType;
use App\Models\IndustryOnboardingSetting;
use App\Models\LocationSeoEventOpportunity;
use App\Models\Tenant;
use Illuminate\Support\Str;

class LocationSeoEventOpportunityBusinessFitService
{
    public const FIT_STRONG = 'strong_fit';

    public const FIT_POSSIBLE = 'possible_fit';

    public const FIT_WEAK = 'weak_fit';

    public const FIT_NOT_SUITABLE = 'not_suitable';

    public const FIT_NEEDS_HUMAN_REVIEW = 'needs_human_review';

    public const OWNER_USE_THIS = 'use_this';

    public const OWNER_CHECK_FIRST = 'check_first';

    public const OWNER_NOT_GOOD_FIT = 'not_a_good_fit';

    public const OWNER_HISTORICAL = 'historical';

    // v2 actions
    public const OWNER_READY_TO_DRAFT = 'ready_to_draft';

    public const OWNER_CHOOSE_EVENT_FIRST = 'choose_event_first';

    public const OWNER_REVIEW_DRAFT = 'review_existing_draft';

    public const OWNER_SKIP = 'skip';

    public const OWNER_SOURCE_DRAFT_NEEDS_VERIFICATION = 'source_draft_needs_verification';

    /**
     * @return array{business_fit: string, business_fit_score: int, business_fit_reasons: array<int, string>, business_fit_warnings: array<int, string>, suggested_angle: ?string, blocked_reason: ?string}
     */
    public function classify(LocationSeoEventOpportunity $opportunity, ?Tenant $tenant = null): array
    {
        $industry = $this->getIndustry($tenant ?? $opportunity->tenant);
        $businessType = $industry?->industry ?? IndustryBusinessType::OTHER;

        $title = Str::lower((string) $opportunity->title);
        $titleTerms = $this->titleTerms($title);

        // Check sensitive / always-not-suitable topics first
        $blocked = $this->checkBlocked($title, $businessType);
        if ($blocked !== null) {
            return $blocked;
        }

        // Match business type to event categories
        return $this->matchBusinessToEvent($titleTerms, $title, $businessType);
    }

    private function checkBlocked(string $title, string $businessType): ?array
    {
        $sensitiveTopics = [
            'school' => ['back to school', 'school supplies', 'school year', 'kindergarten', 'elementary school', 'school board'],
            'religious' => ['church service', 'prayer meeting', 'worship service', 'sermon', 'bible study', 'religious ceremony'],
        ];

        foreach ($sensitiveTopics as $topic => $keywords) {
            foreach ($keywords as $keyword) {
                if (Str::contains($title, $keyword)) {
                    if ($topic === 'school' && in_array($businessType, [IndustryBusinessType::BAR_PUB, IndustryBusinessType::RESTAURANT, IndustryBusinessType::CAFE], true)) {
                        return [
                            'business_fit' => self::FIT_NOT_SUITABLE,
                            'business_fit_score' => 10,
                            'business_fit_reasons' => ["{$keyword} content does not clearly fit this business type"],
                            'business_fit_warnings' => ['School-related content typically not suitable for hospitality/leisure businesses'],
                            'suggested_angle' => null,
                            'blocked_reason' => "{$keyword} is not a natural fit for {$businessType}",
                        ];
                    }
                }
            }
        }

        return null;
    }

    /**
     * @param  array<int, string>  $terms
     * @return array{business_fit: string, business_fit_score: int, business_fit_reasons: array<int, string>, business_fit_warnings: array<int, string>, suggested_angle: ?string, blocked_reason: ?string}
     */
    private function matchBusinessToEvent(array $terms, string $title, string $businessType): array
    {
        $strongPatterns = $this->strongFitPatterns($businessType);
        $possiblePatterns = $this->possibleFitPatterns($businessType);

        foreach ($strongPatterns as $pattern) {
            if (Str::contains($title, $pattern)) {
                return [
                    'business_fit' => self::FIT_STRONG,
                    'business_fit_score' => 85,
                    'business_fit_reasons' => ["Natural fit: {$pattern} matches this business"],
                    'business_fit_warnings' => [],
                    'suggested_angle' => $this->angleFor($pattern, $businessType),
                    'blocked_reason' => null,
                ];
            }
        }

        foreach ($possiblePatterns as $pattern) {
            if (Str::contains($title, $pattern)) {
                return [
                    'business_fit' => self::FIT_POSSIBLE,
                    'business_fit_score' => 60,
                    'business_fit_reasons' => ["Possible fit: {$pattern} could work for this business"],
                    'business_fit_warnings' => ['Verify the event details fit the business before generating a draft.'],
                    'suggested_angle' => $this->angleFor($pattern, $businessType),
                    'blocked_reason' => null,
                ];
            }
        }

        return [
            'business_fit' => self::FIT_NEEDS_HUMAN_REVIEW,
            'business_fit_score' => 40,
            'business_fit_reasons' => ['No clear match found for this business type'],
            'business_fit_warnings' => ['Review manually before generating content.'],
            'suggested_angle' => null,
            'blocked_reason' => null,
        ];
    }

    /**
     * @return array<int, string>
     */
    private function strongFitPatterns(string $businessType): array
    {
        return match ($businessType) {
            IndustryBusinessType::BAR_PUB => [
                'concert', 'live music', 'dj', 'nightlife', 'happy hour',
                'sports', 'game day', 'watch party', 'football', 'soccer',
                'festival', 'local festival', 'street fair',
                'food event', 'tasting', 'beer', 'wine', 'cocktail',
                'rooftop', 'after work', 'weekend plans',
                'live entertainment', 'comedy', 'open mic',
                'new year', 'halloween', 'st patrick',
                'local gathering', 'community event',
            ],
            default => [
                'local event', 'community', 'festival', 'holiday',
                'seasonal', 'small business', 'shop local',
            ],
        };
    }

    /**
     * @return array<int, string>
     */
    private function possibleFitPatterns(string $businessType): array
    {
        return match ($businessType) {
            IndustryBusinessType::BAR_PUB => [
                'city event', 'tourism', 'downtown', 'art walk',
                'charity', 'fundraiser', 'networking',
                'summer', 'winter', 'holiday lights',
                'outdoor', 'market', 'pop-up',
                'music', 'dance', 'show',
            ],
            default => [
                'event', 'gathering', 'celebration',
                'music', 'food', 'local',
            ],
        };
    }

    private function angleFor(string $pattern, string $businessType): ?string
    {
        if ($businessType === IndustryBusinessType::BAR_PUB) {
            return match (true) {
                Str::contains($pattern, 'concert') || Str::contains($pattern, 'music') || Str::contains($pattern, 'dj') => 'Highlight as pre/post-event drinks or live music nearby.',
                Str::contains($pattern, 'sports') || Str::contains($pattern, 'game') => 'Promote as a watch-party spot with drink specials.',
                Str::contains($pattern, 'festival') || Str::contains($pattern, 'fair') => 'Mention as a nearby attraction — stop by before or after.',
                Str::contains($pattern, 'happy hour') || Str::contains($pattern, 'after work') => 'Direct fit — promote your bar as the place to unwind.',
                default => 'Connect this event to drinks, nightlife, or social gathering.',
            };
        }

        return 'Connect this event to your business offerings naturally.';
    }

    /**
     * @return array<int, string>
     */
    private function titleTerms(string $title): array
    {
        return collect(explode(' ', Str::of($title)->lower()->replaceMatches('/[^a-z0-9\s]/', ' ')->squish()->toString()))
            ->filter(fn ($w) => strlen($w) > 1)
            ->toArray();
    }

    public function ownerAction(string $businessFit, string $actionability): string
    {
        if ($actionability === 'outdated') {
            return self::OWNER_HISTORICAL;
        }

        if (in_array($businessFit, [self::FIT_NOT_SUITABLE, self::FIT_WEAK], true)) {
            return self::OWNER_NOT_GOOD_FIT;
        }

        return self::OWNER_CHECK_FIRST;
    }

    public function ownerActionWithKind(string $businessFit, string $actionability, ?string $opportunityKind): string
    {
        if ($actionability === 'outdated') {
            return self::OWNER_HISTORICAL;
        }

        if (in_array($businessFit, [self::FIT_NOT_SUITABLE, self::FIT_WEAK], true)) {
            return self::OWNER_NOT_GOOD_FIT;
        }

        // Directories, source pages, social media — never "use this"
        $nonSpecificKinds = ['event_directory', 'attraction_or_things_to_do', 'social_page', 'event_source_page', 'ticketing_search_page'];
        if (in_array($opportunityKind, $nonSpecificKinds, true)) {
            return self::OWNER_CHECK_FIRST;
        }

        // Only specific_event or seasonal_prompt with strong fit can be use_this
        if ($businessFit === self::FIT_STRONG && $actionability === 'ready_to_generate') {
            return self::OWNER_USE_THIS;
        }

        return self::OWNER_CHECK_FIRST;
    }

    public function ownerNextStep(string $ownerAction): string
    {
        return match ($ownerAction) {
            self::OWNER_USE_THIS => 'Generate a draft post',
            self::OWNER_CHECK_FIRST => 'Open the source and confirm the event',
            self::OWNER_NOT_GOOD_FIT => 'Skip this — it does not fit this business',
            self::OWNER_HISTORICAL => 'Historical only',
            self::OWNER_SOURCE_DRAFT_NEEDS_VERIFICATION => 'Open source, pick event, recreate draft',
            default => 'Review manually',
        };
    }

    public function ownerExplanation(LocationSeoEventOpportunity $opportunity, array $fitResult): string
    {
        $kind = $opportunity->opportunity_kind;

        if ($fitResult['blocked_reason'] !== null) {
            return "Skip: {$fitResult['blocked_reason']}.";
        }

        // Source pages with drafts generated from them need verification
        $sourceKinds = ['event_directory', 'attraction_or_things_to_do', 'social_page', 'event_source_page', 'ticketing_search_page'];
        if (in_array($kind, $sourceKinds, true) && $opportunity->suggestions->isNotEmpty()) {
            return 'Draft needs source check: created from a source page, not a confirmed specific event. Open the source, pick one event, then recreate the draft.';
        }
        if (in_array($kind, ['event_directory', 'attraction_or_things_to_do', 'social_page', 'event_source_page'], true)) {
            $dateInfo = $opportunity->event_date ? 'has a date' : 'no specific date';

            return "Check first: event listing page ({$dateInfo}). Open the source and pick one event before generating.";
        }

        if ($kind === 'ticketing_search_page') {
            return 'Check first: ticketing page. Confirm one specific event before generating.';
        }

        if ($fitResult['business_fit'] === self::FIT_STRONG) {
            return 'Use this: confirmed seasonal opportunity that fits a bar/pub.';
        }

        if ($fitResult['business_fit'] === self::FIT_POSSIBLE) {
            if ($opportunity->event_date === null) {
                return 'Check first: possible fit but no specific date. Verify before generating.';
            }

            return 'Check first: possible fit. Verify the event details before generating.';
        }

        if ($opportunity->actionability === 'needs_verification') {
            return 'Check first: source needs verification. Open and confirm the event.';
        }

        if ($opportunity->event_date === null) {
            return 'Check first: no specific date. Verify before acting.';
        }

        return 'Check first: review this opportunity before taking action.';
    }

    public function ownerActionV2(LocationSeoEventOpportunity $opportunity, array $fitResult): string
    {
        if ($opportunity->actionability === 'outdated') {
            return self::OWNER_HISTORICAL;
        }

        if (in_array($fitResult['business_fit'], [self::FIT_NOT_SUITABLE, self::FIT_WEAK], true)) {
            return self::OWNER_SKIP;
        }

        // Source pages with existing drafts → needs source check
        if ($opportunity->event_record_type === 'event_source_page') {
            if ($opportunity->suggestions->isNotEmpty()) {
                return self::OWNER_SOURCE_DRAFT_NEEDS_VERIFICATION;
            }

            return self::OWNER_CHOOSE_EVENT_FIRST;
        }
        if ($opportunity->event_record_type === 'event_source_page') {
            return self::OWNER_REVIEW_DRAFT;
        }

        // Specific event or seasonal prompt with strong fit
        if (in_array($opportunity->event_record_type, ['specific_event', 'seasonal_prompt'], true)) {
            if ($fitResult['business_fit'] === self::FIT_STRONG || $fitResult['business_fit'] === self::FIT_POSSIBLE) {
                return self::OWNER_READY_TO_DRAFT;
            }
        }

        return self::OWNER_CHOOSE_EVENT_FIRST;
    }

    private function getIndustry(?Tenant $tenant): ?IndustryOnboardingSetting
    {
        if ($tenant === null) {
            return null;
        }

        return IndustryOnboardingSetting::query()->where('tenant_id', $tenant->id)->first();
    }
}
