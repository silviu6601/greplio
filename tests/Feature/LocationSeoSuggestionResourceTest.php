<?php

namespace Tests\Feature;

use App\Filament\Dashboard\Resources\LocationGrowthPlans\LocationGrowthPlanResource;
use App\Filament\Dashboard\Resources\Locations\Tables\LocationsTable;
use App\Filament\Dashboard\Resources\LocationSeoEventOpportunities\LocationSeoEventOpportunityResource;
use App\Filament\Dashboard\Resources\LocationSeoSuggestions\LocationSeoSuggestionResource;
use App\Filament\Dashboard\Resources\LocationSeoSuggestions\Widgets\LocationSeoActionQueueSummary;
use App\Models\LocationSeoSuggestion;
use App\Models\LocationSeoSuggestionEvent;
use App\Services\Greplio\LocationSeoSuggestionService;
use ReflectionClass;

class LocationSeoSuggestionResourceTest extends FeatureTest
{
    public function test_location_seo_suggestions_resource_exposes_action_queue_columns_filters_and_safe_copy_blocks(): void
    {
        $source = file_get_contents((new ReflectionClass(LocationSeoSuggestionResource::class))->getFileName());
        $details = file_get_contents(resource_path('views/filament/dashboard/location-seo-suggestions/details.blade.php'));

        foreach (['location_id', 'suggestion_type', 'priority', 'status', 'generated_at', 'suggested_post_text', 'suggested_post_short_text', 'suggested_article_text', 'suggested_photo_brief', 'source_event_title', 'provider_source', 'active_only', 'needs_verification', 'Rule-based fallback'] as $needle) {
            $this->assertStringContainsString($needle, $source);
        }

        foreach (['View Details', 'Copy Google post', 'Copy short version', 'Copy article/blog version', 'Copy photo brief', 'Copy article outline', 'Mark Planned', 'Mark Completed', 'Dismiss', 'Reopen', 'Regenerate', 'Open Location', 'Export CSV', 'Delete/archive'] as $needle) {
            $this->assertStringContainsString($needle, $source);
        }

        $this->assertStringContainsString('Recommended action', $source);
        $this->assertStringContainsString('Why it matters', $source);
        $this->assertStringContainsString('Next step', $source);
        $this->assertStringContainsString('filament.dashboard.review-reportability.copy-block', $source);
        $this->assertStringContainsString('Action Plan', $details);
        $this->assertStringContainsString('Recommended action', $details);
        $this->assertStringContainsString('Why it matters', $details);
        $this->assertStringContainsString('Google Business Profile post', $details);
        $this->assertStringContainsString('Short version', $details);
        $this->assertStringContainsString('Article / blog version', $details);
        $this->assertStringContainsString('Photo brief', $details);
        $this->assertStringContainsString('SEO support', $details);
        $this->assertStringContainsString('Evidence', $details);
        $this->assertStringContainsString('Verification checklist', $details);
        $this->assertStringContainsString('Greplio provides draft marketing content only. Confirm accuracy before publishing. Greplio does not post to Google automatically.', $details);
        $this->assertStringNotContainsString('raw_payload', $details);
        $this->assertStringNotContainsString('profile_image_url', $details);
        $this->assertStringNotContainsString('profile_url', $details);
        $this->assertStringNotContainsString('prompt', strtolower($details));
        $this->assertStringNotContainsString('api_key', strtolower($details));
    }

    public function test_accepted_status_is_not_shown_as_normal_filter_option(): void
    {
        $source = file_get_contents((new ReflectionClass(LocationSeoSuggestionResource::class))->getFileName());

        $this->assertStringNotContainsString("'accepted' => 'Accepted'", $source);
        $this->assertStringContainsString("'suggested'", $source);
        $this->assertStringContainsString("'dismissed'", $source);
        $this->assertStringContainsString("'planned'", $source);
        $this->assertStringContainsString("'completed'", $source);
    }

    public function test_reopen_action_exists_and_visible_for_dismissed_planned_completed(): void
    {
        $source = file_get_contents((new ReflectionClass(LocationSeoSuggestionResource::class))->getFileName());

        $this->assertStringContainsString('reopen', $source);
        $this->assertStringContainsString('Reopen', $source);
        $this->assertStringContainsString("'dismissed', 'planned', 'completed'", $source);
    }

    public function test_copy_actions_create_audit_events_but_do_not_change_status(): void
    {
        $suggestion = LocationSeoSuggestion::factory()->create([
            'status' => 'suggested',
            'suggested_post_text' => 'Test post text for copying.',
        ]);
        $user = $this->createUser($suggestion->tenant);

        $eventBefore = LocationSeoSuggestionEvent::query()->count();
        $previousStatus = $suggestion->status;

        app(LocationSeoSuggestionService::class)->recordCopyEvent($suggestion, 'copied_post_text', $user);

        $this->assertSame($eventBefore + 1, LocationSeoSuggestionEvent::query()->count());
        $this->assertSame($previousStatus, $suggestion->refresh()->status);

        $event = LocationSeoSuggestionEvent::query()->latest()->first();
        $this->assertSame('copied_post_text', $event->event_type);
        $this->assertSame($user->id, $event->user_id);
    }

