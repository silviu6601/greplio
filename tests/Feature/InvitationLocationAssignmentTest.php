<?php

namespace Tests\Feature;

use App\Constants\InvitationStatus;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\Invitations\Pages\CreateInvitation;
use App\Models\Invitation;
use App\Models\Location;
use App\Models\LocationTeamAssignment;
use App\Models\LocationUserAssignment;
use App\Models\PendingInvitationLocationAssignment;
use App\Models\Team;
use App\Services\Greplio\Access\LocationAccessService;
use App\Services\TenantService;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Event;
use Livewire\Livewire;

class InvitationLocationAssignmentTest extends FeatureTest
{
    public function test_invite_form_stores_pending_location_assignments(): void
    {
        [$tenant, $inviter, $location] = $this->tenantInviteFixture([
            TenancyPermissionConstants::PERMISSION_INVITE_MEMBERS,
            TenancyPermissionConstants::PERMISSION_MANAGE_LOCATION_ASSIGNMENTS,
        ]);

        $this->actingAsDashboardUser($inviter, $tenant);
        Event::fake();

        Livewire::test(CreateInvitation::class)
            ->fillForm([
                'email' => 'new.manager@example.test',
                'role' => TenancyPermissionConstants::ROLE_USER,
                'greplio_location_ids' => [$location->id],
                'greplio_assignment_role' => LocationUserAssignment::ROLE_LOCATION_MANAGER,
                'greplio_receives_alerts' => true,
                'greplio_receives_tasks' => true,
                'greplio_receives_reports' => true,
                'greplio_is_primary' => true,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $invitation = Invitation::query()->where('email', 'new.manager@example.test')->firstOrFail();

        $this->assertDatabaseHas(PendingInvitationLocationAssignment::class, [
            'tenant_id' => $tenant->id,
            'invitation_id' => $invitation->id,
            'location_id' => $location->id,
            'assignment_role' => LocationUserAssignment::ROLE_LOCATION_MANAGER,
            'receives_reports' => true,
            'is_primary' => true,
        ]);
    }

    public function test_invite_acceptance_creates_location_user_assignments(): void
    {
        [$tenant, $inviter, $location] = $this->tenantInviteFixture();
        $invited = $this->createUser(attributes: ['email' => 'invitee@example.test']);
        $invitation = $this->pendingInvitation($tenant, $inviter, $invited->email);

        PendingInvitationLocationAssignment::query()->create([
            'tenant_id' => $tenant->id,
            'invitation_id' => $invitation->id,
            'location_id' => $location->id,
            'assignment_role' => LocationUserAssignment::ROLE_STAFF,
            'receives_alerts' => false,
            'receives_tasks' => true,
            'receives_reports' => true,
        ]);

        $this->assertTrue(app(TenantService::class)->acceptInvitation($invitation, $invited));

        $this->assertDatabaseHas(LocationUserAssignment::class, [
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'user_id' => $invited->id,
            'assignment_role' => LocationUserAssignment::ROLE_STAFF,
            'receives_alerts' => false,
            'receives_reports' => true,
            'created_by_user_id' => $inviter->id,
        ]);
    }

    public function test_invite_acceptance_does_not_duplicate_existing_assignment(): void
    {
        [$tenant, $inviter, $location] = $this->tenantInviteFixture();
        $invited = $this->createUser(attributes: ['email' => 'duplicate@example.test']);
        $invitation = $this->pendingInvitation($tenant, $inviter, $invited->email);

        $tenant->users()->attach($invited);
        LocationUserAssignment::query()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'user_id' => $invited->id,
            'assignment_role' => LocationUserAssignment::ROLE_STAFF,
        ]);
        $tenant->users()->detach($invited);

        PendingInvitationLocationAssignment::query()->create([
            'tenant_id' => $tenant->id,
            'invitation_id' => $invitation->id,
            'location_id' => $location->id,
            'assignment_role' => LocationUserAssignment::ROLE_LOCATION_MANAGER,
        ]);

        $this->assertTrue(app(TenantService::class)->acceptInvitation($invitation, $invited));

        $this->assertSame(1, LocationUserAssignment::query()
            ->where('tenant_id', $tenant->id)
            ->where('location_id', $location->id)
            ->where('user_id', $invited->id)
            ->count());
    }

