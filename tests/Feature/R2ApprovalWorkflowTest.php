<?php

namespace Tests\Feature;

use App\Models\BusinessAction;
use App\Models\BusinessAssessment;
use App\Models\BusinessGrowthPlan;
use App\Models\GrowthOpportunity;
use App\Models\Location;
use App\Models\ProfileSnapshot;
use App\Models\User;
use App\Services\LocationAccessService;
use App\Services\ProfileOptimization\GrowthActionBridge;
use App\Services\ProfileOptimization\ProfileAuthorizationService;
use App\Services\ProfileOptimization\ServiceDescriptionDrafter;
use Illuminate\Support\Str;
use Mockery\MockInterface;

class R2ApprovalWorkflowTest extends FeatureTest
{
    public function test_unchanged_service_diff_approves_and_preserves_existing_services(): void
    {
        [$location, $manager, $opportunity] = $this->scenario([
            ['freeFormServiceItem' => ['label' => ['displayName' => 'Drain Cleaning']]],
        ]);

        $action = $this->prepare($location, $manager, $opportunity, 'Water Heater Repair');
        $proposed = data_get($action->proposed_value, 'serviceItems', []);
        $this->assertCount(2, $proposed);

        app(ProfileAuthorizationService::class)->authorizeAction($action, $manager, 'approve');
        $approved = BusinessAction::query()->findOrFail($action->getKey());

        $this->assertSame('approved', $approved->status);
        $this->assertSame('approved', $approved->execution_status);
        $this->assertSame($manager->getKey(), (int) $approved->approved_by);
        $this->assertNotNull($approved->authorization_fingerprint);
        $this->assertNull($approved->failure_code);
    }

    public function test_changed_managed_profile_rejects_stale_approval(): void
    {
        [$location, $manager, $opportunity] = $this->scenario([
            ['freeFormServiceItem' => ['label' => ['displayName' => 'Drain Cleaning']]],
        ]);

        $action = $this->prepare($location, $manager, $opportunity, 'Water Heater Repair');
        $this->seedSnapshot($location, [
            ['freeFormServiceItem' => ['label' => ['displayName' => 'Drain Cleaning']]],
            ['freeFormServiceItem' => ['label' => ['displayName' => 'Emergency Plumbing']]],
        ]);

        app(ProfileAuthorizationService::class)->authorizeAction($action, $manager, 'approve');
        $failed = BusinessAction::query()->findOrFail($action->getKey());

        $this->assertSame('needs_confirmation', $failed->status);
        $this->assertSame('stale_proposal', $failed->failure_code);
        $this->assertNull($failed->approved_by);
        $this->assertCount(2, $failed->proposed_value['serviceItems']);
    }

    public function test_approved_state_survives_browser_style_refresh(): void
    {
        [$location, $manager, $opportunity] = $this->scenario([]);
        $action = $this->prepare($location, $manager, $opportunity, 'Furnace Installation');
        app(ProfileAuthorizationService::class)->authorizeAction($action, $manager, 'approve');

        $refreshed = BusinessAction::query()->findOrFail($action->getKey());
        $this->assertSame('approved', $refreshed->status);
        $this->assertSame($manager->getKey(), (int) $refreshed->approved_by);
    }

    public function test_stale_proposal_regenerates_without_dropping_existing_services(): void
    {
        [$location, $manager, $opportunity] = $this->scenario([
            ['freeFormServiceItem' => ['label' => ['displayName' => 'Drain Cleaning']]],
            ['freeFormServiceItem' => ['label' => ['displayName' => 'Emergency Plumbing']]],
        ]);

        $prepared = $this->prepare($location, $manager, $opportunity, 'Water Heater Repair');

        // A controlled provider-source change adds AC Repair while the owner
        // still has the old proposal open.
        $this->seedSnapshot($location, [
            ['freeFormServiceItem' => ['label' => ['displayName' => 'Drain Cleaning']]],
            ['freeFormServiceItem' => ['label' => ['displayName' => 'Emergency Plumbing']]],
            ['freeFormServiceItem' => ['label' => ['displayName' => 'AC Repair']]],
        ]);

        app(ProfileAuthorizationService::class)->authorizeAction($prepared, $manager, 'approve');
        $stale = BusinessAction::query()->findOrFail($prepared->getKey());
        $this->assertSame('needs_confirmation', $stale->status);
        $this->assertSame('stale_proposal', $stale->failure_code);
        $this->assertCount(2, $stale->current_value);

        $this->mock(ServiceDescriptionDrafter::class, fn (MockInterface $mock) => $mock
            ->shouldReceive('draft')->once()->andReturn('Professional Water Heater Repair service.'));
        $regenerated = app(GrowthActionBridge::class)->prepareService($location, $manager, $opportunity);

        $names = collect((array) data_get($regenerated->proposed_value, 'serviceItems'))
            ->map(fn (array $item): string => (string) data_get($item, 'freeFormServiceItem.label.displayName'))
            ->all();

        $this->assertSame(['Drain Cleaning', 'Emergency Plumbing', 'AC Repair', 'Water Heater Repair'], $names);
        $this->assertSame('awaiting_approval', $regenerated->status);

        app(ProfileAuthorizationService::class)->authorizeAction($regenerated, $manager, 'approve');
        $approved = BusinessAction::query()->findOrFail($regenerated->getKey());
        $this->assertSame('approved', $approved->status);
        $this->assertNull($approved->failure_code);
    }

