<?php

namespace Tests\Feature;

use App\Constants\InvitationStatus;
use App\Constants\TenancyPermissionConstants;
use App\Events\Tenant\UserInvitedToTenant;
use App\Filament\Dashboard\Pages\Members;
use App\Filament\Dashboard\Pages\StaffTasks;
use App\Filament\Dashboard\Resources\AlertNotificationPreferences\AlertNotificationPreferenceResource;
use App\Filament\Dashboard\Resources\AlertNotificationPreferences\Pages\ListAlertNotificationPreferences;
use App\Filament\Dashboard\Resources\Invitations\InvitationResource;
use App\Filament\Dashboard\Resources\Invitations\Pages\ListInvitations;
use App\Filament\Dashboard\Resources\ReputationTasks\ReputationTaskResource;
use App\Filament\Dashboard\Resources\StaffWorkingSchedules\StaffWorkingScheduleResource;
use App\Models\Invitation;
use App\Models\Tenant;
use App\Models\User;
use App\Services\TenantPermissionService;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Livewire\Livewire;

/**
 * Team sidebar restore — Members, Invitations, Staff Tasks, Working Hours and
 * Notifications are customer destinations in that order, and the invitations
 * page uses the canonical invitation workflow only.
 */
class GreplioTeamSidebarRestoreTest extends FeatureTest
{
    public function test_team_destinations_are_registered_in_the_customer_order(): void
    {
        $expected = [
            Members::class => 'Members',
            InvitationResource::class => 'Invitations',
            /* Step 37C — Staff Tasks is the workload page; the record list stays reachable. */
            StaffTasks::class => 'Staff Tasks',
            StaffWorkingScheduleResource::class => 'Working Hours',
            AlertNotificationPreferenceResource::class => 'Notifications',
        ];

        $previousSort = 0;

        foreach ($expected as $class => $label) {
            $this->assertTrue($class::shouldRegisterNavigation(), $class.' must be a Team destination.');
            $this->assertSame('Team', $class::getNavigationGroup(), $class.' navigation group');
            $this->assertSame($label, $class::getNavigationLabel(), $class.' navigation label');

            $sort = $class::getNavigationSort();
            $this->assertGreaterThan($previousSort, $sort, $class.' must follow the previous Team item.');
            $previousSort = $sort;
        }
    }

    public function test_notifications_and_working_hours_leave_settings(): void
    {
        $this->assertSame('Team', AlertNotificationPreferenceResource::getNavigationGroup());
        $this->assertSame('Team', StaffWorkingScheduleResource::getNavigationGroup());
        $this->assertNotSame('Notification Preferences', AlertNotificationPreferenceResource::getNavigationLabel());
        $this->assertNotSame('Staff Schedules', StaffWorkingScheduleResource::getNavigationLabel());
    }

    public function test_team_deep_links_keep_working(): void
    {
        [$tenant, $admin] = $this->tenantWithAdmin();
        $this->act($tenant, $admin);

        foreach ([
            Members::getUrl([], true, 'dashboard', tenant: $tenant),
            InvitationResource::getUrl('index', [], true, 'dashboard', tenant: $tenant),
            StaffTasks::getUrl([], true, 'dashboard', tenant: $tenant),
            ReputationTaskResource::getUrl('index', [], true, 'dashboard', tenant: $tenant),
            StaffWorkingScheduleResource::getUrl('index', [], true, 'dashboard', tenant: $tenant),
            AlertNotificationPreferenceResource::getUrl('index', [], true, 'dashboard', tenant: $tenant),
        ] as $url) {
            $this->get($url)->assertSuccessful();
        }
    }

    public function test_members_page_lists_people_and_links_to_invitations_without_managing_them(): void
    {
        [$tenant, $admin] = $this->tenantWithAdmin();
        $this->invitation($tenant, $admin, ['email' => 'pending@example.test']);
        $this->invitation($tenant, $admin, ['email' => 'expired@example.test', 'expires_at' => now()->subDay()]);
        $this->act($tenant, $admin);

        Livewire::test(Members::class)
            ->assertOk()
            ->assertSee('Invite member')
            ->assertSee('View invitations')
            ->assertSee('1 invitation pending')
            /* Invitation management belongs to the Invitations page only. */
            ->assertDontSee('Resend invitation')
            ->assertDontSee('Revoke invitation')
            ->assertDontSee($this->expiredToken);
    }

