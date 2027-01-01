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
use App\Services\GoogleBusiness\BundleSocialClient;
use App\Services\GoogleBusiness\BundleSocialException;
use App\Services\LocationAccessService;
use App\Services\ProfileOptimization\GoogleProfileReadService;
use App\Services\ProfileOptimization\GrowthActionBridge;
use App\Services\ProfileOptimization\ProfileChangeExecutionService;
use App\Services\ProfileOptimization\ProfileExecutionAuthorizationService;
use App\Services\ProfileOptimization\ProfileOptimizationException;
use App\Services\ProfileOptimization\ServiceDescriptionDrafter;
use Illuminate\Support\Str;
use LogicException;
use Mockery\MockInterface;

class ProfileChangeExecutionProviderTest extends FeatureTest
{
    public function test_successful_write_is_verified_only_after_a_matching_provider_read_back(): void
    {
        config()->set('services.profile_optimization.public_write_enabled', true);
        [$location, $manager, $action] = $this->approvedServiceAction();
        $current = $this->serviceSnapshot($location, ['Drain Cleaning', 'Emergency Plumbing']);
        $readBack = $this->serviceSnapshot($location, ['Drain Cleaning', 'Emergency Plumbing', 'Water Heater Repair']);

        $this->mock(BundleSocialClient::class, function (MockInterface $mock): void {
            $mock->shouldReceive('updateGoogleBusinessServiceList')->once()->andReturn([]);
        });
        $this->mock(GoogleProfileReadService::class, function (MockInterface $mock) use ($current, $readBack): void {
            $mock->shouldReceive('refresh')->twice()->andReturn($current, $readBack);
        });

        $executed = app(ProfileChangeExecutionService::class)->execute($action);

        $this->assertSame('applied_verified', $executed->status);
        $this->assertSame('applied_verified', $executed->execution_status);
        $this->assertNotNull($executed->verified_at);
    }

    public function test_a_successful_patch_without_read_back_match_waits_for_google_review(): void
    {
        config()->set('services.profile_optimization.public_write_enabled', true);
        [$location, $manager, $action] = $this->approvedServiceAction();
        $current = $this->serviceSnapshot($location, ['Drain Cleaning', 'Emergency Plumbing']);
        $unchanged = $this->serviceSnapshot($location, ['Drain Cleaning', 'Emergency Plumbing']);

        $this->mock(BundleSocialClient::class, function (MockInterface $mock): void {
            $mock->shouldReceive('updateGoogleBusinessServiceList')->once()->andReturn([]);
        });
        $this->mock(GoogleProfileReadService::class, function (MockInterface $mock) use ($current, $unchanged): void {
            $mock->shouldReceive('refresh')->twice()->andReturn($current, $unchanged);
        });

        $executed = app(ProfileChangeExecutionService::class)->execute($action);

        $this->assertSame('submitted_awaiting_google_review', $executed->status);
        $this->assertSame('submitted_awaiting_google_review', $executed->execution_status);
        $this->assertNull($executed->verified_at);
    }

    public function test_provider_rejection_never_marks_the_change_verified(): void
    {
        config()->set('services.profile_optimization.public_write_enabled', true);
        [$location, $manager, $action] = $this->approvedServiceAction();
        $current = $this->serviceSnapshot($location, ['Drain Cleaning', 'Emergency Plumbing']);

        $this->mock(BundleSocialClient::class, function (MockInterface $mock): void {
            $mock->shouldReceive('updateGoogleBusinessServiceList')->once()
                ->andThrow(new BundleSocialException(400, 'Google rejected the change.'));
        });
        $this->mock(GoogleProfileReadService::class, function (MockInterface $mock) use ($current): void {
            $mock->shouldReceive('refresh')->twice()->andReturn($current, $current);
        });

        $executed = app(ProfileChangeExecutionService::class)->execute($action);

        $this->assertSame('failed', $executed->status);
        $this->assertSame('reconciliation_required', $executed->failure_code);
        $this->assertNull($executed->verified_at);
    }

    public function test_timeout_reads_provider_state_before_failing_and_never_retries_blindly(): void
    {
        config()->set('services.profile_optimization.public_write_enabled', true);
        [$location, $manager, $action] = $this->approvedServiceAction();
        $current = $this->serviceSnapshot($location, ['Drain Cleaning', 'Emergency Plumbing']);

        $this->mock(BundleSocialClient::class, function (MockInterface $mock): void {
            $mock->shouldReceive('updateGoogleBusinessServiceList')->once()
                ->andThrow(new BundleSocialException(null, 'Google connection is unavailable right now.'));
        });
        $this->mock(GoogleProfileReadService::class, function (MockInterface $mock) use ($current): void {
            $mock->shouldReceive('refresh')->twice()->andReturn($current, $current);
        });

        $executed = app(ProfileChangeExecutionService::class)->execute($action);

        $this->assertSame('failed', $executed->status);
        $this->assertSame('reconciliation_required', $executed->failure_code);
        $this->assertNull($executed->verified_at);
    }

    public function test_stale_provider_state_blocks_execution_and_preserves_newer_information(): void
    {
        config()->set('services.profile_optimization.public_write_enabled', true);
        [$location, $manager, $action] = $this->approvedServiceAction();
        $changed = $this->serviceSnapshot($location, ['Drain Cleaning', 'Emergency Plumbing', 'AC Repair']);

        $this->mock(BundleSocialClient::class, function (MockInterface $mock): void {
            $mock->shouldNotReceive('updateGoogleBusinessServiceList');
        });
        $this->mock(GoogleProfileReadService::class, function (MockInterface $mock) use ($changed): void {
            $mock->shouldReceive('refresh')->once()->andReturn($changed);
        });

        $executed = app(ProfileChangeExecutionService::class)->execute($action);

        $this->assertSame('failed', $executed->status);
        $this->assertSame('stale_proposal', $executed->failure_code);
        $this->assertNull($executed->verified_at);
    }

