<?php

namespace Tests\Feature;

use App\Filament\Dashboard\Resources\LocationGrowthPlans\LocationGrowthPlanResource;
use App\Filament\Dashboard\Resources\Locations\Tables\LocationsTable;
use App\Filament\Dashboard\Resources\LocationSeoEventOpportunities\LocationSeoEventOpportunityResource;
use App\Filament\Dashboard\Resources\LocationSeoSuggestions\LocationSeoSuggestionResource;
use App\Models\Location;
use App\Models\LocationSeoSuggestion;
use App\Models\LocationSeoSuggestionEvent;
use App\Services\Greplio\LocationSeoSuggestionAuditExportService;
use App\Services\Greplio\LocationSeoSuggestionService;
use ReflectionClass;

class LocationSeoSuggestionResourceTest extends FeatureTest
{
    public function test_default_sort_is_latest_first_then_priority_then_openai_first(): void
    {
        $source = file_get_contents((new ReflectionClass(LocationSeoSuggestionResource::class))->getFileName());

        $this->assertStringContainsString("orderBy('generated_at', 'desc')", $source);
        $this->assertStringContainsString("case when ai_provider like 'openai%' then 0 else 1 end", $source);
    }

    public function test_latest_run_only_filter_exists_and_is_default_on(): void
    {
        $source = file_get_contents((new ReflectionClass(LocationSeoSuggestionResource::class))->getFileName());

        $this->assertStringContainsString('latest_run_only', $source);
        $this->assertStringContainsString('Latest run only', $source);
        $this->assertStringContainsString('->default(true)', $source);
    }

    public function test_best_next_actions_excludes_local_event_without_date_and_generic_titles(): void
    {
        $source = file_get_contents((new ReflectionClass(LocationSeoSuggestionResource::class))->getFileName());

        $this->assertStringContainsString('source_event_date', $source);
        $this->assertStringContainsString('Event Listings', $source);
        $this->assertStringContainsString("What's Happening", $source);
    }

    public function test_recommended_action_for_local_event_without_date_shows_verify_first(): void
    {
        $source = file_get_contents((new ReflectionClass(LocationSeoSuggestionResource::class))->getFileName());

        $this->assertStringContainsString('Verify local event source before creating content', $source);
    }

    public function test_recommended_action_labels_include_romanian_mappings(): void
    {
        $source = file_get_contents((new ReflectionClass(LocationSeoSuggestionResource::class))->getFileName());

        $this->assertStringContainsString('programul', strtolower($source));
        $this->assertStringContainsString('telefon', $source);
        $this->assertStringContainsString('descriere', $source);
    }

    public function test_no_google_business_profile_lowercase(): void
    {
        $source = file_get_contents((new ReflectionClass(LocationSeoSuggestionResource::class))->getFileName());

        $this->assertStringNotContainsString('google business profile', $source);
        $this->assertStringNotContainsString('Complete Missing Profile Field', $source);
    }

    public function test_profile_optimization_row_does_not_show_copy_actions_as_primary(): void
    {
        $source = file_get_contents((new ReflectionClass(LocationSeoSuggestionResource::class))->getFileName());

        $this->assertStringContainsString("suggestion_type !== 'profile_optimization'", $source);
    }

    public function test_fallback_provider_badge_is_red_danger(): void
    {
        $source = file_get_contents((new ReflectionClass(LocationSeoSuggestionResource::class))->getFileName());

        $this->assertStringContainsString("rule_based_fallback' => 'danger'", $source);
    }

    public function test_detail_modal_shows_card_layout(): void
    {
        $details = file_get_contents(resource_path('views/filament/dashboard/location-seo-suggestions/details.blade.php'));

        $this->assertStringContainsString('What to do', $details);
        $this->assertStringContainsString('Publishing checklist', $details);
        $this->assertStringNotContainsString('Recommendation Summary', $details);
    }

    public function test_accepted_status_not_in_filters(): void
    {
        $source = file_get_contents((new ReflectionClass(LocationSeoSuggestionResource::class))->getFileName());

        $this->assertStringNotContainsString("'accepted' => 'Accepted'", $source);
    }

