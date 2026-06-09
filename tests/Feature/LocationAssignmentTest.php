<?php

namespace Tests\Feature;

use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\Locations\Pages\EditLocation;
use App\Filament\Dashboard\Resources\Locations\RelationManagers\TeamAssignmentsRelationManager;
use App\Filament\Dashboard\Resources\Locations\RelationManagers\UserAssignmentsRelationManager;
use App\Models\Location;
use App\Models\LocationTeamAssignment;
use App\Models\LocationUserAssignment;
use App\Models\Team;
use Filament\Facades\Filament;
use Illuminate\Database\QueryException;
use InvalidArgumentException;
use Livewire\Livewire;

class LocationAssignmentTest extends FeatureTest
{
    public function test_cannot_assign_user_from_tenant_a_to_location_in_tenant_b(): void
    {
        $tenantA = $this->createTenant();
        $tenantB = $this->createTenant();
        $user = $this->createUser($tenantA);
        $location = Location::factory()->create([
            'tenant_id' => $tenantB->id,
        ]);

        $this->expectException(InvalidArgumentException::class);

        LocationUserAssignment::query()->create([
            'tenant_id' => $tenantA->id,
            'location_id' => $location->id,
            'user_id' => $user->id,
        ]);
    }

    public function test_cannot_assign_location_from_tenant_a_to_user_in_tenant_b(): void
    {
        $tenantA = $this->createTenant();
        $tenantB = $this->createTenant();
        $user = $this->createUser($tenantB);
        $location = Location::factory()->create([
            'tenant_id' => $tenantA->id,
        ]);

        $this->expectException(InvalidArgumentException::class);

        LocationUserAssignment::query()->create([
            'tenant_id' => $tenantA->id,
            'location_id' => $location->id,
            'user_id' => $user->id,
        ]);
    }

    public function test_assignment_unique_constraint_prevents_duplicate_same_user_location(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant);
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
        ]);

        LocationUserAssignment::query()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'user_id' => $user->id,
        ]);

        $this->expectException(QueryException::class);

        LocationUserAssignment::query()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'user_id' => $user->id,
        ]);
    }

    public function test_direct_assignment_does_not_change_tenant_membership_or_subscription_state(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant);
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
        ]);

        $tenantUserCount = $tenant->users()->count();
        $tenantSubscriptionCount = $tenant->subscriptions()->count();

        LocationUserAssignment::query()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'user_id' => $user->id,
        ]);

        $this->assertSame($tenantUserCount, $tenant->users()->count());
        $this->assertSame($tenantSubscriptionCount, $tenant->subscriptions()->count());
        $this->assertFalse($user->isAdmin());
    }

    public function test_team_from_another_tenant_cannot_be_assigned(): void
    {
        config(['app.teams_enabled' => true]);

        $tenantA = $this->createTenant();
        $tenantB = $this->createTenant();
        $location = Location::factory()->create([
            'tenant_id' => $tenantA->id,
        ]);
        $team = Team::factory()->create([
            'tenant_id' => $tenantB->id,
        ]);

        $this->expectException(InvalidArgumentException::class);

        LocationTeamAssignment::query()->create([
            'tenant_id' => $tenantA->id,
            'location_id' => $location->id,
            'team_id' => $team->id,
        ]);
    }

    public function test_location_edit_ui_shows_assignment_managers_for_authorized_user(): void
    {
        config(['app.teams_enabled' => true]);

        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_MANAGE_LOCATION_ASSIGNMENTS,
        ]);
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
        ]);
        $assignedUser = $this->createUser($tenant, attributes: [
            'name' => 'Assigned Member',
        ]);
        $team = Team::factory()->create([
            'tenant_id' => $tenant->id,
            'name' => 'North Region',
        ]);

        LocationUserAssignment::query()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'user_id' => $assignedUser->id,
            'assignment_role' => LocationUserAssignment::ROLE_LOCATION_MANAGER,
        ]);
        LocationTeamAssignment::query()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'team_id' => $team->id,
            'assignment_role' => LocationUserAssignment::ROLE_REGIONAL_MANAGER,
        ]);

        $this->actingAs($user);
        $this->setDashboardTenant($tenant);

        Livewire::test(UserAssignmentsRelationManager::class, [
            'ownerRecord' => $location,
            'pageClass' => EditLocation::class,
        ])
            ->assertSee('Assigned Team Members')
            ->assertSee('Assigned Member')
            ->assertSee('Location Manager');

        Livewire::test(TeamAssignmentsRelationManager::class, [
            'ownerRecord' => $location,
            'pageClass' => EditLocation::class,
        ])
            ->assertSee('Assigned Teams')
            ->assertSee('North Region')
            ->assertSee('Regional Manager');
    }

    private function setDashboardTenant($tenant): void
    {
        Filament::setCurrentPanel(
            Filament::getPanel('dashboard'),
        );

        Filament::setTenant($tenant);
    }
}