    public function test_unsupported_service_list_capability_is_rejected_before_any_write(): void
    {
        config()->set('services.profile_optimization.public_write_enabled', true);
        [$location, $manager, $action] = $this->approvedServiceAction();
        $location->profileSnapshots()->update(['capability_matrix->service_list_editable' => 'unsupported']);

        $this->mock(BundleSocialClient::class, function (MockInterface $mock): void {
            $mock->shouldNotReceive('updateGoogleBusinessServiceList');
        });

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Provider capability [service_list_editable] is not confirmed.');

        app(ProfileChangeExecutionService::class)->execute($action->refresh());
    }

    public function test_duplicate_execution_after_verification_is_rejected(): void
    {
        config()->set('services.profile_optimization.public_write_enabled', true);
        [$location, $manager, $action] = $this->approvedServiceAction();
        $current = $this->serviceSnapshot($location, ['Drain Cleaning', 'Emergency Plumbing']);
        $readBack = $this->serviceSnapshot($location, ['Drain Cleaning', 'Emergency Plumbing', 'Water Heater Repair']);

        $this->mock(BundleSocialClient::class, function (MockInterface $mock): void {
            $mock->shouldReceive('updateGoogleBusinessServiceList')->once()->andReturn([]);
        });
        $this->mock(GoogleProfileReadService::class, function (MockInterface $mock) use ($current, $readBack): void {
            $mock->shouldReceive('refresh')->twice()->andReturn($current, $readBack);
        });

        $executed = app(ProfileChangeExecutionService::class)->execute($action);
        $this->assertSame('applied_verified', $executed->status);

        $this->expectException(ProfileOptimizationException::class);
        $this->expectExceptionMessage('Specific, current customer authorization is required before execution.');

        app(ProfileChangeExecutionService::class)->execute($executed);
    }

    public function test_verified_execution_refreshes_the_business_twin_fact_and_completes_the_opportunity(): void
    {
        config()->set('services.profile_optimization.public_write_enabled', true);
        [$location, $manager, $action] = $this->approvedServiceAction();
        $current = $this->serviceSnapshot($location, ['Drain Cleaning', 'Emergency Plumbing']);
        $readBack = $this->serviceSnapshot($location, ['Drain Cleaning', 'Emergency Plumbing', 'Water Heater Repair']);

        $this->mock(BundleSocialClient::class, function (MockInterface $mock): void {
            $mock->shouldReceive('updateGoogleBusinessServiceList')->once()->andReturn([]);
        });
        $this->mock(GoogleProfileReadService::class, function (MockInterface $mock) use ($current, $readBack): void {
            $mock->shouldReceive('refresh')->twice()->andReturn($current, $readBack);
        });

        app(ProfileChangeExecutionService::class)->execute($action);

        $fact = BusinessFact::query()->whereBelongsTo($location)->where('key', 'services')->current()->firstOrFail();
        $this->assertSame(BusinessFact::VERIFIED_PROVIDER, $fact->source_type);
        $this->assertNotNull($fact->verified_at);
        $this->assertSame(
            'completed',
            GrowthOpportunity::query()->findOrFail($action->growth_opportunity_id)->lifecycle_state,
        );
        $this->assertNotNull(GrowthOpportunity::query()->findOrFail($action->growth_opportunity_id)->superseded_at);
    }

    /**
     * @return array{0: Location, 1: User, 2: BusinessAction}
     */
    private function approvedServiceAction(): array
    {
        $tenant = $this->createTenant();
        $manager = $this->createUser($tenant);
        $this->giveTenantRole($tenant, $manager, 'admin');
        $location = Location::factory()->create([
            'tenant_id' => $tenant->getKey(),
            'name' => 'Radiant Plumbing',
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
        $this->serviceSnapshot($location, ['Drain Cleaning', 'Emergency Plumbing']);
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
            'value' => ['name' => 'categories/gcid:plumber', 'displayName' => 'Plumber'],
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
            ->shouldReceive('draft')->once()->andReturn(null));

        $action = app(GrowthActionBridge::class)->prepareService($location, $manager, $opportunity);
        app(ProfileExecutionAuthorizationService::class)->approve($action, $manager);
        $action->forceFill(['status' => 'approved', 'execution_status' => 'approved'])->save();

        return [$location, $manager, $action->refresh()];
    }

    /**
     * @param  array<int, string>  $services
     */
    private function serviceSnapshot(Location $location, array $services): ProfileSnapshot
    {
        return ProfileSnapshot::factory()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->getKey(),
            'provider' => 'bundle_social',
            'status' => 'completed',
            'normalized' => [
                'business_name' => $location->name,
                'primary_category' => ['name' => 'categories/gcid:plumber', 'displayName' => 'Plumber'],
                'address' => ['regionCode' => 'US'],
                'service_items' => array_map(
                    fn (string $name): array => ['freeFormServiceItem' => ['category' => 'categories/gcid:plumber', 'label' => ['displayName' => $name]]],
                    $services,
                ),
            ],
            'capability_matrix' => ['service_list_editable' => 'available'],
            'expires_at' => now()->addDay(),
            'captured_at' => now(),
        ]);
    }
}
