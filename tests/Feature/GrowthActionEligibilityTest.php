<?php

namespace Tests\Feature;

use App\Models\BusinessAction;
use App\Models\BusinessAssessment;
use App\Models\BusinessContentItem;
use App\Models\BusinessGrowthPlan;
use App\Models\GrowthOpportunity;
use App\Models\GrowthOpportunityDecision;
use App\Models\Location;
use App\Models\ProfileSnapshot;
use App\Models\Tenant;
use App\Models\User;
use App\Services\LocationAccessService;
use App\Services\ProfileOptimization\GrowthActionBridge;
use App\Services\ProfileOptimization\ProfileExecutionAuthorizationService;
use App\Services\ProfileOptimization\ProfileOptimizationException;
use App\Services\ProfileOptimization\ServiceDescriptionDrafter;
use Illuminate\Support\Str;
use Mockery\MockInterface;

class GrowthActionEligibilityTest extends FeatureTest
{
    /** @var array<int, int> */
    private array $cleanupTenants = [];

    protected function tearDown(): void
    {
        if ($this->cleanupTenants !== []) {
            BusinessAction::query()->whereIn('tenant_id', $this->cleanupTenants)->delete();
            GrowthOpportunityDecision::query()->whereIn('tenant_id', $this->cleanupTenants)->delete();
            BusinessContentItem::query()->whereIn('tenant_id', $this->cleanupTenants)->delete();
            GrowthOpportunity::query()->whereIn('tenant_id', $this->cleanupTenants)->delete();
            BusinessGrowthPlan::query()->whereIn('tenant_id', $this->cleanupTenants)->delete();
            BusinessAssessment::query()->whereIn('tenant_id', $this->cleanupTenants)->delete();
            ProfileSnapshot::query()->whereIn('tenant_id', $this->cleanupTenants)->delete();
            Location::query()->whereIn('tenant_id', $this->cleanupTenants)->delete();
            Tenant::query()->whereIn('id', $this->cleanupTenants)->delete();
        }

        parent::tearDown();
    }

    public function test_detected_opportunity_cannot_prepare_a_service_action(): void
    {
        [$location, $manager, $opportunity] = $this->scenario(lifecycleState: 'detected');

        $this->expectException(ProfileOptimizationException::class);

        app(GrowthActionBridge::class)->prepareService($location, $manager, $opportunity);
    }

