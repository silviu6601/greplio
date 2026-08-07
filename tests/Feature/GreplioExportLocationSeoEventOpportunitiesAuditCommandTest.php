<?php

namespace Tests\Feature;

use App\Models\Location;
use App\Models\LocationSeoEventOpportunity;
use App\Models\LocationSeoSuggestion;
use App\Models\Tenant;
use App\Services\Greplio\LocationSeoEventOpportunityQualityService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
use ZipArchive;

class GreplioExportLocationSeoEventOpportunitiesAuditCommandTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private Location $location;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::factory()->create();
        $this->location = Location::factory()->create([
            'tenant_id' => $this->tenant->id,
            'city' => 'Test City',
            'state' => 'TS',
            'country' => 'US',
        ]);
    }

    public function test_command_creates_zip_under_exports(): void
    {
        LocationSeoEventOpportunity::factory()->create([
            'tenant_id' => $this->tenant->id,
            'location_id' => $this->location->id,
            'source_type' => 'local_event_search',
            'title' => 'Test Event',
            'source_url' => 'https://example.com/event',
            'source_domain' => 'example.com',
            'relevance_score' => 70,
            'confidence_score' => 45,
            'status' => 'discovered',
        ]);

        $this->artisan('greplio:export-location-seo-event-opportunities-audit', [
            '--tenant' => $this->tenant->id,
        ])->assertSuccessful();

        $files = glob(storage_path('app/greplio/exports/location-seo-event-opportunities-audit-*.zip'));
        $this->assertNotEmpty($files, 'ZIP file should be created');

        $zip = new ZipArchive;
        $zip->open($files[0]);
        $this->assertNotFalse($zip->getFromName('event-opportunities.csv'), 'CSV should exist');
        $this->assertNotFalse($zip->getFromName('event-opportunities.json'), 'JSON should exist');
        $this->assertNotFalse($zip->getFromName('quality-flags.csv'), 'Quality flags should exist');
        $this->assertNotFalse($zip->getFromName('README.md'), 'README should exist');
        $zip->close();
    }

    public function test_csv_includes_core_columns(): void
    {
        LocationSeoEventOpportunity::factory()->create([
            'tenant_id' => $this->tenant->id,
            'location_id' => $this->location->id,
            'source_type' => 'seasonal_calendar',
            'title' => 'Seasonal Event',
            'relevance_score' => 65,
            'confidence_score' => 90,
            'status' => 'discovered',
        ]);

        $this->artisan('greplio:export-location-seo-event-opportunities-audit', [
            '--tenant' => $this->tenant->id,
        ])->assertSuccessful();

        $files = glob(storage_path('app/greplio/exports/location-seo-event-opportunities-audit-*.zip'));
        $zip = new ZipArchive;
        $zip->open($files[0]);
        $csv = $zip->getFromName('event-opportunities.csv');
        $zip->close();

        $this->assertStringContainsString('id,tenant_id,location_id,location_name', $csv);
        $this->assertStringContainsString('Seasonal Event', $csv);
    }

    public function test_quality_flags_detect_missing_dates(): void
    {
        LocationSeoEventOpportunity::factory()->create([
            'tenant_id' => $this->tenant->id,
            'location_id' => $this->location->id,
            'source_type' => 'local_event_search',
            'title' => 'No Date Event',
            'source_url' => 'https://example.com/no-date',
            'source_domain' => 'example.com',
            'event_date' => null,
            'confidence_score' => 45,
            'status' => 'discovered',
        ]);

        $this->artisan('greplio:export-location-seo-event-opportunities-audit', [
            '--tenant' => $this->tenant->id,
        ])->assertSuccessful();

        $files = glob(storage_path('app/greplio/exports/location-seo-event-opportunities-audit-*.zip'));
        $zip = new ZipArchive;
        $zip->open($files[0]);
        $flagsCsv = $zip->getFromName('quality-flags.csv');
        $zip->close();

        $this->assertStringContainsString('missing_event_date', $flagsCsv);
        $this->assertStringContainsString('No Date Event', $flagsCsv);
        // missing_event_date should be 'yes'
        $this->assertMatchesRegularExpression('/No Date Event.*,yes,/', $flagsCsv);
    }

    public function test_quality_flags_detect_broad_directories(): void
    {
        LocationSeoEventOpportunity::factory()->create([
            'tenant_id' => $this->tenant->id,
            'location_id' => $this->location->id,
            'source_type' => 'local_event_search',
            'title' => 'Events Calendar NYC',
            'source_url' => 'https://example.com/events-calendar',
            'source_domain' => 'example.com',
            'confidence_score' => 45,
            'status' => 'discovered',
        ]);

        $this->artisan('greplio:export-location-seo-event-opportunities-audit', [
            '--tenant' => $this->tenant->id,
        ])->assertSuccessful();

        $files = glob(storage_path('app/greplio/exports/location-seo-event-opportunities-audit-*.zip'));
        $zip = new ZipArchive;
        $zip->open($files[0]);
        $flagsCsv = $zip->getFromName('quality-flags.csv');
        $zip->close();

        $this->assertStringContainsString('Events Calendar NYC', $flagsCsv);
        $this->assertMatchesRegularExpression('/Events Calendar NYC.*,yes,/', $flagsCsv);
    }

    public function test_duplicates_are_detected(): void
    {
        $data = [
            'tenant_id' => $this->tenant->id,
            'location_id' => $this->location->id,
            'source_type' => 'local_event_search',
            'title' => 'Same Event Title',
            'source_url' => 'https://example.com/event',
            'source_domain' => 'example.com',
            'confidence_score' => 45,
            'status' => 'discovered',
        ];

        LocationSeoEventOpportunity::factory()->create($data);
        LocationSeoEventOpportunity::factory()->create($data);

        $this->artisan('greplio:export-location-seo-event-opportunities-audit', [
            '--tenant' => $this->tenant->id,
        ])->assertSuccessful();

        $files = glob(storage_path('app/greplio/exports/location-seo-event-opportunities-audit-*.zip'));
        $zip = new ZipArchive;
        $zip->open($files[0]);
        $summary = $zip->getFromName('quality-summary.md');
        $zip->close();

        $this->assertStringContainsString('Duplicate', $summary);
    }

    public function test_generated_suggestion_links_are_exported(): void
    {
        $opportunity = LocationSeoEventOpportunity::factory()->create([
            'tenant_id' => $this->tenant->id,
            'location_id' => $this->location->id,
            'source_type' => 'seasonal_calendar',
            'title' => 'Event with Suggestion',
            'status' => 'suggested',
        ]);

        LocationSeoSuggestion::factory()->create([
            'tenant_id' => $this->tenant->id,
            'location_id' => $this->location->id,
            'location_seo_event_opportunity_id' => $opportunity->id,
            'suggestion_type' => 'google_post',
            'title' => 'Generated Post',
            'status' => 'suggested',
        ]);

        $this->artisan('greplio:export-location-seo-event-opportunities-audit', [
            '--tenant' => $this->tenant->id,
        ])->assertSuccessful();

        $files = glob(storage_path('app/greplio/exports/location-seo-event-opportunities-audit-*.zip'));
        $zip = new ZipArchive;
        $zip->open($files[0]);
        $linksCsv = $zip->getFromName('generated-suggestions-links.csv');
        $zip->close();

        $this->assertStringContainsString('Event with Suggestion', $linksCsv);
        $this->assertStringContainsString('Generated Post', $linksCsv);
    }

    public function test_tenant_scoping_works(): void
    {
        $otherTenant = Tenant::factory()->create();
        $otherLocation = Location::factory()->create([
            'tenant_id' => $otherTenant->id,
        ]);

        LocationSeoEventOpportunity::factory()->create([
            'tenant_id' => $this->tenant->id,
            'location_id' => $this->location->id,
            'title' => 'My Event',
        ]);

        LocationSeoEventOpportunity::factory()->create([
            'tenant_id' => $otherTenant->id,
            'location_id' => $otherLocation->id,
            'title' => 'Other Event',
        ]);

        $this->artisan('greplio:export-location-seo-event-opportunities-audit', [
            '--tenant' => $this->tenant->id,
        ])->assertSuccessful();

        $files = glob(storage_path('app/greplio/exports/location-seo-event-opportunities-audit-*.zip'));
        $zip = new ZipArchive;
        $zip->open($files[0]);
        $csv = $zip->getFromName('event-opportunities.csv');
        $zip->close();

        $this->assertStringContainsString('My Event', $csv);
        $this->assertStringNotContainsString('Other Event', $csv);
    }

    public function test_json_redacts_secrets(): void
    {
        LocationSeoEventOpportunity::factory()->create([
            'tenant_id' => $this->tenant->id,
            'location_id' => $this->location->id,
            'title' => 'Test',
        ]);

        $this->artisan('greplio:export-location-seo-event-opportunities-audit', [
            '--tenant' => $this->tenant->id,
        ])->assertSuccessful();

        $files = glob(storage_path('app/greplio/exports/location-seo-event-opportunities-audit-*.zip'));
        $zip = new ZipArchive;
        $zip->open($files[0]);
        $json = $zip->getFromName('event-opportunities.json');
        $zip->close();

        $this->assertStringNotContainsString('password', strtolower($json));
        $this->assertStringNotContainsString('api_key', strtolower($json));
        $this->assertStringNotContainsString('secret', strtolower($json));
    }

    public function test_csv_includes_quality_and_actionability_columns(): void
    {
        LocationSeoEventOpportunity::factory()->create([
            'tenant_id' => $this->tenant->id,
            'location_id' => $this->location->id,
            'source_type' => 'local_event_search',
            'title' => 'Events Calendar 2026',
            'source_url' => 'https://example.com/events',
            'source_domain' => 'example.com',
            'event_date' => null,
            'confidence_score' => 45,
            'relevance_score' => 70,
            'status' => 'discovered',
        ]);

        $qualityService = app(LocationSeoEventOpportunityQualityService::class);
        $opportunity = LocationSeoEventOpportunity::first();
        $qualityService->classifyAndSave($opportunity);

        $this->artisan('greplio:export-location-seo-event-opportunities-audit', [
            '--tenant' => $this->tenant->id,
        ])->assertSuccessful();

        $files = glob(storage_path('app/greplio/exports/location-seo-event-opportunities-audit-*.zip'));
        $zip = new ZipArchive;
        $zip->open($files[0]);

        $csv = $zip->getFromName('event-opportunities.csv');
        $this->assertStringContainsString('opportunity_kind', $csv);
        $this->assertStringContainsString('actionability', $csv);
        $this->assertStringContainsString('quality_score', $csv);
        $this->assertStringContainsString('verification_required', $csv);
        $this->assertStringContainsString('generate_action_allowed', $csv);
        $this->assertStringContainsString('event_source_page', $csv);

        $zip->close();
    }

    public function test_quality_summary_uses_classifier_as_source_of_truth(): void
    {
        LocationSeoEventOpportunity::factory()->create([
            'tenant_id' => $this->tenant->id,
            'location_id' => $this->location->id,
            'source_type' => 'local_event_search',
            'title' => 'Events Calendar 2026',
            'source_url' => 'https://example.com/events',
            'source_domain' => 'example.com',
            'event_date' => null,
            'confidence_score' => 45,
            'status' => 'discovered',
        ]);

        $this->artisan('greplio:export-location-seo-event-opportunities-audit', [
            '--tenant' => $this->tenant->id,
        ])->assertSuccessful();

        $files = glob(storage_path('app/greplio/exports/location-seo-event-opportunities-audit-*.zip'));
        $zip = new ZipArchive;
        $zip->open($files[0]);

        $md = $zip->getFromName('quality-summary.md');
        $this->assertStringContainsString('Classification source: LocationSeoEventOpportunityQualityService', $md);
        $this->assertStringContainsString('Ready to generate:', $md);
        $this->assertStringContainsString('Needs verification:', $md);
        $this->assertStringContainsString('Source page only:', $md);
        $this->assertStringContainsString('Opportunity Kind Distribution', $md);
        $this->assertStringContainsString('Actionability Distribution', $md);
        $this->assertStringContainsString('Generated Suggestions by Source Event Actionability', $md);

        $zip->close();
    }

    public function test_validation_report_uses_classifier(): void
    {
        LocationSeoEventOpportunity::factory()->create([
            'tenant_id' => $this->tenant->id,
            'location_id' => $this->location->id,
            'source_type' => 'seasonal_calendar',
            'title' => 'Summer Event',
            'event_date' => now()->addDays(30),
            'confidence_score' => 90,
            'status' => 'discovered',
        ]);

        $this->artisan('greplio:export-location-seo-event-opportunities-audit', [
            '--tenant' => $this->tenant->id,
        ])->assertSuccessful();

        $files = glob(storage_path('app/greplio/exports/location-seo-event-opportunities-audit-*.zip'));
        $zip = new ZipArchive;
        $zip->open($files[0]);

        $md = $zip->getFromName('validation-report.md');
        $this->assertStringContainsString('Classification source: LocationSeoEventOpportunityQualityService', $md);
        $this->assertStringContainsString('generateFromEventOpportunity used: yes', $md);
        $this->assertStringContainsString('generateForLocation called by event action: no', $md);
        $this->assertStringContainsString('Google write check: PASS', $md);

        $zip->close();
    }

    protected function tearDown(): void
    {
        // Clean up generated exports
        $files = glob(storage_path('app/greplio/exports/location-seo-event-opportunities-audit-*.zip'));
        foreach ($files as $file) {
            @unlink($file);
        }

        parent::tearDown();
    }
}
