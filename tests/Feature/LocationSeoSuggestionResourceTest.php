<?php

namespace Tests\Feature;

use App\Filament\Dashboard\Resources\LocationGrowthPlans\LocationGrowthPlanResource;
use App\Filament\Dashboard\Resources\Locations\Tables\LocationsTable;
use App\Filament\Dashboard\Resources\LocationSeoEventOpportunities\LocationSeoEventOpportunityResource;
use App\Filament\Dashboard\Resources\LocationSeoSuggestions\LocationSeoSuggestionResource;
use ReflectionClass;

class LocationSeoSuggestionResourceTest extends FeatureTest
{
    public function test_location_seo_suggestions_resource_exposes_filters_actions_details_and_safe_copy_blocks(): void
    {
        $source = file_get_contents((new ReflectionClass(LocationSeoSuggestionResource::class))->getFileName());
        $details = file_get_contents(resource_path('views/filament/dashboard/location-seo-suggestions/details.blade.php'));

        foreach (['location_id', 'suggestion_type', 'priority', 'status', 'generated_at', 'suggested_post_title', 'suggested_post_text', 'suggested_post_short_text', 'suggested_article_text', 'suggested_photo_brief', 'event_based_only', 'seasonal_only', 'source_event_title', 'ai_provider'] as $needle) {
            $this->assertStringContainsString($needle, $source);
        }

        foreach (['View Details', 'Copy Post Text', 'Copy Short Version', 'Copy Article / Blog Version', 'Copy Photo Brief', 'Copy Article Outline', 'Mark Planned', 'Mark Completed', 'Dismiss', 'Regenerate', 'Open Location', 'Export CSV', 'Delete/archive'] as $needle) {
            $this->assertStringContainsString($needle, $source);
        }

        $this->assertStringContainsString('filament.dashboard.review-reportability.copy-block', $source);
        $this->assertStringContainsString('Recommendation Summary', $details);
        $this->assertStringContainsString('Ready-to-Copy Post', $details);
        $this->assertStringContainsString('Google Business Profile Post', $details);
        $this->assertStringContainsString('Short Version', $details);
        $this->assertStringContainsString('Article / Blog Version', $details);
        $this->assertStringContainsString('Photo Brief', $details);
        $this->assertStringContainsString('SEO Elements', $details);
        $this->assertStringContainsString('Why This Works', $details);
        $this->assertStringContainsString('Manual Steps', $details);
        $this->assertStringContainsString('Greplio provides draft marketing content only. Confirm accuracy before publishing. Greplio does not post to Google automatically.', $details);
        $this->assertStringNotContainsString('raw_payload', $details);
        $this->assertStringNotContainsString('profile_image_url', $details);
        $this->assertStringNotContainsString('profile_url', $details);
        $this->assertStringNotContainsString('prompt', strtolower($details));
        $this->assertStringNotContainsString('api_key', strtolower($details));
    }

    public function test_opportunities_growth_plan_location_and_overview_integrations_are_registered(): void
    {
        $opportunities = file_get_contents((new ReflectionClass(LocationSeoEventOpportunityResource::class))->getFileName());
        $growthPlans = file_get_contents((new ReflectionClass(LocationGrowthPlanResource::class))->getFileName());
        $locations = file_get_contents((new ReflectionClass(LocationsTable::class))->getFileName());
        $overview = file_get_contents(resource_path('views/filament/dashboard/pages/overview.blade.php'));

        $this->assertStringContainsString('Location SEO Opportunities', $opportunities);
        $this->assertStringContainsString('generateSuggestionFromEvent', $opportunities);
        $this->assertStringContainsString('openSourceUrl', $opportunities);
        $this->assertStringContainsString('Planned services', $growthPlans);
        $this->assertStringContainsString('planned_offers', $growthPlans);
        $this->assertStringContainsString('SEO Suggestions', $locations);
        $this->assertStringContainsString('Profile Completeness', $locations);
        $this->assertStringContainsString('Open SEO suggestions', $overview);
        $this->assertStringContainsString('Upcoming SEO opportunities', $overview);
        $this->assertStringContainsString('High priority SEO suggestions', $overview);
    }
}
