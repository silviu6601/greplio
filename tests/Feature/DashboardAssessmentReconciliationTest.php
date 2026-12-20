<?php

namespace Tests\Feature;

use App\Constants\LocationAccessLevel;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Pages\Dashboard;
use App\Models\BusinessAiState;
use App\Models\Location;
use App\Models\ProfileAudit;
use App\Models\ProfileSnapshot;
use App\Models\Tenant;
use App\Services\LocationAccessService;
use Filament\Facades\Filament;
use Livewire\Livewire;

class DashboardAssessmentReconciliationTest extends FeatureTest
{
    public function test_failed_assessment_shows_ready_review_when_a_completed_profile_audit_exists(): void
    {
        [$tenant, $location] = $this->dashboardFixture();

        BusinessAiState::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'assessment_status' => 'failed',
        ]);
        $snapshot = ProfileSnapshot::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
        ]);
        ProfileAudit::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'authorized_snapshot_id' => $snapshot->id,
            'status' => 'completed',
        ]);

        Livewire::test(Dashboard::class)
            ->assertSee('Your latest review is ready.')
            ->assertDontSee("I couldn't finish my review yet.");
    }

    public function test_failed_assessment_without_completed_profile_audit_keeps_retry_state(): void
    {
        [$tenant, $location] = $this->dashboardFixture();

        BusinessAiState::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'assessment_status' => 'failed',
        ]);

        Livewire::test(Dashboard::class)
            ->assertSee("I couldn't finish my review yet.")
            ->assertSee('Try my review again')
            ->assertDontSee('Your latest review is ready.');
    }

    /**
     * @return array{0: Tenant, 1: Location}
     */
    private function dashboardFixture(): array
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant);
        $this->giveTenantRole($tenant, $user, TenancyPermissionConstants::ROLE_ADMIN);
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);

        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => 'Reconciled Repair Co.',
            'google_connection_status' => 'connected',
        ]);
        app(LocationAccessService::class)->assign($user, $location, LocationAccessLevel::MANAGER);

        return [$tenant, $location];
    }
}