    public function test_invitations_page_shows_all_invitations_with_pending_first(): void
    {
        [$tenant, $admin] = $this->tenantWithAdmin();
        $pending = $this->invitation($tenant, $admin, ['email' => 'pending@example.test']);
        $accepted = $this->invitation($tenant, $admin, [
            'email' => 'accepted@example.test',
            'status' => InvitationStatus::ACCEPTED->value,
            'accepted_at' => now()->subDay(),
        ]);
        $expired = $this->invitation($tenant, $admin, ['email' => 'expired@example.test', 'expires_at' => now()->subDay()]);

        [$foreignTenant, $foreignAdmin] = $this->tenantWithAdmin();
        $foreign = $this->invitation($foreignTenant, $foreignAdmin, ['email' => 'foreign@example.test']);

        $this->act($tenant, $admin);

        Livewire::test(ListInvitations::class)
            ->assertOk()
            /* Step 37B — the page opens on All so it is never empty, pending first. */
            ->assertCanSeeTableRecords([$pending, $expired, $accepted], inOrder: false)
            ->assertCanSeeTableRecords([$pending, $expired, $accepted])
            ->assertCanNotSeeTableRecords([$foreign])
            ->assertSee('Pending')
            ->assertSee('Expired')
            ->assertSee('Accepted')
            ->assertDontSee($pending->token)
            ->assertDontSee('Expires At')
            ->filterTable('status', InvitationResource::STATUS_FILTER_ACTIVE)
            ->assertCanSeeTableRecords([$pending])
            ->assertCanNotSeeTableRecords([$expired, $accepted, $foreign])
            ->filterTable('status', InvitationResource::STATUS_FILTER_EXPIRED)
            ->assertCanSeeTableRecords([$expired])
            ->assertCanNotSeeTableRecords([$pending, $foreign])
            ->assertSee('Expired')
            ->filterTable('status', InvitationResource::STATUS_FILTER_ACCEPTED)
            ->assertCanSeeTableRecords([$accepted])
            ->assertCanNotSeeTableRecords([$pending, $expired, $foreign]);
    }

    public function test_invitation_row_actions_match_the_lifecycle(): void
    {
        [$tenant, $admin] = $this->tenantWithAdmin();
        $pending = $this->invitation($tenant, $admin, ['email' => 'pending@example.test']);
        $expired = $this->invitation($tenant, $admin, ['email' => 'expired@example.test', 'expires_at' => now()->subDay()]);
        $this->act($tenant, $admin);

        $this->assertTrue(InvitationResource::isActive($pending));
        $this->assertFalse(InvitationResource::isExpired($pending));
        $this->assertSame('Pending', InvitationResource::statusLabel($pending));

        $this->assertFalse(InvitationResource::isActive($expired));
        $this->assertTrue(InvitationResource::isExpired($expired));
        $this->assertSame('Expired', InvitationResource::statusLabel($expired));

        /* The shared link is the same one the invitation email contains. */
        $this->assertSame(
            route('invitations', ['invitation_uuid' => $pending->uuid]),
            InvitationResource::invitationUrl($pending),
        );

        /* Live invitations can be resent and their link copied; expired ones need a new invite. */
        Livewire::test(ListInvitations::class)
            ->filterTable('status', InvitationResource::STATUS_FILTER_ACTIVE)
            ->assertTableActionVisible('resendInvitation', $pending)
            ->assertTableActionVisible('copyInvitationLink', $pending)
            ->assertTableActionHidden('inviteAgain', $pending)
            ->filterTable('status', InvitationResource::STATUS_FILTER_EXPIRED)
            ->assertTableActionHidden('resendInvitation', $expired)
            ->assertTableActionHidden('copyInvitationLink', $expired)
            ->assertTableActionVisible('inviteAgain', $expired)
            /* Step 37C — an expired link is already dead; only live invitations can be revoked. */
            ->assertTableActionHidden('delete', $expired);
    }

    public function test_notifications_page_stays_reachable_for_team_members(): void
    {
        [$tenant, $admin] = $this->tenantWithAdmin();
        $this->act($tenant, $admin);

        Livewire::test(ListAlertNotificationPreferences::class)->assertOk();
    }

    /**
     * @return array{0: Tenant, 1: User}
     */
    private function tenantWithAdmin(): array
    {
        $tenant = $this->createTenant();
        $admin = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_INVITE_MEMBERS,
            TenancyPermissionConstants::PERMISSION_MANAGE_LOCATION_ASSIGNMENTS,
        ]);
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $admin, TenancyPermissionConstants::ROLE_ADMIN);

        return [$tenant, $admin];
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function invitation(Tenant $tenant, User $inviter, array $attributes = []): Invitation
    {
        $token = Str::random(32);

        if ($attributes['expires_at'] ?? false) {
            $this->expiredToken = $token;
        }

        return Invitation::query()->create($attributes + [
            'uuid' => (string) Str::uuid(),
            'token' => $token,
            'tenant_id' => $tenant->id,
            'user_id' => $inviter->id,
            'status' => InvitationStatus::PENDING->value,
            'role' => TenancyPermissionConstants::ROLE_USER,
            'expires_at' => now()->addDays(7),
        ]);
    }

    private string $expiredToken = '';

    private function act(Tenant $tenant, User $user): void
    {
        Event::fake([UserInvitedToTenant::class]);

        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);
    }
}
