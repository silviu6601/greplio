<?php

namespace Tests\Feature;

use App\Filament\Dashboard\Resources\LocationGrowthPlans\LocationGrowthPlanResource;
use App\Filament\Dashboard\Resources\Locations\Tables\LocationsTable;
use App\Filament\Dashboard\Resources\LocationSeoEventOpportunities\LocationSeoEventOpportunityResource;
use App\Filament\Dashboard\Resources\LocationSeoSuggestions\LocationSeoSuggestionResource;
use App\Models\Location;
use App\Models\LocationSeoSuggestion;
use App\Services\Greplio\LocationSeoSuggestionAuditExportService;
use ReflectionClass;

class LocationSeoSuggestionResourceTest extends FeatureTest
{
    public function test_default_sort_is_generated_at_desc(): void
    {
        $source = file_get_contents((new ReflectionClass(LocationSeoSuggestionResource::class))->getFileName());

        $this->assertStringContainsString("orderBy('generated_at', 'desc')", $source);
        $this->assertStringNotContainsString('case priority', $source);
    }

    public function test_recommended_action_labels_are_humanized_and_use_google_business_profile_capitalization(): void
    {
        $source = file_get_contents((new ReflectionClass(LocationSeoSuggestionResource::class))->getFileName());

        $this->assertStringContainsString('Google Business Profile', $source);
        $this->assertStringContainsString('Add website to Google Business Profile', $source);
        $this->assertStringContainsString('Add phone number to Google Business Profile', $source);
        $this->assertStringContainsString('Add business hours to Google Business Profile', $source);
        $this->assertStringContainsString('Add business description to Google Business Profile', $source);
        $this->assertStringContainsString('Add business categories to Google Business Profile', $source);
    }

    public function test_no_lowercase_google_business_profile_in_resource(): void
    {
        $source = file_get_contents((new ReflectionClass(LocationSeoSuggestionResource::class))->getFileName());

        $this->assertStringNotContainsString('google business profile', $source);
        $this->assertStringNotContainsString('google Business profile', $source);
        $this->assertStringNotContainsString('Complete Missing Profile Field', $source);
    }

    public function test_profile_optimization_row_actions_do_not_expose_copy_as_primary(): void
    {
        $source = file_get_contents((new ReflectionClass(LocationSeoSuggestionResource::class))->getFileName());

        $this->assertStringContainsString("suggestion_type !== 'profile_optimization'", $source);
    }

    public function test_detail_modal_shows_card_layout_with_manual_update_guidance(): void
    {
        $details = file_get_contents(resource_path('views/filament/dashboard/location-seo-suggestions/details.blade.php'));

        $this->assertStringContainsString('What to do', $details);
        $this->assertStringContainsString('Why it matters', $details);
        $this->assertStringContainsString('Publishing checklist', $details);
        $this->assertStringContainsString('Manual update required', $details);
        $this->assertStringNotContainsString('Recommendation Summary', $details);
        $this->assertStringNotContainsString('Manual Steps', $details);
    }

    public function test_accepted_status_is_not_shown(): void
    {
        $source = file_get_contents((new ReflectionClass(LocationSeoSuggestionResource::class))->getFileName());

        $this->assertStringNotContainsString("'accepted' => 'Accepted'", $source);
    }

    public function test_export_audit_command_exists(): void
    {
        $source = file_get_contents(app_path('Console/Commands/GreplioExportLocationSeoSuggestionsAuditCommand.php'));

        $this->assertStringContainsString('greplio:export-location-seo-suggestions-audit', $source);
        $this->assertStringContainsString('LocationSeoSuggestionAuditExportService', $source);
        $this->assertStringContainsString('--tenant', $source);
        $this->assertStringContainsString('--active-only', $source);
    }

