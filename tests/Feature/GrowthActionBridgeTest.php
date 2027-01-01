<?php

namespace Tests\Feature;

use App\Models\BusinessAssessment;
use App\Models\BusinessGrowthPlan;
use App\Models\GrowthOpportunity;
use App\Models\Location;
use App\Models\ProfileSnapshot;
use App\Models\User;
use App\Services\LocationAccessService;
use App\Services\ProfileOptimization\GrowthActionBridge;
use App\Services\ProfileOptimization\ServiceDescriptionDrafter;
use Illuminate\Support\Str;
use Mockery\MockInterface;

class GrowthActionBridgeTest extends FeatureTest
{
    public function test_confirmed_service_opportunity_prepares_a_reviewable_service_action(): void
    {
        $tenant = $this->createTenant();
        $manager = $this->createUser($tenant);
        $this->giveTenantRole($tenant, $manager, 'admin');
        $location = Location::factory()->create([
            'tenant_id' => $tenant->getKey(),
            'name' => 'Test Plumbing',
            'bundle_team_id' => 'team-'.Str::uuid(),
            'google_account_id' => 'account-1',
            'google_location_id' => 'accounts/1/locations/2',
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
                'business_name' => 'Test Plumbing',
                'primary_category' => ['name' => 'categories/gcid:plumber', 'displayName' => 'Plumber'],
                'address' => ['regionCode' => 'US'],
                'service_items' => [],
            ],
            'capability_matrix' => ['service_list_editable' => 'available'],
            'expires_at' => now()->addDay(),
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
            'offering' => 'Water Heater Installation',
            'title' => 'Add Water Heater Installation',
            'summary' => 'Confirmed service missing from the profile.',
            'why_it_matters' => 'Customers searching for installation cannot see it.',
            'evidence' => ['offering' => 'Water Heater Installation', 'service_available' => true],
            'score' => 82,
            'score_breakdown' => ['factors' => [], 'weights' => [], 'weighted_total' => 0, 'applicable_weight' => 0.5, 'missing_factors' => [], 'raw_score' => 82],
            'confidence' => 75,
            'priority' => 'high',
            'lifecycle_state' => 'confirmed',
            'detected_at' => now(),
        ]);

        $this->mock(ServiceDescriptionDrafter::class, fn (MockInterface $mock) => $mock
            ->shouldReceive('draft')->once()->andReturn('Professional water heater installation and replacement.'));

        $action = app(GrowthActionBridge::class)->prepareService($location, $manager, $opportunity);

