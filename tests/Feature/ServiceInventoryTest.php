<?php

namespace Tests\Feature;

use App\Models\BusinessAction;
use App\Models\GrowthOpportunityDecision;
use App\Models\Location;
use App\Models\User;
use App\Services\BusinessTwin\ServiceInventoryService;
use App\Services\ProfileOptimization\GrowthActionBridge;
use Illuminate\Support\Str;
use Mockery\MockInterface;

class ServiceInventoryTest extends FeatureTest
{
    public function test_confirming_a_service_persists_the_decision_and_prepares_an_improvement(): void
    {
        [$location, $user] = $this->scenario();

        $this->mock(GrowthActionBridge::class, fn (MockInterface $bridge) => $bridge
            ->shouldReceive('prepareService')->once()
            ->andReturn(new BusinessAction(['uuid' => (string) Str::uuid()])));

        app(ServiceInventoryService::class)->confirm($location, $user, 'Teeth whitening');

        $decision = GrowthOpportunityDecision::query()->where('location_id', $location->getKey())
            ->where('subject_type', 'service')->first();

        $this->assertNotNull($decision);
        $this->assertTrue($decision->confirmsService());
    }

    public function test_declining_a_service_never_prepares_an_improvement(): void
    {
        [$location] = $this->scenario();

        $this->mock(GrowthActionBridge::class, fn (MockInterface $bridge) => $bridge
            ->shouldNotReceive('prepareService'));

        app(ServiceInventoryService::class)->decline($location, 'Teeth whitening');

        $decision = GrowthOpportunityDecision::query()->where('location_id', $location->getKey())
            ->where('subject_type', 'service')->first();

        $this->assertTrue($decision->declinesService());
    }

    /** @return array{0: Location, 1: User} */
    private function scenario(): array
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant);
        $this->giveTenantRole($tenant, $user, 'admin');
        $location = Location::factory()->create([
            'tenant_id' => $tenant->getKey(),
            'name' => 'Test Clinic',
            'bundle_team_id' => 'team-'.Str::uuid(),
            'google_account_id' => 'account-1',
            'google_location_id' => 'accounts/1/locations/2',
            'google_connection_status' => 'connected',
            'google_connected_at' => now(),
        ]);

        return [$location, $user];
    }
}
