<?php

namespace Tests\Feature;

use App\Models\BusinessAction;
use App\Models\BusinessAssessment;
use App\Models\BusinessFact;
use App\Models\BusinessGrowthPlan;
use App\Models\GrowthOpportunity;
use App\Models\Location;
use App\Models\ProfileSnapshot;
use App\Models\User;
use App\Services\LocationAccessService;
use App\Services\ProfileOptimization\GrowthActionBridge;
use App\Services\ProfileOptimization\ProfileChangeExecutionService;
use App\Services\ProfileOptimization\ProfileExecutionAuthorizationService;
use App\Services\ProfileOptimization\ProfileOptimizationException;
use App\Services\ProfileOptimization\ServiceDescriptionDrafter;
use Illuminate\Support\Str;
use Mockery\MockInterface;

class ProfileChangeExecutionServiceTest extends FeatureTest
{
    public function test_simulated_execution_preserves_existing_services_and_verifies_readback(): void
    {
        [$location, $manager, $action] = $this->approvedSimulatedAction();

        $executed = app(ProfileChangeExecutionService::class)->executeSimulated($action);

        $this->assertSame('applied_verified', $executed->status);
        $this->assertSame('applied_verified_simulated', $executed->execution_status);
        $this->assertNotNull($executed->verified_at);
        $names = collect(data_get($executed->proposed_value, 'serviceItems', []))
            ->map(fn (array $item): string => (string) data_get($item, 'freeFormServiceItem.label.displayName'))
            ->sort()
            ->values()
            ->all();
        $this->assertSame(['Drain Cleaning', 'Emergency Plumbing', 'Water Heater Repair'], $names);
    }

    public function test_simulated_execution_rejects_stale_provider_state(): void
    {
        [$location, $manager, $action] = $this->approvedSimulatedAction();
        $this->insertSnapshot($location, ['Drain Cleaning', 'Emergency Plumbing', 'AC Repair']);

        $executed = app(ProfileChangeExecutionService::class)->executeSimulated($action);

        $this->assertSame('failed', $executed->status);
        $this->assertSame('stale_proposal', $executed->failure_code);
        $this->assertNull($executed->verified_at);
    }

    public function test_simulated_execution_is_idempotent_after_verification(): void
    {
        [$location, $manager, $action] = $this->approvedSimulatedAction();

        $first = app(ProfileChangeExecutionService::class)->executeSimulated($action);
        $second = app(ProfileChangeExecutionService::class)->executeSimulated($first);

        $this->assertSame($first->getKey(), $second->getKey());
        $this->assertSame('applied_verified_simulated', $second->execution_status);
        $this->assertSame(1, BusinessAction::query()->whereKey($action->getKey())->count());
    }

    public function test_simulated_execution_refuses_genuine_customer_location(): void
    {
        [$location, $manager, $action] = $this->approvedSimulatedAction();
        $location->forceFill([
            'name' => 'Genuine Plumbing',
            'bundle_team_id' => 'team-'.Str::uuid(),
        ])->save();
        $action->refresh();

        $this->expectException(ProfileOptimizationException::class);
        $this->expectExceptionMessage('This is not an isolated QA simulation');

        app(ProfileChangeExecutionService::class)->executeSimulated($action);
    }

    public function test_simulated_execution_requires_explicit_approval(): void
    {
        [$location, $manager, $action] = $this->approvedSimulatedAction();
        $action->forceFill(['status' => 'awaiting_approval'])->save();

        $this->expectException(ProfileOptimizationException::class);
        $this->expectExceptionMessage('Specific, current customer authorization is required before execution.');

        app(ProfileChangeExecutionService::class)->executeSimulated($action);
    }