        $this->assertSame('awaiting_approval', $action->status);
        $this->assertSame('update_service_list', $action->registry_key);
        $this->assertSame($opportunity->getKey(), $action->growth_opportunity_id);
        $services = data_get($action->proposed_value, 'serviceItems', []);
        $this->assertCount(1, $services);
        $this->assertSame('Water Heater Installation', data_get($services[0], 'freeFormServiceItem.label.displayName'));
    }

    public function test_approved_opportunity_is_not_offered_for_duplicate_preparation(): void
    {
        [$location, $manager, $opportunity] = $this->bridgeScenario();
        $this->mock(ServiceDescriptionDrafter::class, fn (MockInterface $mock) => $mock
            ->shouldReceive('draft')->once()->andReturn('Professional water heater installation and replacement.'));

        $action = app(GrowthActionBridge::class)->prepareService($location, $manager, $opportunity);
        $action->forceFill(['status' => 'approved', 'execution_status' => 'approved'])->save();

        $this->assertFalse(
            app(GrowthActionBridge::class)->actionable($location)
                ->contains(fn (GrowthOpportunity $row): bool => $row->getKey() === $opportunity->getKey()),
        );
    }

    public function test_differently_cased_opportunities_are_deduplicated_for_preparation(): void
    {
        [$location, $manager, $first] = $this->bridgeScenario();
        $second = GrowthOpportunity::query()->create([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->getKey(),
            'scope_key' => 'location:'.$location->getKey(),
            'business_key' => 'business-1',
            'opportunity_key' => 'opportunity-2',
            'snapshot_id' => 'snapshot-1',
            'rules_version' => 1,
            'generated_at' => now(),
            'evidence_fingerprint' => 'fingerprint-1',
            'type' => 'unconfirmed_service',
            'opportunity_category' => 'confirmation',
            'offering' => 'Water heater installation',
            'title' => 'Add water heater installation',
            'summary' => 'Confirmed service missing from the profile.',
            'why_it_matters' => 'Customers searching for installation cannot see it.',
            'evidence' => ['offering' => 'Water heater installation', 'service_available' => true],
            'score' => 80,
            'score_breakdown' => ['factors' => [], 'weights' => [], 'weighted_total' => 0, 'applicable_weight' => 0.5, 'missing_factors' => [], 'raw_score' => 80],
            'confidence' => 75,
            'priority' => 'high',
            'lifecycle_state' => 'confirmed',
            'detected_at' => now(),
        ]);

        $actionable = app(GrowthActionBridge::class)->actionable($location);

        $this->assertSame(1, $actionable->filter(
            fn (GrowthOpportunity $row): bool => mb_strtolower(trim((string) $row->offering)) === 'water heater installation',
        )->count());
        $this->assertSame($first->getKey(), $actionable->first()->getKey());
    }

    public function test_prepare_service_preserves_the_complete_existing_list_and_adds_one(): void
    {
        [$location, $manager, $opportunity] = $this->bridgeScenario(
            existingServices: [
                ['structuredServiceItem' => ['serviceTypeId' => 'job_type_id:drain_cleaning', 'description' => 'Clearing blocked drains.']],
                ['freeFormServiceItem' => ['category' => 'categories/gcid:plumber', 'label' => ['displayName' => 'Emergency Plumbing']]],
                ['structuredServiceItem' => ['serviceTypeId' => 'job_type_id:water_heater_repair']],
                ['freeFormServiceItem' => ['category' => 'categories/gcid:plumber', 'label' => ['displayName' => 'Leak Detection', 'description' => 'Finding hidden leaks.']]],
            ],
            serviceTypes: [
                ['serviceTypeId' => 'job_type_id:water_heater_installation', 'displayName' => 'Water Heater Installation'],
            ],
        );
        $this->mock(ServiceDescriptionDrafter::class, fn (MockInterface $mock) => $mock
            ->shouldReceive('draft')->once()->andReturn('Professional water heater installation and replacement.'));

        $action = app(GrowthActionBridge::class)->prepareService($location, $manager, $opportunity);

        $services = data_get($action->proposed_value, 'serviceItems', []);
        $this->assertCount(5, $services);
        $this->assertSame($this->existingServiceNames(), [
            data_get($services[0], 'structuredServiceItem.serviceTypeId'),
            data_get($services[1], 'freeFormServiceItem.label.displayName'),
            data_get($services[2], 'structuredServiceItem.serviceTypeId'),
            data_get($services[3], 'freeFormServiceItem.label.displayName'),
        ]);
        $this->assertSame('job_type_id:water_heater_installation', data_get($services[4], 'structuredServiceItem.serviceTypeId'));
        $this->assertArrayNotHasKey('freeFormServiceItem', $services[4]);
    }

    public function test_unrelated_services_remain_separate_across_industries(): void
    {
        $cases = [
            'plumbing' => ['categories/gcid:plumber', 'Water Heater Installation'],
            'dental' => ['categories/gcid:dentist', 'Teeth Whitening'],
            'restaurant' => ['categories/gcid:restaurant', 'Private Dining'],
            'hotel' => ['categories/gcid:hotel', 'Room Service'],
        ];

        foreach ($cases as $industry => [$categoryId, $offering]) {
            [$location, $manager, $opportunity] = $this->bridgeScenario(
                categoryId: $categoryId,
                offering: $offering,
            );
            $this->mock(ServiceDescriptionDrafter::class, fn (MockInterface $mock) => $mock
                ->shouldReceive('draft')->once()->andReturn('A factual service description.'));

            $action = app(GrowthActionBridge::class)->prepareService($location, $manager, $opportunity);

            $services = data_get($action->proposed_value, 'serviceItems', []);
            $this->assertCount(1, $services, $industry);
            $this->assertSame($offering, data_get($services[0], 'freeFormServiceItem.label.displayName'), $industry);
        }
    }

    /**
     * @return array{0: Location, 1: User, 2: GrowthOpportunity}
     */
    private function bridgeScenario(array $existingServices = [], array $serviceTypes = [], string $categoryId = 'categories/gcid:plumber', string $offering = 'Water Heater Installation'): array
    {
        $tenant = $this->createTenant();
        $manager = $this->createUser($tenant);
        $this->giveTenantRole($tenant, $manager, 'admin');
        $location = Location::factory()->create([
            'tenant_id' => $tenant->getKey(),
            'name' => 'Test Plumbing',
            'bundle_team_id' => 'team-'.Str::uuid(),
            'google_account_id' => 'account-1',
            'google_location_id' => 'accounts/1/locations/2',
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
                'business_name' => 'Test Plumbing',
                'primary_category' => [
                    'name' => $categoryId,
                    'displayName' => 'Plumber',
                    'serviceTypes' => $serviceTypes,
                ],
                'address' => ['regionCode' => 'US'],
                'service_items' => $existingServices,
            ],
            'capability_matrix' => ['service_list_editable' => 'available'],
            'expires_at' => now()->addDay(),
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
            'offering' => $offering,
            'title' => 'Add '.$offering,
            'summary' => 'Confirmed service missing from the profile.',
            'why_it_matters' => 'Customers searching for installation cannot see it.',
            'evidence' => ['offering' => $offering, 'service_available' => true],
            'score' => 82,
            'score_breakdown' => ['factors' => [], 'weights' => [], 'weighted_total' => 0, 'applicable_weight' => 0.5, 'missing_factors' => [], 'raw_score' => 82],
            'confidence' => 75,
            'priority' => 'high',
            'lifecycle_state' => 'confirmed',
            'detected_at' => now(),
        ]);

        return [$location, $manager, $opportunity];
    }

    /** @return array<int, string> */
    private function existingServiceNames(): array
    {
        return [
            'job_type_id:drain_cleaning',
            'Emergency Plumbing',
            'job_type_id:water_heater_repair',
            'Leak Detection',
        ];
    }
}
