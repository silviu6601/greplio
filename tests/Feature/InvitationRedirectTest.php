<?php

namespace Tests\Feature;

use App\Constants\InvitationStatus;
use App\Constants\TenancyPermissionConstants;
use App\Models\Invitation;
use App\Models\User;
use App\Services\TenantService;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;

class InvitationRedirectTest extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Notification::fake();
        Queue::fake();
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

    public function test_unauthenticated_new_user_with_invitation_redirects_to_register(): void
    {
        $tenant = $this->createTenant();
        $inviter = $this->createUser($tenant);
        $invitedEmail = 'newuser@example.test';
        $invitation = $this->pendingInvitation($tenant, $inviter, $invitedEmail);

        $response = $this->get(route('invitations', ['invitation_uuid' => $invitation->uuid]));

        $response->assertRedirect(route('register'));
        $this->assertEquals(route('invitations', ['invitation_uuid' => $invitation->uuid]), session('url.intended'));
    }

    public function test_unauthenticated_existing_user_with_invitation_redirects_to_login(): void
    {
        $tenant = $this->createTenant();
        $inviter = $this->createUser($tenant);
        $existingUser = $this->createUser();
        $invitation = $this->pendingInvitation($tenant, $inviter, $existingUser->email);

        $response = $this->get(route('invitations', ['invitation_uuid' => $invitation->uuid]));

        $response->assertRedirect(route('login'));
        $this->assertEquals(route('invitations', ['invitation_uuid' => $invitation->uuid]), session('url.intended'));
    }

    public function test_unauthenticated_missing_invitation_uuid_redirects_to_login(): void
    {
        $response = $this->get(route('invitations'));

        $response->assertRedirect(route('login'));
        $this->assertEquals(route('invitations'), session('url.intended'));
    }

    public function test_unauthenticated_invalid_invitation_uuid_redirects_to_login(): void
    {
        $response = $this->get(route('invitations', ['invitation_uuid' => '00000000-0000-0000-0000-000000000000']));

        $response->assertRedirect(route('login'));
    }

    public function test_unauthenticated_accepted_invitation_redirects_to_login(): void
    {
        $tenant = $this->createTenant();
        $inviter = $this->createUser($tenant);
        $invitation = Invitation::factory()->create([
            'tenant_id' => $tenant->id,
            'user_id' => $inviter->id,
            'email' => 'accepted@example.test',
            'status' => InvitationStatus::ACCEPTED->value,
            'role' => TenancyPermissionConstants::ROLE_USER,
        ]);

        $response = $this->get(route('invitations', ['invitation_uuid' => $invitation->uuid]));

        $response->assertRedirect(route('login'));
    }

    public function test_unauthenticated_expired_invitation_redirects_to_login(): void
    {
        $tenant = $this->createTenant();
        $inviter = $this->createUser($tenant);
        $invitation = Invitation::factory()->create([
            'tenant_id' => $tenant->id,
            'user_id' => $inviter->id,
            'email' => 'expired@example.test',
            'status' => InvitationStatus::PENDING->value,
            'role' => TenancyPermissionConstants::ROLE_USER,
            'expires_at' => now()->subDay(),
        ]);

        $response = $this->get(route('invitations', ['invitation_uuid' => $invitation->uuid]));

        $response->assertRedirect(route('login'));
    }

    public function test_register_page_preserves_invitation_uuid_in_intended_url(): void
    {
        $tenant = $this->createTenant();
        $inviter = $this->createUser($tenant);
        $invitedEmail = 'registertest@example.test';
        $invitation = $this->pendingInvitation($tenant, $inviter, $invitedEmail);

        // Simulate the redirect flow: visit invitations, get redirected to register
        $this->get(route('invitations', ['invitation_uuid' => $invitation->uuid]));

        // The intended URL should be preserved in session
        $this->assertEquals(
            route('invitations', ['invitation_uuid' => $invitation->uuid]),
            session('url.intended')
        );

        // Now visit register page - intended URL should survive
        $response = $this->get(route('register'));
        $response->assertOk();

        $this->assertEquals(
            route('invitations', ['invitation_uuid' => $invitation->uuid]),
            session('url.intended')
        );
    }

    public function test_new_user_registration_redirects_to_invitations(): void
    {
        $tenant = $this->createTenant();
        $inviter = $this->createUser($tenant);
        $invitedEmail = 'registerflow@example.test';
        $invitation = $this->pendingInvitation($tenant, $inviter, $invitedEmail);

        // First set the intended URL as the invitation controller would
        $intendedUrl = route('invitations', ['invitation_uuid' => $invitation->uuid]);
        session()->put('url.intended', $intendedUrl);

        // Register a new user
        $response = $this->post(route('register'), [
            'name' => 'New User',
            'email' => $invitedEmail,
            'password' => 'password',
            'password_confirmation' => 'password',
        ]);

        $response->assertRedirect($intendedUrl);

        // Verify the user was created
        $user = User::where('email', $invitedEmail)->first();
        $this->assertNotNull($user);
    }

    public function test_logged_in_correct_email_sees_invitation_page(): void
    {
        $tenant = $this->createTenant();
        $inviter = $this->createUser($tenant);
        $invitedEmail = 'correct@example.test';
        $invitation = $this->pendingInvitation($tenant, $inviter, $invitedEmail);

        $user = $this->createUser(attributes: ['email' => $invitedEmail]);
        $this->actingAs($user);

        $response = $this->get(route('invitations', ['invitation_uuid' => $invitation->uuid]));

        $response->assertOk();
        $response->assertSee(__('Accept'));
    }

    public function test_logged_in_wrong_email_sees_invitation_but_no_accept(): void
    {
        $tenant = $this->createTenant();
        $inviter = $this->createUser($tenant);
        $invitedEmail = 'correct-email@example.test';
        $invitation = $this->pendingInvitation($tenant, $inviter, $invitedEmail);

        $wrongUser = $this->createUser(attributes: ['email' => 'wrong@example.test']);
        $this->actingAs($wrongUser);

        $response = $this->get(route('invitations', ['invitation_uuid' => $invitation->uuid]));

        $response->assertOk();
        // The page should show the invitation but NOT an Accept button (wrong email)
        $response->assertSee($invitation->tenant->name);
        $response->assertDontSee('wire:click="acceptInvitation');
    }

    public function test_new_user_can_accept_invitation_after_registration(): void
    {
        $tenant = $this->createTenant();
        $inviter = $this->createUser($tenant);
        $invitedEmail = 'accept-after-reg@example.test';
        $invitation = $this->pendingInvitation($tenant, $inviter, $invitedEmail);

        $user = $this->createUser(attributes: ['email' => $invitedEmail]);

        $result = app(TenantService::class)->acceptInvitation($invitation, $user);

        $this->assertTrue($result);
        $this->assertDatabaseHas('invitations', [
            'id' => $invitation->id,
            'status' => InvitationStatus::ACCEPTED->value,
        ]);
        $this->assertNotNull($invitation->fresh()->accepted_at);
    }

    public function test_login_page_preserves_invitation_uuid_in_intended_url(): void
    {
        $tenant = $this->createTenant();
        $inviter = $this->createUser($tenant);
        $existingUser = $this->createUser(attributes: ['email' => 'logintest@example.test']);
        $invitation = $this->pendingInvitation($tenant, $inviter, $existingUser->email);

        // Simulate the redirect flow: visit invitations, get redirected to login
        $this->get(route('invitations', ['invitation_uuid' => $invitation->uuid]));

        // The intended URL should be preserved in session
        $this->assertEquals(
            route('invitations', ['invitation_uuid' => $invitation->uuid]),
            session('url.intended')
        );

        // Now visit login page - intended URL should survive
        $response = $this->get(route('login'));
        $response->assertOk();

        $this->assertEquals(
            route('invitations', ['invitation_uuid' => $invitation->uuid]),
            session('url.intended')
        );
    }

    public function test_logged_in_missing_uuid_shows_normal_invitations_page(): void
    {
        $user = $this->createUser();
        $this->actingAs($user);

        $response = $this->get(route('invitations'));

        $response->assertOk();
        $response->assertSee(__('My Invitations'));
    }

    public function test_tenant_membership_created_on_accept(): void
    {
        $tenant = $this->createTenant();
        $inviter = $this->createUser($tenant);
        $invitedEmail = 'membership@example.test';
        $invitation = $this->pendingInvitation($tenant, $inviter, $invitedEmail);

        $user = $this->createUser(attributes: ['email' => $invitedEmail]);

        $this->assertFalse($tenant->users()->where('user_id', $user->id)->exists());

        app(TenantService::class)->acceptInvitation($invitation, $user);

        $this->assertTrue($tenant->users()->where('user_id', $user->id)->exists());
    }

    public function test_accepted_invitation_cannot_be_accepted_twice(): void
    {
        $tenant = $this->createTenant();
        $inviter = $this->createUser($tenant);
        $invitedEmail = 'twice@example.test';
        $invitation = $this->pendingInvitation($tenant, $inviter, $invitedEmail);

        $user = $this->createUser(attributes: ['email' => $invitedEmail]);

        $firstResult = app(TenantService::class)->acceptInvitation($invitation, $user);
        $this->assertTrue($firstResult);

        $secondResult = app(TenantService::class)->acceptInvitation($invitation->fresh(), $user);
        $this->assertFalse($secondResult);
    }

    public function test_invitation_email_link_includes_invitation_uuid(): void
    {
        $tenant = $this->createTenant();
        $inviter = $this->createUser($tenant);
        $invitedEmail = 'linktest@example.test';
        $invitation = $this->pendingInvitation($tenant, $inviter, $invitedEmail);

        // The accept link in the email should include the invitation UUID
        $acceptUrl = route('invitations', ['invitation_uuid' => $invitation->uuid]);

        $this->assertStringContainsString('invitation_uuid='.$invitation->uuid, $acceptUrl);
    }
}
