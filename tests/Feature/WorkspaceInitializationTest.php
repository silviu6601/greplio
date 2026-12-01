<?php

namespace Tests\Feature;

use App\Constants\InvitationStatus;
use App\Constants\LocationAccessLevel;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Pages\Dashboard;
use App\Models\Invitation;
use App\Models\Location;
use App\Models\Tenant;
use App\Models\User;
use App\Services\LocationAccessService;
use App\Services\TenantPermissionService;
use App\Services\TenantService;
use Filament\Facades\Filament;
use Illuminate\Support\Str;

class WorkspaceInitializationTest extends FeatureTest
{
    public function test_real_registration_creates_a_default_admin_workspace(): void
    {
        config()->set('app.create_tenant_on_user_registration', true);
        config()->set('app.otp_login_enabled', false);

        $email = 'owner-'.Str::uuid().'@example.test';

        $this->post(route('register'), [
            'name' => 'New Business Owner',
            'email' => $email,
            'password' => 'password123',
            'password_confirmation' => 'password123',
        ])->assertRedirect();

        $user = User::query()->where('email', $email)->firstOrFail();
        $tenant = $user->tenants()->sole();
        $membership = $user->tenants()->whereKey($tenant->id)->firstOrFail();
        $permissionService = app(TenantPermissionService::class);

        $this->assertSame($user->id, $tenant->created_by);
        $this->assertTrue((bool) $membership->pivot->is_default);
        $this->assertFalse((bool) $user->is_admin);
        $this->assertSame(
            [TenancyPermissionConstants::ROLE_ADMIN],
            $membership->pivot->roles()->pluck('name')->all(),
        );

        foreach ([
            TenancyPermissionConstants::PERMISSION_CREATE_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_VIEW_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_UPDATE_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_DELETE_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_MANAGE_LOCATION_IDENTITIES,
            TenancyPermissionConstants::PERMISSION_MANAGE_LOCATION_ASSIGNMENTS,
            TenancyPermissionConstants::PERMISSION_INVITE_MEMBERS,
            TenancyPermissionConstants::PERMISSION_MANAGE_TEAM,
            TenancyPermissionConstants::PERMISSION_UPDATE_TENANT_SETTINGS,
        ] as $permission) {
            $this->assertTrue($permissionService->tenantUserHasPermissionTo($tenant, $user, $permission));
        }

        $this->actingAs($user);

        $this->get(Dashboard::getUrl(
            [],
            true,
            'dashboard',
            tenant: $tenant,
        ))->assertSuccessful()->assertSee(__('Connect Google Business Profile'));
    }

    public function test_registration_with_a_pending_invitation_does_not_create_a_second_owner_workspace(): void
    {
        config()->set('app.create_tenant_on_user_registration', true);
        config()->set('app.otp_login_enabled', false);

        $tenant = $this->createTenant();
        $inviter = $this->createUser($tenant);
        $email = 'invited-'.Str::uuid().'@example.test';

        Invitation::factory()->create([
            'tenant_id' => $tenant->id,
            'user_id' => $inviter->id,
            'email' => $email,
            'role' => TenancyPermissionConstants::ROLE_LOCATION_MANAGER,
            'status' => InvitationStatus::PENDING->value,
        ]);

        $this->post(route('register'), [
            'name' => 'Invited Manager',
            'email' => $email,
            'password' => 'password123',
            'password_confirmation' => 'password123',
        ])->assertRedirect();

        $user = User::query()->where('email', $email)->firstOrFail();

        $this->assertSame(0, $user->tenants()->count());
    }

