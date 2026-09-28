<?php

namespace Tests\Feature\Filament\Dashboard\Resources\LocationSeoEventOpportunityResource;

use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Pages\LocalEventPostIdeasPage;
use App\Models\Location;
use App\Models\LocationSeoEventOpportunity;
use App\Models\LocationSeoSuggestion;
use App\Models\Tenant;
use App\Services\Greplio\LocationSeoEventDraftQueueService;
use Filament\Facades\Filament;
use Tests\Feature\FeatureTest;

class EventOpportunityQueueSummaryTest extends FeatureTest
{
    public function test_v2_page_renders_without_undefined_variable(): void
    {
        $tenant = Tenant::factory()->create();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_LOCATIONS,
        ]);

        LocationSeoEventOpportunity::factory()->count(3)->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'owner_action_v2' => 'source_draft_needs_verification',
            'is_duplicate_canonical' => true,
            'event_record_type' => 'event_source_page',
        ]);

        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);

        // Step 39 — the legacy event-opportunity queue redirects to the
        // canonical Local Event Post Ideas page; that page is what customers see.
        $url = LocalEventPostIdeasPage::getUrl([], true, 'dashboard', tenant: $tenant);
        $response = $this->get($url);

        $response->assertSuccessful();
        $response->assertStatus(200);

        $content = $response->getContent();
        $this->assertStringNotContainsString('Undefined variable', $content);
        $this->assertStringNotContainsString('ErrorException', $content);
    }

    public function test_v2_page_handles_empty_tenant(): void
    {
        $tenant = Tenant::factory()->create();
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_LOCATIONS,
        ]);

        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);

        $url = LocalEventPostIdeasPage::getUrl([], true, 'dashboard', tenant: $tenant);
        $response = $this->get($url);

        $response->assertSuccessful();
        $content = $response->getContent();
        $this->assertStringNotContainsString('Undefined variable', $content);
    }

    public function test_v2_page_does_not_contain_broken_variable_references(): void
    {
        $tenant = Tenant::factory()->create();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_LOCATIONS,
        ]);

        LocationSeoEventOpportunity::factory()->count(5)->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'owner_action_v2' => 'source_draft_needs_verification',
            'is_duplicate_canonical' => true,
            'event_record_type' => 'event_source_page',
        ]);

        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);

        $url = LocalEventPostIdeasPage::getUrl([], true, 'dashboard', tenant: $tenant);
        $response = $this->get($url);

        $response->assertSuccessful();
        $content = $response->getContent();

        $this->assertStringNotContainsString('$draftsNeedingSourceCheck', $content);
        $this->assertStringNotContainsString('$canGenerateDraft', $content);
        $this->assertStringNotContainsString('Undefined variable', $content);
    }

    public function test_v2_draft_queue_service_returns_needs_source_check_by_default(): void
    {
        $tenant = Tenant::factory()->create();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        // Create source_draft_needs_verification records with suggestions
        $opportunity = LocationSeoEventOpportunity::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'owner_action_v2' => 'source_draft_needs_verification',
            'is_duplicate_canonical' => true,
            'event_record_type' => 'event_source_page',
        ]);

        LocationSeoSuggestion::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'location_seo_event_opportunity_id' => $opportunity->id,
            'suggested_post_text' => 'Test draft text',
            'suggested_post_short_text' => 'Short draft',
            'status' => 'needs_verification',
        ]);

        $service = app(LocationSeoEventDraftQueueService::class);

        $defaultQueue = $service->getDefaultQueue($tenant->id);
        $this->assertNotEmpty($defaultQueue, 'Default queue should not be empty when needs_source_check drafts exist');

        $summary = $service->summary($tenant->id);
        $this->assertGreaterThan(0, $summary['needs_source_check']);
        $this->assertGreaterThan(0, $summary['default_visible']);
    }

    public function test_v2_draft_queue_service_empty_when_no_eligible_opportunities(): void
    {
        $tenant = Tenant::factory()->create();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        // Only hidden records
        LocationSeoEventOpportunity::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'owner_action_v2' => 'skip',
            'is_duplicate_canonical' => true,
            'event_record_type' => 'specific_event',
        ]);

        $service = app(LocationSeoEventDraftQueueService::class);

        $defaultQueue = $service->getDefaultQueue($tenant->id);
        $this->assertEmpty($defaultQueue, 'Default queue should be empty when only hidden rows exist');

        $summary = $service->summary($tenant->id);
        $this->assertEquals(0, $summary['draft_ready']);
        $this->assertEquals(0, $summary['needs_source_check']);
        $this->assertEquals(0, $summary['can_generate']);
        $this->assertEquals(0, $summary['default_visible']);
    }

    public function test_v2_to_draft_row_includes_brand_voice_and_source_check(): void
    {
        $tenant = Tenant::factory()->create();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        $opportunity = LocationSeoEventOpportunity::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'owner_action_v2' => 'source_draft_needs_verification',
            'is_duplicate_canonical' => true,
            'event_record_type' => 'event_source_page',
        ]);

        LocationSeoSuggestion::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'location_seo_event_opportunity_id' => $opportunity->id,
            'suggested_post_text' => 'Test draft text',
            'suggested_post_short_text' => 'Short draft',
            'status' => 'needs_verification',
            'metadata' => [
                'needs_source_check' => true,
                'verify_before_publishing' => true,
                'brand_voice_business_type' => 'bar_pub',
                'brand_voice_tone' => 'casual',
            ],
        ]);

        $service = app(LocationSeoEventDraftQueueService::class);
        $row = $service->toDraftRow($opportunity->fresh(['suggestions', 'location', 'tenant.brandVoiceSetting', 'tenant.industryOnboardingSetting']));

        $this->assertEquals('needs_source_check', $row['queue_bucket']);
        $this->assertTrue($row['needs_source_check']);
        $this->assertTrue($row['verify_before_publishing']);
        $this->assertNotNull($row['what_to_verify']);
        $this->assertNotNull($row['recommended_next_action']);
        $this->assertNotNull($row['suggested_post_excerpt']);
    }

    public function test_v2_source_page_draft_has_warning(): void
    {
        $tenant = Tenant::factory()->create();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        $opportunity = LocationSeoEventOpportunity::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'owner_action_v2' => 'source_draft_needs_verification',
            'is_duplicate_canonical' => true,
            'event_record_type' => 'event_source_page',
        ]);

        LocationSeoSuggestion::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'location_seo_event_opportunity_id' => $opportunity->id,
            'suggested_post_text' => 'Test draft text',
            'status' => 'needs_verification',
            'metadata' => [
                'needs_source_check' => true,
                'verify_before_publishing' => true,
            ],
        ]);

        $service = app(LocationSeoEventDraftQueueService::class);
        $row = $service->toDraftRow($opportunity->fresh(['suggestions', 'location', 'tenant.brandVoiceSetting', 'tenant.industryOnboardingSetting']));

        $this->assertNotNull($row['source_warning'], 'Source-page drafts should have a source warning');
        $this->assertStringContainsString('source page', strtolower((string) $row['source_warning']));
    }

    public function test_v2_hidden_rows_not_in_default_queue(): void
    {
        $tenant = Tenant::factory()->create();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        LocationSeoEventOpportunity::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'owner_action_v2' => 'skip',
            'is_duplicate_canonical' => true,
            'event_record_type' => 'specific_event',
        ]);

        LocationSeoEventOpportunity::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'owner_action_v2' => 'historical',
            'is_duplicate_canonical' => true,
            'event_record_type' => 'seasonal_prompt',
        ]);

        $service = app(LocationSeoEventDraftQueueService::class);

        $defaultQueue = $service->getDefaultQueue($tenant->id);
        $this->assertEmpty($defaultQueue);

        $hidden = $service->getHidden($tenant->id);
        $this->assertCount(2, $hidden);

        $summary = $service->summary($tenant->id);
        $this->assertEquals(2, $summary['hidden']);
        $this->assertEquals(0, $summary['default_visible']);
    }

    public function test_v2_draft_ready_and_needs_source_check_both_in_default(): void
    {
        $tenant = Tenant::factory()->create();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        $ready = LocationSeoEventOpportunity::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'owner_action_v2' => 'ready_to_draft',
            'is_duplicate_canonical' => true,
            'event_record_type' => 'specific_event',
        ]);
        LocationSeoSuggestion::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'location_seo_event_opportunity_id' => $ready->id,
            'suggested_post_text' => 'Ready draft',
            'status' => 'suggested',
        ]);

        $sourceCheck = LocationSeoEventOpportunity::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'owner_action_v2' => 'source_draft_needs_verification',
            'is_duplicate_canonical' => true,
            'event_record_type' => 'event_source_page',
        ]);
        LocationSeoSuggestion::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'location_seo_event_opportunity_id' => $sourceCheck->id,
            'suggested_post_text' => 'Source check draft',
            'status' => 'needs_verification',
        ]);

        $service = app(LocationSeoEventDraftQueueService::class);

        $defaultQueue = $service->getDefaultQueue($tenant->id);
        $this->assertCount(2, $defaultQueue);

        $summary = $service->summary($tenant->id);
        $this->assertEquals(1, $summary['draft_ready']);
        $this->assertEquals(1, $summary['needs_source_check']);
        $this->assertEquals(2, $summary['default_visible']);
    }
}