    public function test_cross_tenant_pending_location_is_not_attached(): void
    {
        [$tenant, $inviter] = $this->tenantInviteFixture();
        $foreignLocation = Location::factory()->create();
        $invited = $this->createUser(attributes: ['email' => 'foreign-invitation@example.test']);
        $invitation = $this->pendingInvitation($tenant, $inviter, $invited->email);

        PendingInvitationLocationAssignment::query()->create([
            'tenant_id' => $tenant->id,
            'invitation_id' => $invitation->id,
            'location_id' => $foreignLocation->id,
        ]);

        $this->assertTrue(app(TenantService::class)->acceptInvitation($invitation, $invited));
        $this->assertDatabaseMissing(LocationUserAssignment::class, [
            'tenant_id' => $tenant->id,
            'location_id' => $foreignLocation->id,
            'user_id' => $invited->id,
        ]);
    }

    public function test_non_authorized_inviter_cannot_set_greplio_assignments(): void
    {
        [$tenant, $inviter, $location] = $this->tenantInviteFixture([
            TenancyPermissionConstants::PERMISSION_INVITE_MEMBERS,
        ]);

        $this->actingAsDashboardUser($inviter, $tenant);
        Event::fake();

        Livewire::test(CreateInvitation::class)
            ->fillForm([
                'email' => 'noaccess@example.test',
                'role' => TenancyPermissionConstants::ROLE_USER,
                'greplio_location_ids' => [$location->id],
                'greplio_assignment_role' => LocationUserAssignment::ROLE_LOCATION_MANAGER,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $invitation = Invitation::query()->where('email', 'noaccess@example.test')->firstOrFail();

        $this->assertDatabaseMissing(PendingInvitationLocationAssignment::class, [
            'tenant_id' => $tenant->id,
            'invitation_id' => $invitation->id,
            'location_id' => $location->id,
        ]);
    }

    public function test_invited_user_can_access_assigned_location_after_acceptance(): void
    {
        [$tenant, $inviter, $location] = $this->tenantInviteFixture();
        $invited = $this->createUser(attributes: ['email' => 'access@example.test']);
        $invitation = $this->pendingInvitation($tenant, $inviter, $invited->email);

        PendingInvitationLocationAssignment::query()->create([
            'tenant_id' => $tenant->id,
            'invitation_id' => $invitation->id,
            'location_id' => $location->id,
        ]);

        app(TenantService::class)->acceptInvitation($invitation, $invited);

        $this->assertTrue(app(LocationAccessService::class)->canAccessLocation($invited, $tenant, $location));
    }

    public function test_team_selection_is_applied_only_when_teams_are_enabled(): void
    {
        config(['app.teams_enabled' => true]);

        [$tenant, $inviter, $location] = $this->tenantInviteFixture();
        $team = Team::factory()->create(['tenant_id' => $tenant->id]);
        LocationTeamAssignment::query()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'team_id' => $team->id,
        ]);
        $invited = $this->createUser(attributes: ['email' => 'team-invite@example.test']);
        $invitation = $this->pendingInvitation($tenant, $inviter, $invited->email);

        PendingInvitationLocationAssignment::query()->create([
            'tenant_id' => $tenant->id,
            'invitation_id' => $invitation->id,
            'team_id' => $team->id,
            'assignment_role' => LocationUserAssignment::ROLE_REGIONAL_MANAGER,
        ]);

        app(TenantService::class)->acceptInvitation($invitation, $invited);

        $this->assertTrue(app(LocationAccessService::class)->canAccessLocation($invited, $tenant, $location));
    }