    public function test_invited_location_manager_and_viewer_receive_only_their_role_permissions(): void
    {
        $tenant = $this->createTenant();
        $inviter = $this->createUser($tenant);
        $permissionService = app(TenantPermissionService::class);
        $tenantService = app(TenantService::class);

        $manager = $this->createUser();
        $managerInvitation = Invitation::factory()->create([
            'tenant_id' => $tenant->id,
            'user_id' => $inviter->id,
            'email' => $manager->email,
            'role' => TenancyPermissionConstants::ROLE_LOCATION_MANAGER,
            'status' => InvitationStatus::PENDING->value,
        ]);

        $viewer = $this->createUser();
        $viewerInvitation = Invitation::factory()->create([
            'tenant_id' => $tenant->id,
            'user_id' => $inviter->id,
            'email' => $viewer->email,
            'role' => TenancyPermissionConstants::ROLE_STAFF_USER,
            'status' => InvitationStatus::PENDING->value,
        ]);

        $this->assertTrue($tenantService->acceptInvitation($managerInvitation, $manager));
        $this->assertTrue($tenantService->acceptInvitation($viewerInvitation, $viewer));

        $this->assertTrue($permissionService->tenantUserHasPermissionTo(
            $tenant,
            $manager,
            TenancyPermissionConstants::PERMISSION_UPDATE_LOCATIONS,
        ));
        $this->assertFalse($permissionService->tenantUserHasPermissionTo(
            $tenant,
            $manager,
            TenancyPermissionConstants::PERMISSION_CREATE_LOCATIONS,
        ));
        $this->assertTrue($permissionService->tenantUserHasPermissionTo(
            $tenant,
            $viewer,
            TenancyPermissionConstants::PERMISSION_VIEW_LOCATIONS,
        ));
        $this->assertFalse($permissionService->tenantUserHasPermissionTo(
            $tenant,
            $viewer,
            TenancyPermissionConstants::PERMISSION_UPDATE_LOCATIONS,
        ));

        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        app(LocationAccessService::class)->assign(
            $viewer,
            $location,
            LocationAccessLevel::VIEWER,
        );

        $this->actingAs($viewer);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);

        $this->get(Dashboard::getUrl(
            [],
            true,
            'dashboard',
            tenant: $tenant,
        ))->assertSuccessful()
            ->assertDontSee(__('Manage access'))
            ->assertDontSee(__('Remove location'));
    }

    public function test_false_permission_cache_is_cleared_after_owner_role_repair(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant);
        $permissionService = app(TenantPermissionService::class);

        $this->assertFalse($permissionService->tenantUserHasPermissionTo(
            $tenant,
            $user,
            TenancyPermissionConstants::PERMISSION_CREATE_LOCATIONS,
        ));

        $this->giveTenantRole($tenant, $user, TenancyPermissionConstants::ROLE_ADMIN);

        $this->assertTrue($permissionService->tenantUserHasPermissionTo(
            $tenant,
            $user,
            TenancyPermissionConstants::PERMISSION_CREATE_LOCATIONS,
        ));
    }

    public function test_legacy_single_member_workspace_role_migration_repairs_owner_permissions(): void
    {
        $tenant = Tenant::factory()->create(['created_by' => null]);
        $user = User::factory()->create();
        $tenant->users()->attach($user, ['is_default' => true]);

        $membership = $tenant->users()->whereKey($user->id)->firstOrFail()->pivot;
        $this->assertFalse($membership->roles()->exists());

        $migration = require database_path('migrations/2026_11_30_125854_repair_orphaned_single_member_workspace_roles.php');
        $migration->up();

        $membership = $tenant->users()->whereKey($user->id)->firstOrFail()->pivot;

        $this->assertTrue($membership->hasRole(TenancyPermissionConstants::ROLE_ADMIN));
        $this->assertTrue(app(TenantPermissionService::class)->tenantUserHasPermissionTo(
            $tenant,
            $user,
            TenancyPermissionConstants::PERMISSION_CREATE_LOCATIONS,
        ));
    }

    public function test_created_by_owner_role_migration_repairs_a_missing_owner_role(): void
    {
        $user = User::factory()->create();
        $tenant = Tenant::factory()->create(['created_by' => $user->id]);
        $tenant->users()->attach($user, ['is_default' => true]);

        $membership = $tenant->users()->whereKey($user->id)->firstOrFail()->pivot;
        $this->assertFalse($membership->roles()->exists());

        $migration = require database_path('migrations/2026_11_30_125633_repair_missing_workspace_owner_roles.php');
        $migration->up();

        $membership = $tenant->users()->whereKey($user->id)->firstOrFail()->pivot;

        $this->assertTrue($membership->hasRole(TenancyPermissionConstants::ROLE_ADMIN));
    }
}
