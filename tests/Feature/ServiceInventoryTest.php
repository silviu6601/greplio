<?php

namespace Tests\Feature;

use App\Models\BusinessAction;
use App\Models\GrowthOpportunity;
use App\Models\GrowthOpportunityDecision;
use App\Models\Location;
use App\Models\ProfileSnapshot;
use App\Models\User;
use App\Services\BusinessTwin\ServiceInventoryService;
use App\Services\ProfileOptimization\GrowthActionBridge;
use App\Services\Prospects\GrowthOpportunityEngine;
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

    public function test_a_google_catalogue_suggestion_without_a_persisted_opportunity_is_still_counted(): void
    {
        [$location] = $this->scenario();
        ProfileSnapshot::factory()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->getKey(),
            'provider' => 'bundle_social',
            'status' => 'completed',
            'normalized' => [
                'service_items' => [],
                'primary_category' => [
                    'name' => 'categories/gcid:dentist',
                    'serviceTypes' => [
                        ['serviceTypeId' => 'st:teeth_whitening', 'displayName' => 'Teeth Whitening'],
                    ],
                ],
            ],
        ]);

        $this->assertSame(1, app(ServiceInventoryService::class)->cataloguePendingCount($location, []));
    }

    public function test_equivalent_service_wordings_share_one_suggestion(): void
    {
        [$location] = $this->scenario();
        $this->opportunity($location, 'Endodontic Treatment');
        $this->opportunity($location, 'Tratamentul Endodontic');

        $suggested = app(ServiceInventoryService::class)->sections($location)['suggested'];

        $this->assertCount(1, $suggested);
        $names = [$suggested->first()['name'], ...($suggested->first()['alternate_names'] ?? [])];
        $this->assertContains('Endodontic Treatment', $names);
        $this->assertContains('Tratamentul Endodontic', $names);
    }

    public function test_a_declined_service_does_not_reappear_through_an_equivalent_wording(): void
    {
        [$location] = $this->scenario();
        $this->opportunity($location, 'Endodontic Treatment');
        app(ServiceInventoryService::class)->decline($location, 'Endodontic Treatment');
        $this->opportunity($location, 'Tratamentul Endodontic');

        $suggested = app(ServiceInventoryService::class)->sections($location)['suggested'];

        $this->assertSame(0, $suggested->count());
    }

    private function opportunity(Location $location, string $offering): GrowthOpportunity
    {
        return GrowthOpportunity::query()->create([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->getKey(),
            'scope_key' => 'location:'.$location->getKey(),
            'business_key' => 'location:'.$location->getKey(),
            'opportunity_key' => 'service:'.Str::slug($offering),
            'type' => GrowthOpportunityEngine::TYPE_UNCONFIRMED_SERVICE,
            'offering' => $offering,
            'title' => 'Do you offer '.$offering.'?',
            'summary' => 'Found in searches.',
            'why_it_matters' => 'Customers search for it.',
            'evidence' => ['source' => 'new search'],
            'score' => 50,
            'score_breakdown' => [],
            'priority' => 'high',
            'lifecycle_state' => 'detected',
            'detected_at' => now(),
            'evidence_freshness_at' => now(),
        ]);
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
            'search_language' => 'ro',
        ]);

        return [$location, $user];
    }
}