    public function test_assign_all_locations_does_not_create_fake_assignments(): void
    {
        [$tenant, $inviter, $location] = $this->tenantInviteFixture([
            TenancyPermissionConstants::PERMISSION_INVITE_MEMBERS,
            TenancyPermissionConstants::PERMISSION_MANAGE_LOCATION_ASSIGNMENTS,
        ]);

        $this->actingAsDashboardUser($inviter, $tenant);
        Event::fake();

        Livewire::test(CreateInvitation::class)
            ->fillForm([
                'email' => 'all@example.test',
                'role' => TenancyPermissionConstants::ROLE_USER,
                'greplio_assign_all_locations' => true,
                'greplio_location_ids' => [$location->id],
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $invitation = Invitation::query()->where('email', 'all@example.test')->firstOrFail();

        $this->assertDatabaseMissing(PendingInvitationLocationAssignment::class, [
            'tenant_id' => $tenant->id,
            'invitation_id' => $invitation->id,
            'location_id' => $location->id,
        ]);
    }

    private function tenantInviteFixture(array $permissions = [
        TenancyPermissionConstants::PERMISSION_INVITE_MEMBERS,
        TenancyPermissionConstants::PERMISSION_MANAGE_LOCATION_ASSIGNMENTS,
    ]): array
    {
        $tenant = $this->createTenant();
        $inviter = $this->createUser($tenant, $permissions);
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        return [$tenant, $inviter, $location];
    }

    private function pendingInvitation($tenant, $inviter, string $email): Invitation
    {
        return Invitation::factory()->create([
            'tenant_id' => $tenant->id,
            'user_id' => $inviter->id,
            'email' => $email,
            'status' => InvitationStatus::PENDING->value,
            'role' => TenancyPermissionConstants::ROLE_USER,
        ]);
    }

    private function actingAsDashboardUser($user, $tenant): void
    {
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);
    }

    public function test_invite_form_has_location_access_helper_text(): void
    {
        [$tenant, $inviter] = $this->tenantInviteFixture([
            TenancyPermissionConstants::PERMISSION_INVITE_MEMBERS,
            TenancyPermissionConstants::PERMISSION_MANAGE_LOCATION_ASSIGNMENTS,
        ]);

        $this->actingAsDashboardUser($inviter, $tenant);
        Event::fake();

        Livewire::test(CreateInvitation::class)
            ->assertSee('Greplio location access')
            ->assertSee('Assigned staff will only see tasks and notifications for selected locations')
            ->assertSee('Staff Schedules');
    }

    public function test_invite_form_still_supports_location_multi_select(): void
    {
        [$tenant, $inviter, $location] = $this->tenantInviteFixture([
            TenancyPermissionConstants::PERMISSION_INVITE_MEMBERS,
            TenancyPermissionConstants::PERMISSION_MANAGE_LOCATION_ASSIGNMENTS,
        ]);

        $this->actingAsDashboardUser($inviter, $tenant);
        Event::fake();

        Livewire::test(CreateInvitation::class)
            ->assertFormFieldExists('greplio_location_ids');
    }

    public function test_invite_form_has_workspace_role_label(): void
    {
        [$tenant, $inviter] = $this->tenantInviteFixture([
            TenancyPermissionConstants::PERMISSION_INVITE_MEMBERS,
            TenancyPermissionConstants::PERMISSION_MANAGE_LOCATION_ASSIGNMENTS,
        ]);

        $this->actingAsDashboardUser($inviter, $tenant);
        Event::fake();

        Livewire::test(CreateInvitation::class)
            ->assertSee('Workspace role')
            ->assertSee('Controls general Greplio workspace permissions');
    }

    public function test_invite_form_has_location_access_level_label(): void
    {
        [$tenant, $inviter] = $this->tenantInviteFixture([
            TenancyPermissionConstants::PERMISSION_INVITE_MEMBERS,
            TenancyPermissionConstants::PERMISSION_MANAGE_LOCATION_ASSIGNMENTS,
        ]);

        $this->actingAsDashboardUser($inviter, $tenant);
        Event::fake();

        Livewire::test(CreateInvitation::class)
            ->assertSee('Location access level')
            ->assertSee('Controls what this user can do for the selected locations only');
    }

    public function test_invite_form_has_subtitle(): void
    {
        [$tenant, $inviter] = $this->tenantInviteFixture([
            TenancyPermissionConstants::PERMISSION_INVITE_MEMBERS,
        ]);

        $this->actingAsDashboardUser($inviter, $tenant);
        Event::fake();

        Livewire::test(CreateInvitation::class)
            ->assertSee('Invite a team member');
    }

    public function test_invite_form_has_how_it_works(): void
    {
        [$tenant, $inviter] = $this->tenantInviteFixture([
            TenancyPermissionConstants::PERMISSION_INVITE_MEMBERS,
        ]);

        $this->actingAsDashboardUser($inviter, $tenant);
        Event::fake();

        Livewire::test(CreateInvitation::class)
            ->assertSee('How it works?');
    }
}
