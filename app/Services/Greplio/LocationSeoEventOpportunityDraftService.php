<?php

namespace App\Services\Greplio;

use App\Models\BrandVoiceSetting;
use App\Models\IndustryOnboardingSetting;
use App\Models\LocationSeoEventOpportunity;
use App\Models\LocationSeoSuggestion;
use Illuminate\Support\Str;

class LocationSeoEventOpportunityDraftService
{
    public function __construct(
        private LocationSeoSuggestionService $suggestionService,
    ) {}

    /**
     * Generate an internal Brand Voice draft for a single event opportunity.
     *
     * @return array{draft: ?LocationSeoSuggestion, skipped: bool, reason: ?string}
     */
    public function generateDraft(LocationSeoEventOpportunity $opportunity, array $options = []): array
    {
        // Skip not_suitable, outdated, duplicate non-canonical
        if (! $opportunity->is_duplicate_canonical) {
            return ['draft' => null, 'skipped' => true, 'reason' => 'Duplicate non-canonical row'];
        }

        if (in_array($opportunity->owner_action_v2, ['skip', 'historical'], true)) {
            return ['draft' => null, 'skipped' => true, 'reason' => "owner_action_v2={$opportunity->owner_action_v2}"];
        }

        if ($opportunity->actionability === 'outdated') {
            return ['draft' => null, 'skipped' => true, 'reason' => 'Outdated event'];
        }

        // Check if draft already exists
        $existingDraft = $opportunity->suggestions->first();
        if ($existingDraft !== null && ! ($options['overwrite_safe'] ?? false)) {
            $userHandled = in_array($existingDraft->status, ['completed', 'planned'], true);
            if ($userHandled) {
                return ['draft' => null, 'skipped' => true, 'reason' => 'User-handled draft exists (completed/planned)'];
            }

            // Existing draft — only overwrite if content is empty/missing
            $hasContent = filled($existingDraft->suggested_post_text);
            if ($hasContent && ! ($options['force'] ?? false)) {
                return ['draft' => null, 'skipped' => true, 'reason' => 'Draft already exists with content'];
            }
        }

        // Build Brand Voice context
        $location = $opportunity->location;
        if ($location === null) {
            return ['draft' => null, 'skipped' => true, 'reason' => 'No associated location'];
        }

        $tenant = $location->tenant;
        $brandVoice = $tenant?->brandVoiceSetting;
        $industry = IndustryOnboardingSetting::query()->where('tenant_id', $location->tenant_id)->first();
        $businessType = $industry?->industry ?? 'other';

        // Generate draft based on event_record_type
        $recordType = $opportunity->event_record_type;
        $isSourcePage = $recordType === 'event_source_page';
        $isSpecific = in_array($recordType, ['specific_event', 'seasonal_prompt'], true);

        $postText = $this->buildPostText($opportunity, $businessType, $brandVoice, $isSourcePage);
        $postShort = $this->buildShortText($opportunity, $businessType, $isSourcePage);
        $cta = $this->buildCta($businessType, $isSourcePage);
        $photoBrief = $this->buildPhotoBrief($opportunity, $businessType);
        $title = $this->buildTitle($opportunity, $businessType, $isSourcePage);

        $qualityFlags = [];
        $needsSourceCheck = false;
        $verifyBeforePublishing = true;

        if ($isSourcePage) {
            $qualityFlags = ['generated_from_source_page', 'needs_source_check', 'verify_event_details_before_publishing'];
            $needsSourceCheck = true;
        }

        $status = $isSourcePage ? 'needs_verification' : 'suggested';

        $metadata = [
            'disclaimer' => LocationSeoSuggestionService::DISCLAIMER,
            'generation_trigger' => 'bulk_event_draft',
            'generated_from_event_opportunity_id' => $opportunity->id,
            'source_event_record_type' => $opportunity->event_record_type,
            'source_owner_action' => $opportunity->owner_action_v2,
            'source_business_fit' => $opportunity->business_fit,
            'brand_voice_business_type' => $businessType,
            'brand_voice_tone' => $brandVoice?->tone,
            'needs_source_check' => $needsSourceCheck,
            'verify_before_publishing' => $verifyBeforePublishing,
        ];

        if ($existingDraft !== null && ($options['overwrite_safe'] ?? false)) {
            $draft = $existingDraft;
        } else {
            $draft = new LocationSeoSuggestion;
        }

        $draft->forceFill([
            'tenant_id' => $opportunity->tenant_id,
            'location_id' => $opportunity->location_id,
            'location_seo_event_opportunity_id' => $opportunity->id,
            'suggestion_type' => $isSourcePage ? 'local_event_content' : ($recordType === 'seasonal_prompt' ? 'seasonal_content' : 'google_post'),
            'priority' => 'medium',
            'status' => $status,
            'title' => $title,
            'summary' => $postShort,
            'suggested_post_text' => $postText,
            'suggested_post_short_text' => $postShort,
            'suggested_cta' => $cta,
            'suggested_photo_brief' => $photoBrief,
            'source_event_title' => $opportunity->title,
            'source_event_date' => $opportunity->event_date?->toDateString(),
            'source_domain' => $opportunity->source_domain,
            'compliance_warnings' => $isSourcePage ? ['Source-page draft — verify event details before publishing.'] : ['Verify event details and business fit before publishing.'],
            'ai_provider' => 'rule_based_event_draft',
            'generated_at' => now(),
            'metadata' => $metadata,
            'content_quality_flags' => $qualityFlags,
        ])->save();

        $opportunity->update(['status' => 'suggested']);

        return ['draft' => $draft->refresh(), 'skipped' => false, 'reason' => null];
    }

