<?php

namespace Tests\Feature;

use App\Models\Location;
use App\Models\LocationSeoEventOpportunity;
use App\Models\Tenant;
use App\Services\Greplio\LocationSeoEventOpportunityQualityService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LocationSeoEventOpportunityQualityTest extends TestCase
{
    use RefreshDatabase;

    private LocationSeoEventOpportunityQualityService $qualityService;

    protected function setUp(): void
    {
        parent::setUp();
        $this->qualityService = app(LocationSeoEventOpportunityQualityService::class);
    }

    private function makeOpportunity(array $overrides = []): LocationSeoEventOpportunity
    {
        return new LocationSeoEventOpportunity(array_merge([
            'tenant_id' => 1,
            'location_id' => 1,
            'source_type' => 'local_event_search',
            'title' => 'Test Event',
            'summary' => 'A test event',
            'source_url' => 'https://example.com/event',
            'source_domain' => 'example.com',
            'relevance_score' => 70,
            'confidence_score' => 75,
            'event_date' => now()->addDays(14),
            'status' => 'discovered',
        ], $overrides));
    }

    public function test_broad_directory_title_is_classified_as_event_source_page(): void
    {
        $opportunity = $this->makeOpportunity([
            'title' => 'Events Calendar 2026',
            'event_date' => null,
            'confidence_score' => 45,
        ]);

        $result = $this->qualityService->classify($opportunity);

        $this->assertSame(LocationSeoEventOpportunityQualityService::KIND_EVENT_SOURCE_PAGE, $result['opportunity_kind']);
        $this->assertContains('broad_directory_or_calendar_page', $result['quality_flags']);
        $this->assertSame(LocationSeoEventOpportunityQualityService::ACTIONABILITY_SOURCE_PAGE_ONLY, $result['actionability']);
        $this->assertTrue($result['verification_required']);
    }

    public function test_missing_event_date_on_local_event_search_requires_verification(): void
    {
        $opportunity = $this->makeOpportunity([
            'title' => 'Austin Food Festival',
            'event_date' => null,
            'confidence_score' => 45,
        ]);

        $result = $this->qualityService->classify($opportunity);

        $this->assertContains('missing_event_date', $result['quality_flags']);
        $this->assertSame(LocationSeoEventOpportunityQualityService::ACTIONABILITY_SOURCE_PAGE_ONLY, $result['actionability']);
    }

    public function test_seasonal_calendar_current_or_future_is_actionable(): void
    {
        $opportunity = $this->makeOpportunity([
            'source_type' => 'seasonal_calendar',
            'title' => 'Back to School August',
            'event_date' => now()->addDays(30),
            'source_url' => null,
            'source_domain' => null,
            'confidence_score' => 90,
            'relevance_score' => 65,
        ]);

        $result = $this->qualityService->classify($opportunity);

        $this->assertSame(LocationSeoEventOpportunityQualityService::KIND_SEASONAL_PROMPT, $result['opportunity_kind']);
        $this->assertSame(LocationSeoEventOpportunityQualityService::ACTIONABILITY_READY, $result['actionability']);
        $this->assertFalse($result['verification_required']);
    }

    public function test_outdated_year_is_flagged_outdated(): void
    {
        $opportunity = $this->makeOpportunity([
            'title' => 'Past Conference',
            'event_date' => '2025-03-15',
            'confidence_score' => 75,
        ]);

        $result = $this->qualityService->classify($opportunity);

        $this->assertContains('outdated_year', $result['quality_flags']);
        $this->assertSame(LocationSeoEventOpportunityQualityService::ACTIONABILITY_OUTDATED, $result['actionability']);
    }

    public function test_confidence_45_is_flagged_low_static_default(): void
    {
        $opportunity = $this->makeOpportunity([
            'title' => 'Some Event',
            'event_date' => null,
            'confidence_score' => 45,
        ]);

        $result = $this->qualityService->classify($opportunity);

        $this->assertContains('low_confidence', $result['quality_flags']);
        $this->assertContains('confidence_static_default', $result['quality_flags']);
    }

    public function test_generate_action_is_blocked_for_source_page_only(): void
    {
        $opportunity = $this->makeOpportunity([
            'title' => 'Things to Do in Austin',
            'event_date' => null,
            'confidence_score' => 45,
        ]);

        $allowed = $this->qualityService->generateActionAllowed($opportunity);
        $reason = $this->qualityService->generateActionBlockedReason($opportunity);

        $this->assertFalse($allowed);
        $this->assertNotNull($reason);
        $this->assertStringContainsString('directory or source page', $reason);
    }

    public function test_generate_action_is_allowed_for_specific_dated_event(): void
    {
        $opportunity = $this->makeOpportunity([
            'title' => 'Austin Food & Wine Festival',
            'event_date' => now()->addDays(14),
            'confidence_score' => 75,
            'relevance_score' => 90,
        ]);

        $allowed = $this->qualityService->generateActionAllowed($opportunity);
        $reason = $this->qualityService->generateActionBlockedReason($opportunity);

        $this->assertTrue($allowed);
        $this->assertNull($reason);
    }

    public function test_attraction_things_to_do_classified_correctly(): void
    {
        $opportunity = $this->makeOpportunity([
            'title' => 'THE 15 BEST Things to Do in NYC',
            'event_date' => null,
            'confidence_score' => 45,
        ]);

        $result = $this->qualityService->classify($opportunity);

        $this->assertSame(LocationSeoEventOpportunityQualityService::KIND_EVENT_SOURCE_PAGE, $result['opportunity_kind']);
        $this->assertSame(LocationSeoEventOpportunityQualityService::ACTIONABILITY_SOURCE_PAGE_ONLY, $result['actionability']);
    }

    public function test_social_page_domain_classified_as_social_page(): void
    {
        $opportunity = $this->makeOpportunity([
            'title' => 'Austin Events Group',
            'source_domain' => 'facebook.com',
            'event_date' => null,
            'confidence_score' => 45,
        ]);

        $result = $this->qualityService->classify($opportunity);

        $this->assertSame(LocationSeoEventOpportunityQualityService::KIND_SOCIAL_PAGE, $result['opportunity_kind']);
        $this->assertContains('social_media_source', $result['quality_flags']);
        $this->assertFalse($this->qualityService->generateActionAllowed($opportunity));
    }

    public function test_specific_event_keyword_in_title_is_recognized(): void
    {
        $opportunity = $this->makeOpportunity([
            'title' => 'Austin Jazz Festival Weekend Pass',
            'event_date' => now()->addDays(14),
            'confidence_score' => 75,
        ]);

        $result = $this->qualityService->classify($opportunity);

        $this->assertSame(LocationSeoEventOpportunityQualityService::KIND_SPECIFIC_EVENT, $result['opportunity_kind']);
        $this->assertTrue($this->qualityService->generateActionAllowed($opportunity));
    }

    public function test_quality_score_ranges_from_0_to_100(): void
    {
        $high = $this->makeOpportunity([
            'title' => 'Austin Food & Wine Festival',
            'event_date' => now()->addDays(14),
            'confidence_score' => 90,
            'relevance_score' => 95,
        ]);
        $low = $this->makeOpportunity([
            'title' => 'Things to Do',
            'source_domain' => 'facebook.com',
            'event_date' => null,
            'confidence_score' => 45,
        ]);

        $highResult = $this->qualityService->classify($high);
        $lowResult = $this->qualityService->classify($low);

        $this->assertGreaterThanOrEqual(0, $highResult['quality_score']);
        $this->assertLessThanOrEqual(100, $highResult['quality_score']);
        $this->assertGreaterThan(70, $highResult['quality_score']);
        $this->assertLessThan(30, $lowResult['quality_score']);
    }

    public function test_classify_and_save_persists_to_model(): void
    {
        $tenant = Tenant::factory()->create();
        $location = Location::factory()->create(['tenant_id' => $tenant->id, 'city' => 'Austin', 'state' => 'TX']);
        $opportunity = LocationSeoEventOpportunity::create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'source_type' => 'local_event_search',
            'title' => 'Events Calendar',
            'source_url' => 'https://example.com/events',
            'source_domain' => 'example.com',
            'event_date' => null,
            'confidence_score' => 45,
            'relevance_score' => 70,
            'status' => 'discovered',
            'discovered_at' => now(),
        ]);

        $updated = $this->qualityService->classifyAndSave($opportunity);

        $this->assertEquals('event_source_page', $updated->opportunity_kind);
        $this->assertEquals('source_page_only', $updated->actionability);
        $this->assertGreaterThan(0, count($updated->quality_flags ?? []));
    }

    public function test_tenancy_scoping_works_in_quality_service(): void
    {
        $tenant1 = Tenant::factory()->create();
        $tenant2 = Tenant::factory()->create();
        $loc1 = Location::factory()->create(['tenant_id' => $tenant1->id]);
        $loc2 = Location::factory()->create(['tenant_id' => $tenant2->id]);

        $opp1 = LocationSeoEventOpportunity::create([
            'tenant_id' => $tenant1->id,
            'location_id' => $loc1->id,
            'source_type' => 'local_event_search',
            'title' => 'Events Calendar',
            'source_url' => 'https://example.com/events',
            'source_domain' => 'example.com',
            'event_date' => null,
            'confidence_score' => 45,
            'relevance_score' => 70,
            'status' => 'discovered',
            'discovered_at' => now(),
        ]);

        $opp2 = LocationSeoEventOpportunity::create([
            'tenant_id' => $tenant2->id,
            'location_id' => $loc2->id,
            'source_type' => 'seasonal_calendar',
            'title' => 'Summer Promo',
            'event_date' => now()->addDays(30),
            'confidence_score' => 90,
            'relevance_score' => 65,
            'status' => 'discovered',
            'discovered_at' => now(),
        ]);

        $result1 = $this->qualityService->classify($opp1);
        $result2 = $this->qualityService->classify($opp2);

        $this->assertEquals('source_page_only', $result1['actionability']);
        $this->assertEquals('ready_to_generate', $result2['actionability']);
        $this->assertEquals($tenant1->id, $opp1->tenant_id);
        $this->assertEquals($tenant2->id, $opp2->tenant_id);
    }

    public function test_biletin_style_ticketing_page_not_specific_event(): void
    {
        $opportunity = $this->makeOpportunity([
            'title' => 'Biletin.ro – Bilete la festivaluri, concerte și evenimente din ...',
            'source_domain' => 'biletin.ro',
            'event_date' => now()->addDays(14),
        ]);

        $result = $this->qualityService->classify($opportunity);

        $this->assertNotSame(LocationSeoEventOpportunityQualityService::KIND_SPECIFIC_EVENT, $result['opportunity_kind']);
        $this->assertSame('event_source_page', $this->qualityService->eventRecordType($result['opportunity_kind'], $opportunity));
    }

    public function test_i_love_ny_event_guide_not_specific_event(): void
    {
        $opportunity = $this->makeOpportunity([
            'title' => 'New York Events | Shows, Festivals, Sports, Art | I Love NY',
            'source_domain' => 'iloveny.com',
            'event_date' => now()->addDays(14),
        ]);

        $result = $this->qualityService->classify($opportunity);

        $this->assertNotSame(LocationSeoEventOpportunityQualityService::KIND_SPECIFIC_EVENT, $result['opportunity_kind']);
        $this->assertSame('event_source_page', $this->qualityService->eventRecordType($result['opportunity_kind'], $opportunity));
    }

    public function test_events_only_title_is_not_specific_event(): void
    {
        $opportunity = $this->makeOpportunity([
            'title' => 'Events',
            'event_date' => null,
            'confidence_score' => 45,
        ]);

        $result = $this->qualityService->classify($opportunity);

        $this->assertNotSame(LocationSeoEventOpportunityQualityService::KIND_SPECIFIC_EVENT, $result['opportunity_kind']);
    }

    public function test_source_page_with_date_not_promoted_to_specific_event(): void
    {
        $opportunity = $this->makeOpportunity([
            'title' => 'All Events in Iasi',
            'source_domain' => 'example.com',
            'event_date' => now()->addDays(14),
        ]);

        $result = $this->qualityService->classify($opportunity);

        $this->assertNotSame(LocationSeoEventOpportunityQualityService::KIND_SPECIFIC_EVENT, $result['opportunity_kind']);
    }
}