    public function test_reopen_action_creates_audit_event_and_sets_status_to_suggested(): void
    {
        $suggestion = LocationSeoSuggestion::factory()->create(['status' => 'dismissed']);
        $this->assertSame('dismissed', $suggestion->status);
        $user = $this->createUser($suggestion->tenant);

        $eventsBefore = $suggestion->events()->count();

        app(LocationSeoSuggestionService::class)->updateStatus($suggestion, 'suggested', $user);

        $this->assertSame('suggested', $suggestion->refresh()->status);
        $this->assertSame($eventsBefore + 1, $suggestion->events()->count());

        $event = $suggestion->events()->latest()->first();
        $this->assertSame('suggested', $event->to_status);
    }

    public function test_summary_widget_exists_and_has_expected_view(): void
    {
        $widgetSource = file_get_contents((new ReflectionClass(LocationSeoActionQueueSummary::class))->getFileName());
        $widgetView = file_get_contents(resource_path('views/filament/dashboard/location-seo-suggestions/widgets/action-queue-summary.blade.php'));

        $this->assertStringContainsString('LocationSeoActionQueueSummary', $widgetSource);
        $this->assertStringContainsString('action-queue-summary', $widgetSource);
        $this->assertStringContainsString('Critical fixes', $widgetView);
        $this->assertStringContainsString('Ready to publish', $widgetView);
        $this->assertStringContainsString('Needs verification', $widgetView);
        $this->assertStringContainsString('Completed', $widgetView);
    }

    public function test_list_page_registers_summary_widget(): void
    {
        $listPage = file_get_contents(app_path('Filament/Dashboard/Resources/LocationSeoSuggestions/Pages/ListLocationSeoSuggestions.php'));

        $this->assertStringContainsString('LocationSeoActionQueueSummary', $listPage);
        $this->assertStringContainsString('getHeaderWidgets', $listPage);
    }

    public function test_detail_modal_hides_empty_content_sections(): void
    {
        $suggestion = LocationSeoSuggestion::factory()->create([
            'suggested_post_text' => 'Test post.',
            'suggested_post_short_text' => null,
            'suggested_article_text' => null,
            'suggested_photo_brief' => null,
            'suggested_keywords' => null,
            'suggested_hashtags' => null,
            'suggested_local_keywords' => null,
            'suggested_cta' => null,
            'suggested_alt_text' => null,
            'seo_score' => null,
            'seo_notes' => null,
            'compliance_warnings' => null,
            'evidence' => null,
        ]);

        $details = view('filament.dashboard.location-seo-suggestions.details', [
            'record' => $suggestion,
            'postTextId' => 'test-post-1',
            'shortTextId' => 'test-short-1',
            'articleTextId' => 'test-article-1',
            'photoBriefId' => 'test-photo-1',
            'articleOutlineId' => 'test-outline-1',
            'recommendedAction' => 'Publish a fresh Google post',
            'whyItMatters' => 'Regular posts improve local visibility.',
            'nextStep' => 'Copy post, publish manually, mark completed.',
        ])->render();

        $this->assertStringContainsString('Google Business Profile post', $details);
        $this->assertStringNotContainsString('Short version', $details);
        $this->assertStringNotContainsString('Article / blog version', $details);
        $this->assertStringNotContainsString('Photo brief', $details);
        $this->assertStringNotContainsString('SEO support', $details);
    }

    public function test_opportunities_growth_plan_location_and_overview_integrations_are_registered(): void
    {
        $opportunities = file_get_contents((new ReflectionClass(LocationSeoEventOpportunityResource::class))->getFileName());
        $growthPlans = file_get_contents((new ReflectionClass(LocationGrowthPlanResource::class))->getFileName());
        $locations = file_get_contents((new ReflectionClass(LocationsTable::class))->getFileName());
        $overview = file_get_contents(resource_path('views/filament/dashboard/pages/overview.blade.php'));

        $this->assertStringContainsString('Location SEO Opportunities', $opportunities);
        $this->assertStringContainsString('Local event and seasonal opportunities appear after Greplio has a connected location to watch.', $opportunities);
        $this->assertStringContainsString('generateSuggestionFromEvent', $opportunities);
        $this->assertStringContainsString('openSourceUrl', $opportunities);
        $this->assertStringContainsString('Planned services', $growthPlans);
        $this->assertStringContainsString('planned_offers', $growthPlans);
        $this->assertStringContainsString('Only add real approved offers/events. Greplio will not invent discounts.', $growthPlans);
        $this->assertStringContainsString('No growth plan yet. Add planned services, products, offers, or events so AI can create more accurate post ideas.', $growthPlans);
        $growthPlanList = file_get_contents(app_path('Filament/Dashboard/Resources/LocationGrowthPlans/Pages/ListLocationGrowthPlans.php'));
        $this->assertStringContainsString('Create default plan for all active locations', $growthPlanList);
        $this->assertStringContainsString('Create Growth Plan', $growthPlanList);
        $this->assertStringContainsString('SEO Suggestions', $locations);
        $this->assertStringContainsString('Profile Completeness', $locations);
        $this->assertStringContainsString('Open SEO suggestions', $overview);
        $this->assertStringContainsString('Upcoming SEO opportunities', $overview);
        $this->assertStringContainsString('High priority SEO suggestions', $overview);
    }
}
