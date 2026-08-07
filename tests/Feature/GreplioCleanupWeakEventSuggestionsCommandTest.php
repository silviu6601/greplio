<?php

namespace Tests\Feature;

use App\Models\Location;
use App\Models\LocationSeoEventOpportunity;
use App\Models\LocationSeoSuggestion;
use App\Models\Tenant;
use App\Services\Greplio\LocationSeoEventOpportunityQualityService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class GreplioCleanupWeakEventSuggestionsCommandTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private Location $location;

    private LocationSeoEventOpportunityQualityService $qualityService;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tenant = Tenant::factory()->create();
        $this->location = Location::factory()->create([
            'tenant_id' => $this->tenant->id,
            'city' => 'Test City',
            'state' => 'TS',
        ]);
        $this->qualityService = app(LocationSeoEventOpportunityQualityService::class);
    }

    public function test_flags_suggestions_from_source_page_only_events(): void
    {
        $opportunity = LocationSeoEventOpportunity::factory()->create([
            'tenant_id' => $this->tenant->id,
            'location_id' => $this->location->id,
            'source_type' => 'local_event_search',
            'title' => 'Events Calendar NYC',
            'source_url' => 'https://example.com/events',
            'source_domain' => 'example.com',
            'event_date' => null,
            'confidence_score' => 45,
            'status' => 'discovered',
        ]);

        $suggestion = LocationSeoSuggestion::factory()->create([
            'tenant_id' => $this->tenant->id,
            'location_id' => $this->location->id,
            'location_seo_event_opportunity_id' => $opportunity->id,
            'suggestion_type' => 'google_post',
            'title' => 'Test Suggestion',
            'status' => 'suggested',
        ]);

        $this->artisan('greplio:cleanup-weak-event-suggestions', [
            '--tenant' => $this->tenant->id,
        ])->assertSuccessful();

        $suggestion->refresh();
        $this->assertContains('generated_from_weak_event_opportunity', $suggestion->content_quality_flags ?? []);
        $this->assertEquals('needs_verification', $suggestion->status);
    }

    public function test_flags_suggestions_from_outdated_events(): void
    {
        $opportunity = LocationSeoEventOpportunity::factory()->create([
            'tenant_id' => $this->tenant->id,
            'location_id' => $this->location->id,
            'source_type' => 'local_event_search',
            'title' => 'Past Concert',
            'source_url' => 'https://example.com/concert',
            'source_domain' => 'example.com',
            'event_date' => '2025-03-15',
            'confidence_score' => 75,
            'status' => 'discovered',
        ]);

        $suggestion = LocationSeoSuggestion::factory()->create([
            'tenant_id' => $this->tenant->id,
            'location_id' => $this->location->id,
            'location_seo_event_opportunity_id' => $opportunity->id,
            'suggestion_type' => 'google_post',
            'title' => 'Outdated Suggestion',
            'status' => 'suggested',
        ]);

        $this->artisan('greplio:cleanup-weak-event-suggestions', [
            '--tenant' => $this->tenant->id,
        ])->assertSuccessful();

        $suggestion->refresh();
        $this->assertContains('generated_from_weak_event_opportunity', $suggestion->content_quality_flags ?? []);
    }

    public function test_does_not_destructively_change_completed_suggestions(): void
    {
        $opportunity = LocationSeoEventOpportunity::factory()->create([
            'tenant_id' => $this->tenant->id,
            'location_id' => $this->location->id,
            'source_type' => 'local_event_search',
            'title' => 'Events Calendar',
            'source_url' => 'https://example.com/events',
            'source_domain' => 'example.com',
            'event_date' => null,
            'confidence_score' => 45,
            'status' => 'discovered',
        ]);

        $suggestion = LocationSeoSuggestion::factory()->create([
            'tenant_id' => $this->tenant->id,
            'location_id' => $this->location->id,
            'location_seo_event_opportunity_id' => $opportunity->id,
            'suggestion_type' => 'google_post',
            'title' => 'Completed Suggestion',
            'status' => 'completed',
        ]);

        $this->artisan('greplio:cleanup-weak-event-suggestions', [
            '--tenant' => $this->tenant->id,
        ])->assertSuccessful();

        $suggestion->refresh();
        // Should still be flagged
        $this->assertContains('generated_from_weak_event_opportunity', $suggestion->content_quality_flags ?? []);
        // Status should NOT change from completed
        $this->assertEquals('completed', $suggestion->status);
    }

    public function test_does_not_destructively_change_planned_suggestions(): void
    {
        $opportunity = LocationSeoEventOpportunity::factory()->create([
            'tenant_id' => $this->tenant->id,
            'location_id' => $this->location->id,
            'source_type' => 'local_event_search',
            'title' => 'Events Calendar',
            'source_url' => 'https://example.com/events',
            'source_domain' => 'example.com',
            'event_date' => null,
            'confidence_score' => 45,
            'status' => 'discovered',
        ]);

        $suggestion = LocationSeoSuggestion::factory()->create([
            'tenant_id' => $this->tenant->id,
            'location_id' => $this->location->id,
            'location_seo_event_opportunity_id' => $opportunity->id,
            'suggestion_type' => 'google_post',
            'title' => 'Planned Suggestion',
            'status' => 'planned',
        ]);

        $this->artisan('greplio:cleanup-weak-event-suggestions', [
            '--tenant' => $this->tenant->id,
        ])->assertSuccessful();

        $suggestion->refresh();
        $this->assertContains('generated_from_weak_event_opportunity', $suggestion->content_quality_flags ?? []);
        $this->assertEquals('planned', $suggestion->status);
    }

    public function test_skips_suggestions_from_ready_events(): void
    {
        $opportunity = LocationSeoEventOpportunity::factory()->create([
            'tenant_id' => $this->tenant->id,
            'location_id' => $this->location->id,
            'source_type' => 'local_event_search',
            'title' => 'Austin Food Festival',
            'source_url' => 'https://example.com/festival',
            'source_domain' => 'example.com',
            'event_date' => now()->addDays(14),
            'confidence_score' => 75,
            'relevance_score' => 90,
            'status' => 'discovered',
        ]);

        $suggestion = LocationSeoSuggestion::factory()->create([
            'tenant_id' => $this->tenant->id,
            'location_id' => $this->location->id,
            'location_seo_event_opportunity_id' => $opportunity->id,
            'suggestion_type' => 'google_post',
            'title' => 'Good Suggestion',
            'status' => 'suggested',
        ]);

        $this->artisan('greplio:cleanup-weak-event-suggestions', [
            '--tenant' => $this->tenant->id,
        ])->assertSuccessful();

        $suggestion->refresh();
        // Should NOT have the weak event flag
        $this->assertNotContains('generated_from_weak_event_opportunity', $suggestion->content_quality_flags ?? []);
        $this->assertEquals('suggested', $suggestion->status);
    }

    public function test_dry_run_does_not_modify_data(): void
    {
        $opportunity = LocationSeoEventOpportunity::factory()->create([
            'tenant_id' => $this->tenant->id,
            'location_id' => $this->location->id,
            'source_type' => 'local_event_search',
            'title' => 'Events Calendar',
            'source_url' => 'https://example.com/events',
            'source_domain' => 'example.com',
            'event_date' => null,
            'confidence_score' => 45,
            'status' => 'discovered',
        ]);

        $suggestion = LocationSeoSuggestion::factory()->create([
            'tenant_id' => $this->tenant->id,
            'location_id' => $this->location->id,
            'location_seo_event_opportunity_id' => $opportunity->id,
            'suggestion_type' => 'google_post',
            'title' => 'Test Suggestion',
            'status' => 'suggested',
        ]);

        $this->artisan('greplio:cleanup-weak-event-suggestions', [
            '--tenant' => $this->tenant->id,
            '--dry-run' => true,
        ])->assertSuccessful();

        $suggestion->refresh();
        $this->assertEmpty($suggestion->content_quality_flags ?? []);
        $this->assertEquals('suggested', $suggestion->status);
    }

    public function test_adds_metadata_to_flagged_suggestions(): void
    {
        $opportunity = LocationSeoEventOpportunity::factory()->create([
            'tenant_id' => $this->tenant->id,
            'location_id' => $this->location->id,
            'source_type' => 'local_event_search',
            'title' => 'Events Calendar',
            'source_url' => 'https://example.com/events',
            'source_domain' => 'example.com',
            'event_date' => null,
            'confidence_score' => 45,
            'status' => 'discovered',
        ]);

        $suggestion = LocationSeoSuggestion::factory()->create([
            'tenant_id' => $this->tenant->id,
            'location_id' => $this->location->id,
            'location_seo_event_opportunity_id' => $opportunity->id,
            'suggestion_type' => 'google_post',
            'title' => 'Test Suggestion',
            'status' => 'suggested',
        ]);

        $this->artisan('greplio:cleanup-weak-event-suggestions', [
            '--tenant' => $this->tenant->id,
        ])->assertSuccessful();

        $suggestion->refresh();
        $this->assertEquals('source_page_only', $suggestion->metadata['source_event_actionability'] ?? null);
        $this->assertEquals('event_source_page', $suggestion->metadata['source_event_opportunity_kind'] ?? null);
        $this->assertIsInt($suggestion->metadata['source_event_quality_score'] ?? null);
    }
}