    private function prepare(Location $location, User $manager, GrowthOpportunity $opportunity, string $service): BusinessAction
    {
        $this->mock(ServiceDescriptionDrafter::class, fn (MockInterface $mock) => $mock
            ->shouldReceive('draft')->once()->andReturn('Professional '.$service.' service.'));

        return app(GrowthActionBridge::class)->prepareService($location, $manager, $opportunity);
    }

    private function seedSnapshot(Location $location, array $serviceItems): void
    {
        ProfileSnapshot::query()->create([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->getKey(),
            'provider' => 'bundle_social',
            'status' => 'completed',
            'normalized' => [
                'business_name' => $location->name,
                'primary_category' => ['name' => 'categories/gcid:hvac_contractor', 'displayName' => 'HVAC contractor'],
                'address' => ['regionCode' => 'US'],
                'service_items' => $serviceItems,
            ],
            'capability_matrix' => ['service_list_editable' => 'available'],
            'content_hash' => hash('sha256', json_encode($serviceItems, JSON_THROW_ON_ERROR)),
            'captured_at' => now(),
            'expires_at' => now()->addDay(),
        ]);
    }

    /**
     * @param  array<int, mixed>  $serviceItems
     * @return array{0: Location, 1: User, 2: GrowthOpportunity}
     */
    private function scenario(array $serviceItems): array
    {
        $tenant = $this->createTenant();
        $manager = $this->createUser($tenant);
        $this->giveTenantRole($tenant, $manager, 'admin');
        $location = Location::factory()->create([
            'tenant_id' => $tenant->getKey(),
            'name' => 'Test HVAC',
            'bundle_team_id' => 'team-'.Str::uuid(),
            'google_account_id' => 'account-'.Str::uuid(),
            'google_location_id' => 'accounts/1/locations/'.rand(100, 99999),
            'google_connection_status' => 'connected',
            'google_connected_at' => now(),
        ]);
        app(LocationAccessService::class)->assign($manager, $location);

        $assessment = BusinessAssessment::factory()->create([
            'tenant_id' => $tenant->getKey(),
            'location_id' => $location->getKey(),
            'status' => 'completed',
        ]);
        BusinessGrowthPlan::factory()->create([
            'business_assessment_id' => $assessment->getKey(),
            'tenant_id' => $tenant->getKey(),
            'location_id' => $location->getKey(),
            'status' => 'active',
            'version' => 1,
        ]);
        ProfileSnapshot::factory()->create([
            'tenant_id' => $tenant->getKey(),
            'location_id' => $location->getKey(),
            'provider' => 'bundle_social',
            'status' => 'completed',
            'normalized' => [
                'business_name' => 'Test HVAC',
                'primary_category' => ['name' => 'categories/gcid:hvac_contractor', 'displayName' => 'HVAC contractor'],
                'address' => ['regionCode' => 'US'],
                'service_items' => $serviceItems,
            ],
            'capability_matrix' => ['service_list_editable' => 'available'],
            'expires_at' => now()->addDay(),
        ]);

        $opportunity = GrowthOpportunity::query()->create([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => $tenant->getKey(),
            'location_id' => $location->getKey(),
            'scope_key' => 'location:'.$location->getKey(),
            'business_key' => 'business-'.Str::uuid(),
            'opportunity_key' => 'opportunity-'.Str::uuid(),
            'snapshot_id' => 'snapshot-1',
            'rules_version' => 1,
            'generated_at' => now(),
            'evidence_fingerprint' => 'fingerprint-1',
            'type' => 'unconfirmed_service',
            'opportunity_category' => 'confirmation',
            'offering' => 'Water Heater Repair',
            'title' => 'Add Water Heater Repair',
            'summary' => 'Confirmed service missing from the profile.',
            'why_it_matters' => 'Customers searching for this cannot see it.',
            'evidence' => ['offering' => 'Water Heater Repair', 'service_available' => true],
            'score' => 82,
            'score_breakdown' => ['factors' => [], 'weights' => [], 'weighted_total' => 0, 'applicable_weight' => 0.5, 'missing_factors' => [], 'raw_score' => 82],
            'confidence' => 75,
            'priority' => 'high',
            'lifecycle_state' => 'confirmed',
            'detected_at' => now(),
        ]);

        return [$location, $manager, $opportunity];
    }
}
