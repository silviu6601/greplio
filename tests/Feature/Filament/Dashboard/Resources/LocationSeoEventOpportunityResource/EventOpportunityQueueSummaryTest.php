<?php

namespace Tests\Feature\Filament\Dashboard\Resources\LocationSeoEventOpportunityResource;

use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\LocationSeoEventOpportunities\LocationSeoEventOpportunityResource;
use App\Models\Location;
use App\Models\LocationSeoEventOpportunity;
use App\Models\Tenant;
use Tests\Feature\FeatureTest;

class EventOpportunityQueueSummaryTest extends FeatureTest
{
    public function test_queue_summary_widget_renders_without_undefined_variable(): void
    {
        $tenant = Tenant::factory()->create();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_LOCATIONS,
        ]);

        // Create source_draft_needs_verification records (the tenant 2 scenario)
        LocationSeoEventOpportunity::factory()->count(3)->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'owner_action_v2' => 'source_draft_needs_verification',
            'is_duplicate_canonical' => true,
            'event_record_type' => 'event_source_page',
        ]);

        // Create ready_to_draft records
        LocationSeoEventOpportunity::factory()->count(2)->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'owner_action_v2' => 'ready_to_draft',
            'is_duplicate_canonical' => true,
            'event_record_type' => 'specific_event',
        ]);

        // Create review_existing_draft records
        LocationSeoEventOpportunity::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'owner_action_v2' => 'review_existing_draft',
            'is_duplicate_canonical' => true,
            'event_record_type' => 'specific_event',
        ]);

        // Create hidden records (skip)
        LocationSeoEventOpportunity::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'owner_action_v2' => 'skip',
            'is_duplicate_canonical' => true,
            'event_record_type' => 'specific_event',
        ]);

        $this->actingAs($user);

        $url = LocationSeoEventOpportunityResource::getUrl('index', [], true, 'dashboard', tenant: $tenant);
        $response = $this->get($url);

        $response->assertSuccessful();
        $response->assertStatus(200);

        $content = $response->getContent();

        // Assert no Laravel error page
        $this->assertStringNotContainsString('Undefined variable', $content);
        $this->assertStringNotContainsString('ErrorException', $content);

        // Assert the page renders the queue summary widget container
        // Widget content is Livewire-injected; main check is absence of errors above
    }

    public function test_widget_handles_tenant_with_no_opportunities(): void
    {
        $tenant = Tenant::factory()->create();
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_LOCATIONS,
        ]);

        $this->actingAs($user);

        $url = LocationSeoEventOpportunityResource::getUrl('index', [], true, 'dashboard', tenant: $tenant);
        $response = $this->get($url);

        $response->assertSuccessful();

        $content = $response->getContent();
        $this->assertStringNotContainsString('Undefined variable', $content);
        $this->assertStringNotContainsString('ErrorException', $content);
    }

    public function test_page_does_not_contain_broken_variable_references(): void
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

        $url = LocationSeoEventOpportunityResource::getUrl('index', [], true, 'dashboard', tenant: $tenant);
        $response = $this->get($url);

        $response->assertSuccessful();

        $content = $response->getContent();

        // No old-style raw variable references without defaults
        $this->assertStringNotContainsString('$draftsNeedingSourceCheck', $content);
        $this->assertStringNotContainsString('Undefined variable', $content);
    }
}