    /**
     * @return array{0: Location, 1: User, 2: BusinessAction}
     */
    private function approvedSimulatedAction(): array
    {
        $tenant = $this->createTenant();
        $manager = $this->createUser($tenant);
        $this->giveTenantRole($tenant, $manager, 'admin');
        $location = Location::factory()->create([
            'tenant_id' => $tenant->getKey(),
            'name' => 'Radiant Plumbing (simulated connection)',
            'bundle_team_id' => 'simulated-team-'.Str::uuid(),
            'google_account_id' => 'account-1',
            'google_location_id' => 'accounts/1/locations/2',
            'google_connection_status' => 'connected',
            'google_connected_at' => now(),
        ]);
        app(LocationAccessService::class)->assign($manager, $location);
        config()->set('greplio.qa.simulated_location_ids', [$location->getKey()]);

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
        $this->insertSnapshot($location, ['Drain Cleaning', 'Emergency Plumbing']);
        BusinessFact::factory()->create([
            'tenant_id' => $tenant->getKey(),
            'location_id' => $location->getKey(),
            'key' => 'services',
            'value' => ['value' => ['Drain Cleaning', 'Emergency Plumbing']],
            'source_type' => BusinessFact::CUSTOMER_CONFIRMED,
            'confirmed_at' => now(),
            'fresh_until' => now()->addMonth(),
            'verification_status' => 'verified',
        ]);
        BusinessFact::factory()->create([
            'tenant_id' => $tenant->getKey(),
            'location_id' => $location->getKey(),
            'key' => 'primary_category',
            'value' => ['name' => 'categories/gcid:hvac_contractor', 'displayName' => 'HVAC contractor'],
            'source_type' => BusinessFact::VERIFIED_PROVIDER,
            'verified_at' => now(),
            'fresh_until' => now()->addMonth(),
            'verification_status' => 'verified',
        ]);
        $opportunity = GrowthOpportunity::query()->create([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => $tenant->getKey(),
            'location_id' => $location->getKey(),
            'scope_key' => 'location:'.$location->getKey(),
            'business_key' => 'business-1',
            'opportunity_key' => 'opportunity-1',
            'snapshot_id' => 'snapshot-1',
            'rules_version' => 1,
            'generated_at' => now(),
            'evidence_fingerprint' => 'fingerprint-1',
            'type' => 'unconfirmed_service',
            'opportunity_category' => 'confirmation',
            'offering' => 'Water Heater Repair',
            'title' => 'Add Water Heater Repair',
            'summary' => 'Confirmed service missing from the profile.',
            'why_it_matters' => 'Customers searching for repair cannot see it.',
            'evidence' => ['offering' => 'Water Heater Repair', 'service_available' => true],
            'score' => 82,
            'score_breakdown' => ['factors' => [], 'weights' => [], 'weighted_total' => 0, 'applicable_weight' => 0.5, 'missing_factors' => [], 'raw_score' => 82],
            'confidence' => 75,
            'priority' => 'high',
            'lifecycle_state' => 'confirmed',
            'detected_at' => now(),
        ]);

        $this->mock(ServiceDescriptionDrafter::class, fn (MockInterface $mock) => $mock
            ->shouldReceive('draft')->once()->andReturn('Professional water heater repair and replacement.'));

        $action = app(GrowthActionBridge::class)->prepareService($location, $manager, $opportunity);
        app(ProfileExecutionAuthorizationService::class)->approve($action, $manager);
        $action->forceFill(['status' => 'approved', 'execution_status' => 'approved'])->save();

        return [$location, $manager, $action->refresh()];
    }

    /**
     * @param  array<int, string>  $services
     */
    private function insertSnapshot(Location $location, array $services): ProfileSnapshot
    {
        return ProfileSnapshot::factory()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->getKey(),
            'provider' => 'bundle_social',
            'status' => 'completed',
            'normalized' => [
                'business_name' => $location->name,
                'primary_category' => ['name' => 'categories/gcid:hvac_contractor', 'displayName' => 'HVAC contractor'],
                'address' => ['regionCode' => 'US'],
                'service_items' => array_map(
                    fn (string $name): array => ['freeFormServiceItem' => ['category' => 'categories/gcid:hvac_contractor', 'label' => ['displayName' => $name]]],
                    $services,
                ),
            ],
            'capability_matrix' => ['service_list_editable' => 'available'],
            'expires_at' => now()->addDay(),
        ]);
    }
}
