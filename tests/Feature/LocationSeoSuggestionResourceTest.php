<?php

namespace Tests\Feature;

use App\Filament\Dashboard\Resources\LocationGrowthPlans\LocationGrowthPlanResource;
use App\Filament\Dashboard\Resources\Locations\Tables\LocationsTable;
use App\Filament\Dashboard\Resources\LocationSeoEventOpportunities\LocationSeoEventOpportunityResource;
use App\Filament\Dashboard\Resources\LocationSeoSuggestions\LocationSeoSuggestionResource;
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

        foreach (['location_id', 'suggestion_type', 'priority', 'status', 'generated_at', 'suggested_post_text', 'suggested_post_short_text', 'suggested_article_text', 'suggested_photo_brief', 'provider_source', 'active_only', 'needs_verification', 'best_next_actions', 'Rule-based fallback'] as $needle) {
            $this->assertStringContainsString($needle, $source);
        }

        foreach (['View action plan', 'Copy Google post', 'Copy short version', 'Copy photo brief', 'Copy article outline', 'Mark Planned', 'Mark Completed', 'Dismiss', 'Reopen', 'Regenerate', 'Open Location', 'Export CSV', 'Delete/archive'] as $needle) {
            $this->assertStringContainsString($needle, $source);
        }

        $this->assertStringContainsString('Recommended action', $source);
        $this->assertStringContainsString('Next step', $source);
        $this->assertStringContainsString('Why it matters', $source);
        $this->assertStringContainsString('Google Business Profile', $source);
        $this->assertStringContainsString('filament.dashboard.review-reportability.copy-block', $source);
        $this->assertStringContainsString('What to do', $details);
        $this->assertStringContainsString('Why it matters', $details);
        $this->assertStringContainsString('Google Business Profile post', $details);
        $this->assertStringContainsString('Publishing checklist', $details);
        $this->assertStringContainsString('Greplio provides draft marketing content only. Confirm accuracy before publishing. Greplio does not post to Google automatically.', $details);
        $this->assertStringNotContainsString('raw_payload', $details);
        $this->assertStringNotContainsString('profile_image_url', $details);
        $this->assertStringNotContainsString('profile_url', $details);
        $this->assertStringNotContainsString('prompt', strtolower($details));
        $this->assertStringNotContainsString('api_key', strtolower($details));
    }

    public function test_recommended_action_labels_are_humanized_and_use_google_business_profile_capitalization(): void
    {
        $source = file_get_contents((new ReflectionClass(LocationSeoSuggestionResource::class))->getFileName());

        $this->assertStringNotContainsString('Complete missing profile:', $source);
        $this->assertStringContainsString('Google Business Profile', $source);
        $this->assertStringContainsString('Add website to Google Business Profile', $source);
        $this->assertStringContainsString('Add phone number to Google Business Profile', $source);
        $this->assertStringContainsString('Add business hours to Google Business Profile', $source);
    }

    public function test_profile_optimization_row_actions_do_not_expose_copy_as_primary(): void
    {
        $source = file_get_contents((new ReflectionClass(LocationSeoSuggestionResource::class))->getFileName());

        $this->assertStringContainsString("suggestion_type !== 'profile_optimization'", $source);
    }

    public function test_detail_modal_shows_card_layout_not_data_table(): void
    {
        $details = file_get_contents(resource_path('views/filament/dashboard/location-seo-suggestions/details.blade.php'));

        $this->assertStringContainsString('What to do', $details);
        $this->assertStringContainsString('Why it matters', $details);
        $this->assertStringContainsString('Verify before publishing', $details);
        $this->assertStringContainsString('Publishing checklist', $details);
        $this->assertStringNotContainsString('Recommendation Summary', $details);
        $this->assertStringNotContainsString('Manual Steps', $details);
    }

    public function test_accepted_status_is_not_shown_as_normal_filter_option(): void
    {
        $source = file_get_contents((new ReflectionClass(LocationSeoSuggestionResource::class))->getFileName());

        $this->assertStringNotContainsString("'accepted' => 'Accepted'", $source);
    }

    public function test_reopen_action_exists_and_visible_for_dismissed_planned_completed(): void
    {
        $source = file_get_contents((new ReflectionClass(LocationSeoSuggestionResource::class))->getFileName());

        $this->assertStringContainsString('reopen', $source);
        $this->assertStringContainsString('Reopen', $source);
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

    public function test_summary_widget_cards_have_full_labels_not_truncated(): void
    {
        $widgetView = file_get_contents(resource_path('views/filament/dashboard/location-seo-suggestions/widgets/action-queue-summary.blade.php'));

        $this->assertStringContainsString('Critical fixes', $widgetView);
        $this->assertStringContainsString('Drafts ready', $widgetView);
        $this->assertStringContainsString('Verify first', $widgetView);
        $this->assertStringContainsString('Completed', $widgetView);
        $this->assertStringNotContainsString('truncate', $widgetView);
    }

    public function test_list_page_registers_summary_widget(): void
    {
        $listPage = file_get_contents(app_path('Filament/Dashboard/Resources/LocationSeoSuggestions/Pages/ListLocationSeoSuggestions.php'));

        $this->assertStringContainsString('LocationSeoActionQueueSummary', $listPage);
        $this->assertStringContainsString('getHeaderWidgets', $listPage);
    }

    public function test_detail_modal_profile_optimization_shows_manual_update_guidance(): void
    {
        $suggestion = LocationSeoSuggestion::factory()->create([
            'suggestion_type' => 'profile_optimization',
            'title' => 'Complete missing profile field: website',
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
            'recommendedAction' => 'Add website to Google Business Profile',
            'whyItMatters' => 'Incomplete profiles rank lower in local search.',
            'nextStep' => 'Confirm the field value and update manually in Google.',
        ])->render();

        $this->assertStringContainsString('Manual update required', $details);
        $this->assertStringContainsString('Optional follow-up post', $details);
        $this->assertStringContainsString('Update this field directly in Google Business Profile', $details);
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