    private function buildPostText(LocationSeoEventOpportunity $opportunity, string $businessType, ?BrandVoiceSetting $brandVoice, bool $isSourcePage): string
    {
        $locationName = $opportunity->location?->name ?? 'our location';
        $city = $opportunity->city ?? 'the area';
        $eventTitle = $opportunity->title;
        $eventDate = $opportunity->event_date;
        $dateStr = $eventDate ? $eventDate->format('F j, Y') : null;

        if ($isSourcePage) {
            $lines = [
                "Planning a night out around local events in {$city}?",
                '',
                "Stop by {$locationName} before or after your plans for a relaxed drink and good company. We are keeping an eye on what is happening nearby so you can make the most of your evening.",
                '',
                'Check our current hours before visiting.',
                '',
                '— Greplio internal draft only. Verify the source/event details before publishing.',
            ];

            return implode("\n", $lines);
        }

        // Specific event or seasonal prompt
        if ($dateStr) {
            $lines = [
                "{$eventTitle} is coming up on {$dateStr} in {$city}.",
                '',
                "Make it a full evening — stop by {$locationName} before or after for drinks, a casual bite, and good company. We are a short walk from the action and open late.",
                '',
                'Check our hours and plan your visit.',
            ];
        } else {
            $lines = [
                "Looking ahead to {$eventTitle} in {$city}.",
                '',
                "Whether you are heading out or staying local, {$locationName} is a great spot to start or end your night. Drop by for a drink and see what is on.",
                '',
                'Check our current hours before visiting.',
            ];
        }

        return implode("\n", $lines);
    }

    private function buildShortText(LocationSeoEventOpportunity $opportunity, string $businessType, bool $isSourcePage): string
    {
        $locationName = $opportunity->location?->name ?? 'our location';
        $city = $opportunity->city ?? 'the area';

        if ($isSourcePage) {
            return "Planning a night out in {$city}? Stop by {$locationName} for a drink before or after local events. Check our hours before visiting.";
        }

        $eventTitle = Str::limit($opportunity->title, 60);

        return "{$eventTitle} — start or end your night at {$locationName} in {$city}. Check hours and plan your visit.";
    }

    private function buildCta(string $businessType, bool $isSourcePage): string
    {
        return 'Check our hours and plan your visit';
    }

    private function buildPhotoBrief(LocationSeoEventOpportunity $opportunity, string $businessType): string
    {
        $city = $opportunity->city ?? 'the area';

        return "Exterior or interior shot of the bar/pub in {$city}, warm evening lighting, welcoming atmosphere. No event logos or copyrighted material.";
    }

    private function buildTitle(LocationSeoEventOpportunity $opportunity, string $businessType, bool $isSourcePage): string
    {
        $locationName = $opportunity->location?->name ?? 'our location';

        if ($isSourcePage) {
            return "Night out in {$opportunity->city} — stop by {$locationName}";
        }

        $eventTitle = Str::limit($opportunity->title, 50);

        return "{$eventTitle} — visit {$locationName} before or after";
    }
}