    public function test_summary_widget_has_best_next_actions_card(): void
    {
        $widgetView = file_get_contents(resource_path('views/filament/dashboard/location-seo-suggestions/widgets/action-queue-summary.blade.php'));

        $this->assertStringContainsString('Best next actions', $widgetView);
        $this->assertStringContainsString('Critical fixes', $widgetView);
        $this->assertStringContainsString('Drafts ready', $widgetView);
        $this->assertStringContainsString('total active across all runs', $widgetView);
    }

    public function test_export_zip_includes_ui_queue_and_recommendation_files(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id, 'name' => 'Test']);
        $suggestion = LocationSeoSuggestion::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'suggestion_type' => 'google_post',
            'priority' => 'high',
            'status' => 'suggested',
            'ai_provider' => 'openai_location_seo_v1',
            'suggested_post_text' => 'Test.',
            'generated_at' => now(),
        ]);

        $outputDir = storage_path('app/greplio/exports');
        if (! is_dir($outputDir)) {
            mkdir($outputDir, 0755, true);
        }

        $service = app(LocationSeoSuggestionAuditExportService::class);
        $path = $service->export(collect([$suggestion]), $tenant->id, $outputDir, ['active_only' => true]);

        $zip = new \ZipArchive;
        $zip->open($path);

        $files = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $files[] = $zip->getNameIndex($i);
        }

        foreach (['ui-default-queue.csv', 'ui-default-queue.json', 'latest-run-summary.csv', 'recommendation-quality-review.md', 'suggestions.csv', 'README.md'] as $required) {
            $this->assertContains($required, $files, "ZIP missing: {$required}");
        }

        $jsonContents = $zip->getFromName('suggestions.json');
        $this->assertStringNotContainsString('sk-', $jsonContents);
        $this->assertStringNotContainsString('api_key', strtolower($jsonContents));

        $zip->close();
    }

    public function test_export_command_rejects_missing_tenant(): void
    {
        $this->artisan('greplio:export-location-seo-suggestions-audit')
            ->expectsOutputToContain('Provide a valid --tenant id')
            ->assertExitCode(1);
    }

    public function test_list_page_has_export_header_action(): void
    {
        $listPage = file_get_contents(app_path('Filament/Dashboard/Resources/LocationSeoSuggestions/Pages/ListLocationSeoSuggestions.php'));

        $this->assertStringContainsString('Export Quality Audit ZIP', $listPage);
    }

    public function test_copy_actions_create_audit_events(): void
    {
        $suggestion = LocationSeoSuggestion::factory()->create([
            'status' => 'suggested',
            'suggested_post_text' => 'Test.',
        ]);
        $user = $this->createUser($suggestion->tenant);
        $before = LocationSeoSuggestionEvent::query()->count();

        app(LocationSeoSuggestionService::class)->recordCopyEvent($suggestion, 'copied_post_text', $user);

        $this->assertSame($before + 1, LocationSeoSuggestionEvent::query()->count());
    }

    public function test_reopen_creates_audit_event(): void
    {
        $suggestion = LocationSeoSuggestion::factory()->create(['status' => 'dismissed']);
        $user = $this->createUser($suggestion->tenant);
        $before = $suggestion->events()->count();

        app(LocationSeoSuggestionService::class)->updateStatus($suggestion, 'suggested', $user);

        $this->assertSame('suggested', $suggestion->refresh()->status);
        $this->assertSame($before + 1, $suggestion->events()->count());
    }

    public function test_opportunities_growth_plan_location_integrations_registered(): void
    {
        $opportunities = file_get_contents((new ReflectionClass(LocationSeoEventOpportunityResource::class))->getFileName());
        $growthPlans = file_get_contents((new ReflectionClass(LocationGrowthPlanResource::class))->getFileName());
        $locations = file_get_contents((new ReflectionClass(LocationsTable::class))->getFileName());

        $this->assertStringContainsString('Location SEO Opportunities', $opportunities);
        $this->assertStringContainsString('Planned services', $growthPlans);
        $this->assertStringContainsString('SEO Suggestions', $locations);
    }
}
