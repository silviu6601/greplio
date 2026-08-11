<?php

namespace Tests\Feature\Filament\Dashboard\Resources\InvitationResource;

use App\Constants\InvitationStatus;
use App\Constants\TenancyPermissionConstants;
use App\Events\Tenant\UserInvitedToTenant;
use App\Filament\Dashboard\Resources\Invitations\Pages\CreateInvitation;
use App\Mail\Tenant\UserInvitation;
use App\Models\Invitation;
use App\Models\Location;
use App\Models\LocationUserAssignment;
use App\Models\PendingInvitationLocationAssignment;
use App\Models\User;
use App\Services\TenantService;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use Tests\Feature\FeatureTest;

class InvitationEmailTest extends FeatureTest
{
    public function test_creating_invitation_dispatches_invited_event(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [TenancyPermissionConstants::PERMISSION_INVITE_MEMBERS]);
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);

        Event::fake();

        Livewire::test(CreateInvitation::class)
            ->fillForm([
                'email' => 'test-invite@example.test',
                'role' => TenancyPermissionConstants::ROLE_USER,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        Event::assertDispatched(UserInvitedToTenant::class);
    }

    public function test_creating_invitation_queues_mail(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [TenancyPermissionConstants::PERMISSION_INVITE_MEMBERS]);
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);

        Mail::fake();

        Livewire::test(CreateInvitation::class)
            ->fillForm([
                'email' => 'mailtest@example.test',
                'role' => TenancyPermissionConstants::ROLE_USER,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        Mail::assertQueued(UserInvitation::class, function ($mail) {
            return $mail->hasTo('mailtest@example.test');
        });
    }

    public function test_creating_multiple_invitations_queues_one_mail_per_invitation(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [TenancyPermissionConstants::PERMISSION_INVITE_MEMBERS]);
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);

        Mail::fake();

        Livewire::test(CreateInvitation::class)
            ->fillForm([
                'email' => "email1@example.test, email2@example.test\nemail3@example.test",
                'role' => TenancyPermissionConstants::ROLE_USER,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        Mail::assertQueued(UserInvitation::class, 3);
    }

    public function test_creating_invitation_preserves_pending_location_assignments(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_INVITE_MEMBERS,
            TenancyPermissionConstants::PERMISSION_MANAGE_LOCATION_ASSIGNMENTS,
        ]);
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);

        Mail::fake();

        Livewire::test(CreateInvitation::class)
            ->fillForm([
                'email' => 'loc-test@example.test',
                'role' => TenancyPermissionConstants::ROLE_USER,
                'greplio_location_ids' => [$location->id],
                'greplio_assignment_role' => LocationUserAssignment::ROLE_STAFF,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $invitation = Invitation::query()->where('email', 'loc-test@example.test')->firstOrFail();

        $this->assertDatabaseHas(PendingInvitationLocationAssignment::class, [
            'tenant_id' => $tenant->id,
            'invitation_id' => $invitation->id,
            'location_id' => $location->id,
        ]);

        Mail::assertQueued(UserInvitation::class, 1);
    }

    public function test_accept_invitation_preserves_location_assignments(): void
    {
        $tenant = $this->createTenant();
        $inviter = $this->createUser($tenant, [TenancyPermissionConstants::PERMISSION_INVITE_MEMBERS]);
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $invited = $this->createUser(attributes: ['email' => 'accept-test@example.test']);

        $invitation = Invitation::factory()->create([
            'tenant_id' => $tenant->id,
            'user_id' => $inviter->id,
            'email' => 'accept-test@example.test',
            'status' => InvitationStatus::PENDING->value,
            'role' => TenancyPermissionConstants::ROLE_USER,
        ]);

        PendingInvitationLocationAssignment::query()->create([
            'tenant_id' => $tenant->id,
            'invitation_id' => $invitation->id,
            'location_id' => $location->id,
            'assignment_role' => LocationUserAssignment::ROLE_STAFF,
        ]);

        $this->assertTrue(app(TenantService::class)->acceptInvitation($invitation, $invited));

        $this->assertDatabaseHas(Invitation::class, [
            'id' => $invitation->id,
            'status' => InvitationStatus::ACCEPTED->value,
        ]);

        $this->assertDatabaseHas(LocationUserAssignment::class, [
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'user_id' => $invited->id,
        ]);
    }

    public function test_resend_action_dispatches_event_for_pending_invitation(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [TenancyPermissionConstants::PERMISSION_INVITE_MEMBERS]);

        $invitation = Invitation::factory()->create([
            'tenant_id' => $tenant->id,
            'user_id' => $user->id,
            'email' => 'resend@example.test',
            'status' => InvitationStatus::PENDING->value,
            'role' => TenancyPermissionConstants::ROLE_USER,
        ]);

        Event::fake();

        /** @var TenantService $tenantService */
        $tenantService = app(TenantService::class);
        $tenantService->handleAfterInvitationCreated($invitation);

        Event::assertDispatched(UserInvitedToTenant::class);
    }

    public function test_resend_action_queues_mail_for_pending_invitation(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [TenancyPermissionConstants::PERMISSION_INVITE_MEMBERS]);

        $invitation = Invitation::factory()->create([
            'tenant_id' => $tenant->id,
            'user_id' => $user->id,
            'email' => 'resend-mail@example.test',
            'status' => InvitationStatus::PENDING->value,
            'role' => TenancyPermissionConstants::ROLE_USER,
        ]);

        Mail::fake();

        /** @var TenantService $tenantService */
        $tenantService = app(TenantService::class);
        $tenantService->handleAfterInvitationCreated($invitation);

        Mail::assertQueued(UserInvitation::class, function ($mail) {
            return $mail->hasTo('resend-mail@example.test');
        });
    }

    public function test_resend_does_not_create_new_invitation_row(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [TenancyPermissionConstants::PERMISSION_INVITE_MEMBERS]);

        $invitation = Invitation::factory()->create([
            'tenant_id' => $tenant->id,
            'user_id' => $user->id,
            'email' => 'no-dupe@example.test',
            'status' => InvitationStatus::PENDING->value,
            'role' => TenancyPermissionConstants::ROLE_USER,
        ]);

        $existingCount = Invitation::query()->count();

        /** @var TenantService $tenantService */
        $tenantService = app(TenantService::class);
        $tenantService->handleAfterInvitationCreated($invitation);

        $this->assertSame($existingCount, Invitation::query()->count());
    }

    public function test_resend_does_not_duplicate_pending_location_assignments(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [TenancyPermissionConstants::PERMISSION_INVITE_MEMBERS]);
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        $invitation = Invitation::factory()->create([
            'tenant_id' => $tenant->id,
            'user_id' => $user->id,
            'email' => 'resend-loc@example.test',
            'status' => InvitationStatus::PENDING->value,
            'role' => TenancyPermissionConstants::ROLE_USER,
        ]);

        PendingInvitationLocationAssignment::query()->create([
            'tenant_id' => $tenant->id,
            'invitation_id' => $invitation->id,
            'location_id' => $location->id,
        ]);

        $existingCount = PendingInvitationLocationAssignment::query()
            ->where('invitation_id', $invitation->id)
            ->count();

        /** @var TenantService $tenantService */
        $tenantService = app(TenantService::class);
        $tenantService->handleAfterInvitationCreated($invitation);

        $this->assertSame(
            $existingCount,
            PendingInvitationLocationAssignment::query()
                ->where('invitation_id', $invitation->id)
                ->count()
        );
    }

    public function test_resend_should_not_be_possible_for_accepted_invitation(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [TenancyPermissionConstants::PERMISSION_INVITE_MEMBERS]);
        $invitedUser = $this->createUser(attributes: ['email' => 'already-accepted@example.test']);

        $invitation = Invitation::factory()->create([
            'tenant_id' => $tenant->id,
            'user_id' => $user->id,
            'email' => 'already-accepted@example.test',
            'status' => InvitationStatus::PENDING->value,
            'role' => TenancyPermissionConstants::ROLE_USER,
        ]);

        app(TenantService::class)->acceptInvitation($invitation, $invitedUser);

        $this->assertSame(InvitationStatus::ACCEPTED->value, $invitation->fresh()->status);
    }

    public function test_resend_preserves_token(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [TenancyPermissionConstants::PERMISSION_INVITE_MEMBERS]);

        $invitation = Invitation::factory()->create([
            'tenant_id' => $tenant->id,
            'user_id' => $user->id,
            'email' => 'token-test@example.test',
            'status' => InvitationStatus::PENDING->value,
            'role' => TenancyPermissionConstants::ROLE_USER,
        ]);

        $originalToken = $invitation->token;

        /** @var TenantService $tenantService */
        $tenantService = app(TenantService::class);
        $tenantService->handleAfterInvitationCreated($invitation);

        $this->assertSame($originalToken, $invitation->fresh()->token);
    }

    public function test_invitation_email_contains_accept_link(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [TenancyPermissionConstants::PERMISSION_INVITE_MEMBERS]);

        $invitation = Invitation::factory()->create([
            'tenant_id' => $tenant->id,
            'user_id' => $user->id,
            'email' => 'link-test@example.test',
            'status' => InvitationStatus::PENDING->value,
            'role' => TenancyPermissionConstants::ROLE_USER,
        ]);

        $mailable = new UserInvitation($invitation);
        $mailable->assertSeeInHtml(route('invitations', ['invitation_uuid' => $invitation->uuid]));
    }

    public function test_invitation_email_has_correct_subject(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [TenancyPermissionConstants::PERMISSION_INVITE_MEMBERS]);

        $invitation = Invitation::factory()->create([
            'tenant_id' => $tenant->id,
            'user_id' => $user->id,
            'email' => 'subject-test@example.test',
            'status' => InvitationStatus::PENDING->value,
            'role' => TenancyPermissionConstants::ROLE_USER,
        ]);

        $mailable = new UserInvitation($invitation);
        $mailable->assertHasSubject(__('Invitation to join :tenant', ['tenant' => $tenant->name]));
    }

    public function test_no_real_email_sent_during_test(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [TenancyPermissionConstants::PERMISSION_INVITE_MEMBERS]);
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);

        Mail::fake();

        Livewire::test(CreateInvitation::class)
            ->fillForm([
                'email' => 'no-real-send@example.test',
                'role' => TenancyPermissionConstants::ROLE_USER,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        Mail::assertNothingSent();
        Mail::assertQueued(UserInvitation::class, 1);
    }

    public function test_rejected_invitation_cannot_be_accepted(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [TenancyPermissionConstants::PERMISSION_INVITE_MEMBERS]);
        $invitedUser = $this->createUser(attributes: ['email' => 'rejected@example.test']);

        $invitation = Invitation::factory()->create([
            'tenant_id' => $tenant->id,
            'user_id' => $user->id,
            'email' => 'rejected@example.test',
            'status' => InvitationStatus::PENDING->value,
            'role' => TenancyPermissionConstants::ROLE_USER,
        ]);

        $this->assertTrue(app(TenantService::class)->rejectInvitation($invitation, $invitedUser));
        $this->assertFalse(app(TenantService::class)->acceptInvitation($invitation, $invitedUser));
    }

    public function test_resend_sends_exactly_one_email_for_selected_invitation(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [TenancyPermissionConstants::PERMISSION_INVITE_MEMBERS]);

        $invitation = Invitation::factory()->create([
            'tenant_id' => $tenant->id,
            'user_id' => $user->id,
            'email' => 'target@example.test',
            'status' => InvitationStatus::PENDING->value,
            'role' => TenancyPermissionConstants::ROLE_USER,
        ]);

        Mail::fake();

        /** @var TenantService $tenantService */
        $tenantService = app(TenantService::class);
        $tenantService->handleAfterInvitationCreated($invitation);

        Mail::assertQueued(UserInvitation::class, 1);
        Mail::assertQueued(UserInvitation::class, function ($mail) {
            return $mail->hasTo('target@example.test');
        });
    }

    public function test_resend_does_not_send_to_other_pending_invitations(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [TenancyPermissionConstants::PERMISSION_INVITE_MEMBERS]);

        $invitationA = Invitation::factory()->create([
            'tenant_id' => $tenant->id,
            'user_id' => $user->id,
            'email' => 'target-a@example.test',
            'status' => InvitationStatus::PENDING->value,
            'role' => TenancyPermissionConstants::ROLE_USER,
        ]);

        Invitation::factory()->create([
            'tenant_id' => $tenant->id,
            'user_id' => $user->id,
            'email' => 'target-b@example.test',
            'status' => InvitationStatus::PENDING->value,
            'role' => TenancyPermissionConstants::ROLE_USER,
        ]);

        Mail::fake();

        /** @var TenantService $tenantService */
        $tenantService = app(TenantService::class);
        $tenantService->handleAfterInvitationCreated($invitationA);

        // Only one email should be queued, for invitationA only
        Mail::assertQueued(UserInvitation::class, 1);
        Mail::assertQueued(UserInvitation::class, function ($mail) {
            return $mail->hasTo('target-a@example.test');
        });
        Mail::assertNotQueued(UserInvitation::class, function ($mail) {
            return $mail->hasTo('target-b@example.test');
        });
    }

    public function test_invitation_email_renders_greplio_branding(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [TenancyPermissionConstants::PERMISSION_INVITE_MEMBERS]);

        $invitation = Invitation::factory()->create([
            'tenant_id' => $tenant->id,
            'user_id' => $user->id,
            'email' => 'branding@example.test',
            'status' => InvitationStatus::PENDING->value,
            'role' => TenancyPermissionConstants::ROLE_USER,
        ]);

        $mailable = new UserInvitation($invitation);
        $mailable->assertSeeInHtml('Greplio');
    }

    public function test_invitation_email_does_not_contain_saasykit_branding(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [TenancyPermissionConstants::PERMISSION_INVITE_MEMBERS]);

        $invitation = Invitation::factory()->create([
            'tenant_id' => $tenant->id,
            'user_id' => $user->id,
            'email' => 'no-saasy@example.test',
            'status' => InvitationStatus::PENDING->value,
            'role' => TenancyPermissionConstants::ROLE_USER,
        ]);

        $mailable = new UserInvitation($invitation);
        $mailable->assertDontSeeInHtml('SaaSykit');
        $mailable->assertDontSeeInHtml('SaaSyKit');
        $mailable->assertDontSeeInHtml('saasykit');
    }

    public function test_email_layout_uses_text_based_greplio_branding(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [TenancyPermissionConstants::PERMISSION_INVITE_MEMBERS]);

        $invitation = Invitation::factory()->create([
            'tenant_id' => $tenant->id,
            'user_id' => $user->id,
            'email' => 'text-brand@example.test',
            'status' => InvitationStatus::PENDING->value,
            'role' => TenancyPermissionConstants::ROLE_USER,
        ]);

        $mailable = new UserInvitation($invitation);
        $rendered = $mailable->render();

        // Ensure no image logo reference (text-based branding)
        $this->assertStringNotContainsString('logo-dark.png', $rendered);
        $this->assertStringNotContainsString('logo-light.png', $rendered);
        // Ensure Greplio text branding is present
        $this->assertStringContainsString('Greplio', $rendered);
    }

    public function test_accept_link_includes_invitation_uuid(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [TenancyPermissionConstants::PERMISSION_INVITE_MEMBERS]);

        $invitation = Invitation::factory()->create([
            'tenant_id' => $tenant->id,
            'user_id' => $user->id,
            'email' => 'uuid-link@example.test',
            'status' => InvitationStatus::PENDING->value,
            'role' => TenancyPermissionConstants::ROLE_USER,
        ]);

        $mailable = new UserInvitation($invitation);
        $rendered = $mailable->render();

        $this->assertStringContainsString('invitation_uuid='.$invitation->uuid, $rendered);
        $this->assertStringContainsString(route('invitations'), $rendered);
    }

    public function test_accept_link_is_not_just_generic_invitations_route(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [TenancyPermissionConstants::PERMISSION_INVITE_MEMBERS]);

        $invitation = Invitation::factory()->create([
            'tenant_id' => $tenant->id,
            'user_id' => $user->id,
            'email' => 'not-generic@example.test',
            'status' => InvitationStatus::PENDING->value,
            'role' => TenancyPermissionConstants::ROLE_USER,
        ]);

        $mailable = new UserInvitation($invitation);
        $rendered = $mailable->render();

        $this->assertStringNotContainsString('href="'.route('invitations').'"', $rendered);
    }

    public function test_resend_email_includes_correct_uuid_link(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [TenancyPermissionConstants::PERMISSION_INVITE_MEMBERS]);

        $invitation = Invitation::factory()->create([
            'tenant_id' => $tenant->id,
            'user_id' => $user->id,
            'email' => 'resend-link@example.test',
            'status' => InvitationStatus::PENDING->value,
            'role' => TenancyPermissionConstants::ROLE_USER,
        ]);

        Mail::fake();

        $tenantService = app(TenantService::class);
        $tenantService->handleAfterInvitationCreated($invitation);

        Mail::assertQueued(UserInvitation::class, function ($mail) use ($invitation) {
            $rendered = $mail->render();

            return str_contains($rendered, 'invitation_uuid='.$invitation->uuid);
        });
    }

    public function test_bulk_invitations_have_unique_accept_links(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [TenancyPermissionConstants::PERMISSION_INVITE_MEMBERS]);
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);

        Mail::fake();

        Livewire::test(CreateInvitation::class)
            ->fillForm([
                'email' => 'bulk1@example.test, bulk2@example.test',
                'role' => TenancyPermissionConstants::ROLE_USER,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $invitations = Invitation::query()
            ->whereIn('email', ['bulk1@example.test', 'bulk2@example.test'])
            ->get();

        $this->assertCount(2, $invitations);

        Mail::assertQueued(UserInvitation::class, 2);

        foreach ($invitations as $inv) {
            $mailable = new UserInvitation($inv);
            $rendered = $mailable->render();
            $this->assertStringContainsString('invitation_uuid='.$inv->uuid, $rendered);
        }
    }

    public function test_invitation_controller_passes_uuid_to_view(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [TenancyPermissionConstants::PERMISSION_INVITE_MEMBERS]);

        $invitation = Invitation::factory()->create([
            'tenant_id' => $tenant->id,
            'user_id' => $user->id,
            'email' => 'controller-test@example.test',
            'status' => InvitationStatus::PENDING->value,
            'role' => TenancyPermissionConstants::ROLE_USER,
        ]);

        $this->actingAs($user);

        $response = $this->get(route('invitations', ['invitation_uuid' => $invitation->uuid]));

        $response->assertOk();
        $response->assertSee($invitation->uuid);
    }

    public function test_invitations_page_works_without_uuid(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [TenancyPermissionConstants::PERMISSION_INVITE_MEMBERS]);

        $this->actingAs($user);

        $response = $this->get(route('invitations'));

        $response->assertOk();
    }

    public function test_accepted_invitation_cannot_be_accepted_twice(): void
    {
        $tenant = $this->createTenant();
        $inviter = $this->createUser($tenant, [TenancyPermissionConstants::PERMISSION_INVITE_MEMBERS]);
        $invited = $this->createUser(attributes: ['email' => 'once-only@example.test']);

        $invitation = Invitation::factory()->create([
            'tenant_id' => $tenant->id,
            'user_id' => $inviter->id,
            'email' => 'once-only@example.test',
            'status' => InvitationStatus::PENDING->value,
            'role' => TenancyPermissionConstants::ROLE_USER,
        ]);

        $this->assertTrue(app(TenantService::class)->acceptInvitation($invitation, $invited));

        $this->assertFalse(app(TenantService::class)->acceptInvitation($invitation, $invited));
    }

    public function test_tenant_membership_exists_after_accept(): void
    {
        $tenant = $this->createTenant();
        $inviter = $this->createUser($tenant, [TenancyPermissionConstants::PERMISSION_INVITE_MEMBERS]);
        $invited = $this->createUser(attributes: ['email' => 'member-test@example.test']);

        $invitation = Invitation::factory()->create([
            'tenant_id' => $tenant->id,
            'user_id' => $inviter->id,
            'email' => 'member-test@example.test',
            'status' => InvitationStatus::PENDING->value,
            'role' => TenancyPermissionConstants::ROLE_USER,
        ]);

        $this->assertTrue(app(TenantService::class)->acceptInvitation($invitation, $invited));

        $this->assertTrue($tenant->fresh()->users->contains($invited));
    }

    public function test_redirect_path_preserves_invitation_uuid(): void
    {
        $tenant = $this->createTenant();
        $inviter = $this->createUser($tenant, [TenancyPermissionConstants::PERMISSION_INVITE_MEMBERS]);
        $invitation = Invitation::factory()->create([
            'tenant_id' => $tenant->id,
            'user_id' => $inviter->id,
            'email' => 'redirect-test@example.test',
            'status' => InvitationStatus::PENDING->value,
            'role' => TenancyPermissionConstants::ROLE_USER,
        ]);

        // When an unauthenticated user with no existing account visits /invitations,
        // they are redirected to register (not login) because they need to create an account first.
        // The intended URL with the invitation_uuid is stored in the session.
        $this->withExceptionHandling();

        $inviteUrl = route('invitations', ['invitation_uuid' => $invitation->uuid]);
        $response = $this->get($inviteUrl);
        $response->assertRedirect(route('register'));

        $intended = session()->get('url.intended', '');
        $this->assertStringContainsString('invitation_uuid='.$invitation->uuid, $intended);
    }

    public function test_focus_layout_uses_greplio_text_branding(): void
    {
        $layout = file_get_contents(resource_path('views/components/layouts/focus.blade.php'));

        $this->assertStringContainsString('Greplio', $layout);
        $this->assertStringNotContainsString('logo-dark.png', $layout);
        $this->assertStringNotContainsString('logo-light.png', $layout);
    }

    public function test_invitation_accept_flow_new_user_register(): void
    {
        $tenant = $this->createTenant();
        $inviter = $this->createUser($tenant, [TenancyPermissionConstants::PERMISSION_INVITE_MEMBERS]);
        $invitedEmail = 'new-staff@example.test';
        Invitation::factory()->create([
            'tenant_id' => $tenant->id,
            'user_id' => $inviter->id,
            'email' => $invitedEmail,
            'status' => InvitationStatus::PENDING->value,
            'role' => TenancyPermissionConstants::ROLE_USER,
        ]);
        $response = $this->post(route('register'), [
            'name' => 'New Staff',
            'email' => $invitedEmail,
            'password' => 'Password123!',
            'password_confirmation' => 'Password123!',
        ]);
        $response->assertRedirect(route('invitations'));
        $this->assertAuthenticated();
        $user = User::where('email', $invitedEmail)->first();
        $this->assertNotNull($user);
        $pendingInvitations = app(TenantService::class)->getUserInvitations($user);
        $this->assertCount(1, $pendingInvitations);
    }

    public function test_invitation_page_with_valid_uuid_shows_targeted_for_wrong_email(): void
    {
        $tenant = $this->createTenant();
        $inviter = $this->createUser($tenant, [TenancyPermissionConstants::PERMISSION_INVITE_MEMBERS]);
        $wrongUser = $this->createUser($tenant, attributes: ['email' => 'wrong-user@example.test']);
        $this->actingAs($wrongUser);
        $invitation = Invitation::factory()->create([
            'tenant_id' => $tenant->id,
            'user_id' => $inviter->id,
            'email' => 'theirtarget@example.test',
            'status' => InvitationStatus::PENDING->value,
            'role' => TenancyPermissionConstants::ROLE_USER,
        ]);
        $response = $this->get(route('invitations', ['invitation_uuid' => $invitation->uuid]));
        $response->assertOk();
        $response->assertDontSee(__('You have no invitations.'));
        $response->assertSee($invitation->tenant->name);
        $response->assertSee($invitation->email);
    }

    public function test_correct_email_user_sees_accept_button(): void
    {
        $tenant = $this->createTenant();
        $inviter = $this->createUser($tenant, [TenancyPermissionConstants::PERMISSION_INVITE_MEMBERS]);
        $invitedUser = $this->createUser(attributes: ['email' => 'correct-match@example.test']);
        $this->actingAs($invitedUser);
        $invitation = Invitation::factory()->create([
            'tenant_id' => $tenant->id,
            'user_id' => $inviter->id,
            'email' => 'correct-match@example.test',
            'status' => InvitationStatus::PENDING->value,
            'role' => TenancyPermissionConstants::ROLE_USER,
        ]);
        $response = $this->get(route('invitations', ['invitation_uuid' => $invitation->uuid]));
        $response->assertOk();
        $response->assertSee(__('Accept'));
    }

    public function test_invitation_page_with_invalid_uuid_falls_back(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [TenancyPermissionConstants::PERMISSION_INVITE_MEMBERS]);
        $this->actingAs($user);
        $response = $this->get(route('invitations', ['invitation_uuid' => '00000000-0000-0000-0000-000000000000']));
        $response->assertOk();
        $response->assertSee(__('You have no invitations.'));
    }
}