    public function test_export_service_creates_zip_with_required_files(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id, 'name' => 'Test Location']);
        $suggestion = LocationSeoSuggestion::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'suggestion_type' => 'google_post',
            'priority' => 'high',
            'status' => 'suggested',
            'ai_provider' => 'openai_location_seo_v1',
            'title' => 'Test suggestion',
            'summary' => 'Test summary.',
            'suggested_post_text' => 'Test post text.',
            'suggested_post_short_text' => 'Test short.',
            'suggested_photo_brief' => 'Test photo brief.',
            'reason' => 'Test reason.',
            'generated_at' => now(),
        ]);

        $outputDir = storage_path('app/greplio/exports');
        if (! is_dir($outputDir)) {
            mkdir($outputDir, 0755, true);
        }

        $service = app(LocationSeoSuggestionAuditExportService::class);
        $path = $service->export(collect([$suggestion]), $tenant->id, $outputDir, ['active_only' => true]);

        $this->assertFileExists($path);

        $zip = new \ZipArchive;
        $this->assertTrue($zip->open($path) === true);

        $files = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $files[] = $zip->getNameIndex($i);
        }

        foreach (['suggestions.csv', 'suggestions.json', 'provider-summary.csv', 'quality-flags.csv', 'quality-summary.md', 'README.md'] as $required) {
            $this->assertContains($required, $files, "ZIP missing: {$required}");
        }

        $this->assertTrue(collect($files)->contains(fn ($f) => str_starts_with($f, 'sample-details/')), 'ZIP missing sample-details/');

        $csvContents = $zip->getFromName('suggestions.csv');
        $this->assertStringContainsString('ai_provider', $csvContents);
        $this->assertStringContainsString('openai_location_seo_v1', $csvContents);

        $jsonContents = $zip->getFromName('suggestions.json');
        $this->assertStringNotContainsString('sk-', $jsonContents);
        $this->assertStringNotContainsString('api_key', strtolower($jsonContents));
        $this->assertStringNotContainsString('raw_payload', $jsonContents);

        $zip->close();
    }

    public function test_export_command_rejects_missing_tenant(): void
    {
        $this->artisan('greplio:export-location-seo-suggestions-audit')
            ->expectsOutputToContain('Provide a valid --tenant id')
            ->assertExitCode(1);
    }

    public function test_summary_widget_cards_have_full_labels(): void
    {
        $widgetView = file_get_contents(resource_path('views/filament/dashboard/location-seo-suggestions/widgets/action-queue-summary.blade.php'));

        $this->assertStringContainsString('Critical fixes', $widgetView);
        $this->assertStringContainsString('Drafts ready', $widgetView);
        $this->assertStringContainsString('Verify first', $widgetView);
        $this->assertStringContainsString('Completed', $widgetView);
        $this->assertStringNotContainsString('truncate', $widgetView);
    }

    public function test_list_page_has_export_header_action(): void
    {
        $listPage = file_get_contents(app_path('Filament/Dashboard/Resources/LocationSeoSuggestions/Pages/ListLocationSeoSuggestions.php'));

        $this->assertStringContainsString('Export Quality Audit ZIP', $listPage);
        $this->assertStringContainsString('LocationSeoSuggestionAuditExportService', $listPage);
    }

    public function test_opportunities_growth_plan_location_and_overview_integrations_are_registered(): void
    {
        $opportunities = file_get_contents((new ReflectionClass(LocationSeoEventOpportunityResource::class))->getFileName());
        $growthPlans = file_get_contents((new ReflectionClass(LocationGrowthPlanResource::class))->getFileName());
        $locations = file_get_contents((new ReflectionClass(LocationsTable::class))->getFileName());
        $overview = file_get_contents(resource_path('views/filament/dashboard/pages/overview.blade.php'));

        $this->assertStringContainsString('Location SEO Opportunities', $opportunities);
        $this->assertStringContainsString('Local event and seasonal opportunities appear after Greplio has a connected location to watch.', $opportunities);
        $this->assertStringContainsString('Planned services', $growthPlans);
        $this->assertStringContainsString('SEO Suggestions', $locations);
        $this->assertStringContainsString('High priority SEO suggestions', $overview);
    }
}