    public function test_declined_service_cannot_be_prepared_again(): void
    {
        [$location, $manager, $opportunity] = $this->scenario(lifecycleState: 'confirmed');
        GrowthOpportunityDecision::query()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->getKey(),
            'team_id' => $location->bundle_team_id,
            'scope_key' => 'location:'.$location->getKey(),
            'business_key' => 'business-1',
            'subject_type' => 'service',
            'subject_key' => 'Water Heater Installation',
            'decision' => GrowthOpportunityDecision::NO,
            'decided_at' => now(),
        ]);

        $this->expectException(ProfileOptimizationException::class);

        app(GrowthActionBridge::class)->prepareService($location, $manager, $opportunity);
    }

    public function test_repeated_preparation_returns_the_same_pending_action(): void
    {
        [$location, $manager, $opportunity] = $this->scenario(lifecycleState: 'confirmed');

        $bridge = app(GrowthActionBridge::class);
        $first = $bridge->prepareService($location, $manager, $opportunity);
        $second = $bridge->prepareService($location, $manager, $opportunity);

        $this->assertSame($first->getKey(), $second->getKey());
        $this->assertSame(1, BusinessAction::query()->where('growth_opportunity_id', $opportunity->getKey())->count());
    }

    public function test_opportunity_from_another_location_is_rejected(): void
    {
        [$location, $manager, $opportunity] = $this->scenario(lifecycleState: 'confirmed');
        $other = $this->makeLocation('Other Plumbing', $manager);
        $foreign = $this->makeOpportunity($other, 'confirmed');

        $this->expectException(ProfileOptimizationException::class);

        app(GrowthActionBridge::class)->prepareService($location, $manager, $foreign);
    }

    public function test_superseded_opportunity_is_rejected(): void
    {
        [$location, $manager, $opportunity] = $this->scenario(lifecycleState: 'confirmed');
        $opportunity->forceFill(['superseded_at' => now()])->save();

        $this->expectException(ProfileOptimizationException::class);

        app(GrowthActionBridge::class)->prepareService($location, $manager, $opportunity);
    }

    public function test_measurement_needed_opportunity_is_not_prepared_as_a_service_change(): void
    {
        [$location, $manager] = $this->scenario(lifecycleState: 'confirmed');
        $opportunity = $this->makeOpportunity($location, 'confirmed', 'measurement_needed');

        $this->expectException(ProfileOptimizationException::class);

        app(GrowthActionBridge::class)->prepareService($location, $manager, $opportunity);
    }

    public function test_execution_authorization_rejects_changed_opportunity_evidence(): void
    {
        [$location, $manager, $opportunity] = $this->scenario(lifecycleState: 'confirmed');
        $action = app(GrowthActionBridge::class)->prepareService($location, $manager, $opportunity);
        $execution = app(ProfileExecutionAuthorizationService::class);
        $execution->approve($action, $manager);
        $action->forceFill(['status' => 'approved'])->save();

        $opportunity->forceFill(['evidence_fingerprint' => 'changed-fingerprint'])->save();

        $this->expectException(ProfileOptimizationException::class);
        $execution->assertValid($action);
    }

    /**
     * @return array{0: Location, 1: User, 2: GrowthOpportunity}
     */
    private function scenario(string $lifecycleState): array
    {
        $tenant = $this->createTenant();
        $this->cleanupTenants[] = (int) $tenant->getKey();
        $manager = $this->createUser($tenant);
        $this->giveTenantRole($tenant, $manager, 'admin');
        $location = $this->makeLocation('Test Plumbing', $manager);
        $opportunity = $this->makeOpportunity($location, $lifecycleState);

        $this->mock(ServiceDescriptionDrafter::class, fn (MockInterface $mock) => $mock
            ->shouldReceive('draft')->zeroOrMoreTimes()->andReturn('Professional installation service.'));

        return [$location, $manager, $opportunity];
    }

    private function makeLocation(string $name, User $manager): Location
    {
        $tenant = $this->createTenant();
        $this->cleanupTenants[] = (int) $tenant->getKey();
        $manager->tenants()->attach($tenant);
        $location = Location::factory()->create([
            'tenant_id' => $tenant->getKey(),
            'name' => $name,
            'bundle_team_id' => 'team-'.Str::uuid(),
            'google_account_id' => 'account-'.Str::uuid(),
            'google_location_id' => 'accounts/1/locations/'.rand(100, 9999),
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
                'business_name' => $name,
                'primary_category' => ['name' => 'categories/gcid:plumber', 'displayName' => 'Plumber'],
                'address' => ['regionCode' => 'US'],
                'service_items' => [],
            ],
            'capability_matrix' => ['service_list_editable' => 'available'],
            'expires_at' => now()->addDay(),
        ]);

        return $location;
    }

    private function makeOpportunity(Location $location, string $lifecycleState, string $type = 'unconfirmed_service'): GrowthOpportunity
    {
        return GrowthOpportunity::query()->create([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->getKey(),
            'scope_key' => 'location:'.$location->getKey(),
            'business_key' => 'business-1',
            'opportunity_key' => 'opportunity-'.Str::uuid(),
            'snapshot_id' => 'snapshot-1',
            'rules_version' => 1,
            'generated_at' => now(),
            'evidence_fingerprint' => 'fingerprint-1',
            'type' => $type,
            'opportunity_category' => $type === 'measurement_needed' ? 'measurement' : 'confirmation',
            'offering' => 'Water Heater Installation',
            'title' => 'Add Water Heater Installation',
            'summary' => 'Confirmed service missing from the profile.',
            'why_it_matters' => 'Customers searching for installation cannot see it.',
            'evidence' => ['offering' => 'Water Heater Installation', 'service_available' => true],
            'score' => 82,
            'score_breakdown' => ['factors' => [], 'weights' => [], 'weighted_total' => 0, 'applicable_weight' => 0.5, 'missing_factors' => [], 'raw_score' => 82],
            'confidence' => 75,
            'priority' => 'high',
            'lifecycle_state' => $lifecycleState,
            'detected_at' => now(),
        ]);
    }
}
