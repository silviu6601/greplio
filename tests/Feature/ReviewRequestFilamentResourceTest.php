<?php

namespace Tests\Feature;

use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\ReviewRequestCampaigns\Pages\CreateReviewRequestCampaign;
use App\Filament\Dashboard\Resources\ReviewRequestCampaigns\Pages\EditReviewRequestCampaign;
use App\Filament\Dashboard\Resources\ReviewRequestCampaigns\Pages\ListReviewRequestCampaigns;
use App\Filament\Dashboard\Resources\ReviewRequestCampaigns\RelationManagers\CampaignRecipientsRelationManager;
use App\Filament\Dashboard\Resources\ReviewRequestCampaigns\ReviewRequestCampaignResource;
use App\Filament\Dashboard\Resources\ReviewRequestRecipients\ReviewRequestRecipientResource;
use App\Filament\Dashboard\Resources\ReviewRequestSendingSettings\ReviewRequestSendingSettingResource;
use App\Filament\Dashboard\Resources\ReviewRequestTemplates\ReviewRequestTemplateResource;
use App\Models\Location;
use App\Models\ReviewRequestCampaign;
use App\Models\ReviewRequestCampaignRecipient;
use App\Models\ReviewRequestRecipient;
use App\Models\ReviewRequestTemplate;
use App\Services\Greplio\ReviewRequestCampaignService;
use App\Services\Greplio\ReviewRequestComplianceValidator;
use App\Services\Greplio\ReviewRequestDefaultTemplateService;
use App\Services\TenantPermissionService;
use Filament\Facades\Filament;
use Livewire\Livewire;

class ReviewRequestFilamentResourceTest extends FeatureTest
{
    public function test_dashboard_panel_discovers_review_request_resources(): void
    {
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));

        $resources = Filament::getCurrentPanel()->getResources();

        $this->assertContains(ReviewRequestCampaignResource::class, $resources);
        $this->assertContains(ReviewRequestTemplateResource::class, $resources);
        $this->assertContains(ReviewRequestRecipientResource::class, $resources);
        $this->assertContains(ReviewRequestSendingSettingResource::class, $resources);
    }

    public function test_only_review_requests_registers_in_main_navigation(): void
    {
        $this->assertTrue(ReviewRequestCampaignResource::shouldRegisterNavigation());
        $this->assertSame('Review Requests', ReviewRequestCampaignResource::getNavigationLabel());
        $this->assertSame('Get More Reviews', ReviewRequestCampaignResource::getNavigationGroup());

        $this->assertFalse(ReviewRequestTemplateResource::shouldRegisterNavigation());
        $this->assertFalse(ReviewRequestRecipientResource::shouldRegisterNavigation());
        $this->assertFalse(ReviewRequestSendingSettingResource::shouldRegisterNavigation());
    }

    public function test_resources_require_review_request_permissions(): void
    {
        $tenant = $this->createTenant();
        $userWithoutPermission = $this->createUser($tenant);

        $this->actingAs($userWithoutPermission);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);

        $this->assertFalse(ReviewRequestCampaignResource::canAccess());
        $this->assertFalse(ReviewRequestTemplateResource::canAccess());
        $this->assertFalse(ReviewRequestRecipientResource::canAccess());
        $this->assertFalse(ReviewRequestSendingSettingResource::canAccess());

        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEW_REQUESTS,
            TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEW_REQUEST_SETTINGS,
        ]);
        $this->actingAs($user);

        $this->assertTrue(ReviewRequestCampaignResource::canAccess());
        $this->assertTrue(ReviewRequestTemplateResource::canAccess());
        $this->assertTrue(ReviewRequestRecipientResource::canAccess());
        $this->assertTrue(ReviewRequestSendingSettingResource::canAccess());
    }

    public function test_review_requests_index_shows_guided_entry_points(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEW_REQUESTS,
            TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEW_REQUESTS,
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEW_REQUEST_SETTINGS,
        ]);

        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);

        Livewire::test(ListReviewRequestCampaigns::class)
            ->assertSee('Review Requests')
            ->assertSee('Send review requests to real customers who gave permission.')
            ->assertSee('How it works?')
            ->assertSee('New campaign')
            ->assertSee('Sending setup')
            ->assertSee('Download Sample CSV')
            ->assertSee('Export All Leads')
            ->assertSee('Ask recent customers for honest feedback.')
            ->assertSee('Create first campaign')
            ->assertSee('Set up sending')
            /* The permanent four-step onboarding panel is gone from the ready state. */
            ->assertDontSee('Set up sending, add consented leads, then preview before sending.')
            ->assertDontSee('Preview and send')
            ->assertDontSee('Add consented leads');
    }

    public function test_new_campaign_page_shows_wizard_steps(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEW_REQUESTS,
            TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEW_REQUESTS,
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEW_REQUEST_SETTINGS,
        ]);

        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);

        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'google_maps_url' => 'https://maps.google.com/?cid=998877',
        ]);

        Livewire::test(CreateReviewRequestCampaign::class)
            ->fillForm(['location_id' => $location->id])
            ->assertSee('Campaign')
            ->assertSee('Location')
            ->assertSee('Channel')
            ->assertSee('Google review link')
            ->assertSee('Ready ✓')
            ->assertSee('Customers')
            ->assertSee('Message')
            ->assertSee('Advanced')
            ->assertSee('Internal campaign name')
            ->assertSee('Message template')
            ->assertSee('Custom review link')
            ->assertSee('Message variables')
            ->assertSee('Sending setup')
            ->assertSee('Download Sample CSV')
            ->assertSee('Create Review Request')
            /* Step 32B — the raw review URL and the template form are not normal flow. */
            ->assertDontSee('Review link preview')
            ->assertDontSee('search.google.com/local/writereview')
            ->assertDontSee('Step 1: Campaign')
            ->assertDontSee('Step 2: Message')
            ->assertDontSee('Step 3:')
            ->assertDontSee('Upload a CSV or add contacts manually after saving this campaign')
            ->assertDontSee('Create & create another');
    }

    public function test_campaign_create_redirects_to_edit_page_for_contact_actions(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEW_REQUESTS,
            TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEW_REQUESTS,
        ]);
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'google_maps_url' => 'https://maps.google.com/?cid=123',
        ]);

        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);

        $component = Livewire::test(CreateReviewRequestCampaign::class)
            ->fillForm([
                'name' => 'June feedback',
                'location_id' => $location->id,
                'channel' => 'email',
                'subject' => 'How was your experience?',
                'message_body' => ReviewRequestTemplate::SAFE_DEFAULT_BODY,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $campaign = ReviewRequestCampaign::query()->where('name', 'June feedback')->firstOrFail();

        $component->assertRedirect(ReviewRequestCampaignResource::getUrl('edit', ['record' => $campaign]));
    }

    public function test_campaign_edit_page_surfaces_contacts_csv_preview_send_and_settings_actions(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEW_REQUESTS,
            TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEW_REQUESTS,
            TenancyPermissionConstants::PERMISSION_SEND_REVIEW_REQUESTS,
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEW_REQUEST_SETTINGS,
        ]);
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
        ]);
        $campaign = ReviewRequestCampaign::factory()->ready()->create([
            'location_id' => $location->id,
        ]);

        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);

        Livewire::test(EditReviewRequestCampaign::class, ['record' => $campaign->id])
            ->assertSee('Download Sample CSV')
            ->assertSee('Export Campaign Leads')
            ->assertSee('Preview')
            ->assertSee('Settings')
            /* Step 32B — the state-based next action replaces the duplicated Save/Preview/Send/Schedule buttons. */
            ->assertSee('Review & send')
            ->assertSee('Requests are sent only to selected customers with permission.')
            ->assertDontSee('Quick actions');

        Livewire::test(CampaignRecipientsRelationManager::class, [
            'ownerRecord' => $campaign,
            'pageClass' => EditReviewRequestCampaign::class,
        ])
            ->assertSee('Customers')
            ->assertSee('Add customers manually or import a CSV. Only selected customers with recorded permission receive this campaign.')
            ->assertSee('Import CSV')
            ->assertSee('Add customer')
            ->assertSee('Actions');
    }

    public function test_review_request_utility_actions_use_secondary_style(): void
    {
        $createSource = file_get_contents(app_path('Filament/Dashboard/Resources/ReviewRequestCampaigns/Pages/CreateReviewRequestCampaign.php'));
        $editSource = file_get_contents(app_path('Filament/Dashboard/Resources/ReviewRequestCampaigns/Pages/EditReviewRequestCampaign.php'));
        $resourceSource = file_get_contents(app_path('Filament/Dashboard/Resources/ReviewRequestCampaigns/ReviewRequestCampaignResource.php'));

        $this->assertStringContainsString('GreplioActionStyle::primary', $createSource);
        $this->assertStringContainsString('Create Review Request', $createSource);
        $this->assertStringContainsString('GreplioActionStyle::secondary', $createSource);
        $this->assertStringContainsString('Download Sample CSV', $createSource);
        $this->assertStringContainsString('Sending setup', $createSource);
        $this->assertStringContainsString('GreplioActionStyle::secondary', $editSource);
        $this->assertStringContainsString('GreplioActionStyle::danger', $resourceSource);
    }

    public function test_edit_page_manual_add_contact_attaches_contact_to_campaign(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEW_REQUESTS,
            TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEW_REQUESTS,
        ]);
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
        ]);
        $campaign = ReviewRequestCampaign::factory()->create([
            'location_id' => $location->id,
        ]);

        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);

        Livewire::test(CampaignRecipientsRelationManager::class, [
            'ownerRecord' => $campaign,
            'pageClass' => EditReviewRequestCampaign::class,
        ])
            ->callTableAction('addLead', null, [
                'first_name' => 'Ana',
                'last_name' => 'Example',
                'email' => 'ana@example.com',
                'email_consent' => true,
                'sms_consent' => false,
                'channel_preference' => 'email',
            ])
            ->assertHasNoTableActionErrors();

        $recipient = ReviewRequestRecipient::query()
            ->where('tenant_id', $tenant->id)
            ->where('location_id', $location->id)
            ->where('email', 'ana@example.com')
            ->firstOrFail();

        $this->assertDatabaseHas('review_request_campaign_recipients', [
            'campaign_id' => $campaign->id,
            'recipient_id' => $recipient->id,
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
        ]);
    }

    public function test_edit_page_paste_csv_action_imports_and_attaches_contacts(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEW_REQUESTS,
            TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEW_REQUESTS,
        ]);
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
        ]);
        $campaign = ReviewRequestCampaign::factory()->create([
            'location_id' => $location->id,
        ]);

        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);

        Livewire::test(CampaignRecipientsRelationManager::class, [
            'ownerRecord' => $campaign,
            'pageClass' => EditReviewRequestCampaign::class,
        ])
            ->callTableAction('pasteCsv', null, [
                'csv_content' => "first_name,last_name,email,phone,email_consent,sms_consent,channel_preference\nMark,Example,mark@example.com,,yes,no,email",
            ])
            ->assertHasNoTableActionErrors();

        $recipient = ReviewRequestRecipient::query()
            ->where('tenant_id', $tenant->id)
            ->where('location_id', $location->id)
            ->where('email', 'mark@example.com')
            ->firstOrFail();

        $this->assertDatabaseHas('review_request_campaign_recipients', [
            'campaign_id' => $campaign->id,
            'recipient_id' => $recipient->id,
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
        ]);
        $this->assertSame(1, ReviewRequestCampaignRecipient::query()->where('campaign_id', $campaign->id)->count());
    }

    public function test_edit_page_import_leads_action_navigates_to_multipart_import_page(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEW_REQUESTS,
            TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEW_REQUESTS,
        ]);
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
        ]);
        $campaign = ReviewRequestCampaign::factory()->create([
            'location_id' => $location->id,
        ]);

        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);

        Livewire::test(CampaignRecipientsRelationManager::class, [
            'ownerRecord' => $campaign,
            'pageClass' => EditReviewRequestCampaign::class,
        ])
            ->assertTableActionHasUrl(
                'uploadCsv',
                ReviewRequestCampaignResource::getUrl('import-leads', ['record' => $campaign->id]),
            );
    }

    public function test_leads_can_be_selected_and_deselected_for_campaign(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEW_REQUESTS,
            TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEW_REQUESTS,
        ]);
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
        ]);
        $campaign = ReviewRequestCampaign::factory()->create([
            'location_id' => $location->id,
        ]);
        $recipient = ReviewRequestRecipient::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'email_consent' => true,
        ]);
        $campaignRecipient = app(ReviewRequestCampaignService::class)->attachRecipient($campaign, $recipient);

        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);

        Livewire::test(CampaignRecipientsRelationManager::class, [
            'ownerRecord' => $campaign,
            'pageClass' => EditReviewRequestCampaign::class,
        ])
            ->assertSee('Customers')
            ->assertSee('Import CSV')
            ->assertSee('Add customer')
            ->callTableAction('exclude', $campaignRecipient)
            ->assertHasNoTableActionErrors();

        $this->assertFalse($campaignRecipient->refresh()->is_selected);
        $this->assertNotNull($campaignRecipient->excluded_at);

        Livewire::test(CampaignRecipientsRelationManager::class, [
            'ownerRecord' => $campaign,
            'pageClass' => EditReviewRequestCampaign::class,
        ])
            ->callTableAction('include', $campaignRecipient)
            ->assertHasNoTableActionErrors();

        $this->assertTrue($campaignRecipient->refresh()->is_selected);
        $this->assertNull($campaignRecipient->excluded_at);
    }

    public function test_edit_lead_rejects_email_used_by_another_lead_without_crashing(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEW_REQUESTS,
            TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEW_REQUESTS,
        ]);
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $campaign = ReviewRequestCampaign::factory()->create(['location_id' => $location->id]);
        $recipient = ReviewRequestRecipient::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'email' => 'edit-current@example.com',
            'email_consent' => true,
        ]);
        ReviewRequestRecipient::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'email' => 'edit-other@example.com',
        ]);
        $campaignRecipient = app(ReviewRequestCampaignService::class)->attachRecipient($campaign, $recipient);

        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);

        Livewire::test(CampaignRecipientsRelationManager::class, [
            'ownerRecord' => $campaign,
            'pageClass' => EditReviewRequestCampaign::class,
        ])
            ->callTableAction('editLead', $campaignRecipient, [
                'first_name' => 'Edited',
                'email' => 'edit-other@example.com',
                'email_consent' => true,
                'channel_preference' => 'email',
            ])
            ->assertHasNoTableActionErrors();

        $this->assertSame('edit-current@example.com', $recipient->refresh()->email);
    }

    public function test_edit_lead_rejects_phone_used_by_another_lead_without_crashing(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEW_REQUESTS,
            TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEW_REQUESTS,
        ]);
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $campaign = ReviewRequestCampaign::factory()->create(['location_id' => $location->id]);
        $recipient = ReviewRequestRecipient::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'phone' => '+15555551001',
            'phone_normalized' => '+15555551001',
            'sms_consent' => true,
        ]);
        ReviewRequestRecipient::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'phone' => '+15555551002',
            'phone_normalized' => '+15555551002',
        ]);
        $campaignRecipient = app(ReviewRequestCampaignService::class)->attachRecipient($campaign, $recipient);

        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);

        Livewire::test(CampaignRecipientsRelationManager::class, [
            'ownerRecord' => $campaign,
            'pageClass' => EditReviewRequestCampaign::class,
        ])
            ->callTableAction('editLead', $campaignRecipient, [
                'phone' => '+15555551002',
                'sms_consent' => true,
                'channel_preference' => 'sms',
            ])
            ->assertHasNoTableActionErrors();

        $this->assertSame('+15555551001', $recipient->refresh()->phone_normalized);
    }

    public function test_edit_lead_updates_safe_fields_and_preserves_opt_out_state(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEW_REQUESTS,
            TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEW_REQUESTS,
        ]);
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $campaign = ReviewRequestCampaign::factory()->create(['location_id' => $location->id]);
        $optedOutAt = now()->subDay();
        $recipient = ReviewRequestRecipient::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'first_name' => 'Before',
            'email' => 'safe-edit@example.com',
            'email_consent' => false,
            'sms_consent' => true,
            'email_opted_out_at' => $optedOutAt,
            'opt_out_reason' => 'Unsubscribed',
        ]);
        $campaignRecipient = app(ReviewRequestCampaignService::class)->attachRecipient($campaign, $recipient);

        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);

        Livewire::test(CampaignRecipientsRelationManager::class, [
            'ownerRecord' => $campaign,
            'pageClass' => EditReviewRequestCampaign::class,
        ])
            ->callTableAction('editLead', $campaignRecipient, [
                'first_name' => 'After',
                'email' => 'safe-edit-updated@example.com',
                'email_consent' => true,
                'sms_consent' => false,
                'channel_preference' => 'email',
                'consent_source' => 'manual',
                'consented_at' => now()->toDateTimeString(),
                'consent_note' => 'Updated with permission.',
            ])
            ->assertHasNoTableActionErrors();

        $recipient->refresh();
        $this->assertSame('After', $recipient->first_name);
        $this->assertSame('safe-edit-updated@example.com', $recipient->email);
        $this->assertTrue($recipient->email_consent);
        $this->assertTrue($recipient->sms_consent);
        $this->assertSame($optedOutAt->toDateTimeString(), $recipient->email_opted_out_at->toDateTimeString());
        $this->assertSame('Unsubscribed', $recipient->opt_out_reason);
        $this->assertSame(1, ReviewRequestCampaignRecipient::query()->where('campaign_id', $campaign->id)->where('recipient_id', $recipient->id)->count());
    }

    public function test_draft_campaign_can_be_deleted_from_campaign_table(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEW_REQUESTS,
            TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEW_REQUESTS,
        ]);
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
        ]);
        $campaign = ReviewRequestCampaign::factory()->create([
            'location_id' => $location->id,
        ]);

        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);

        Livewire::test(ListReviewRequestCampaigns::class)
            ->callTableAction('delete', $campaign)
            ->assertHasNoTableActionErrors();

        $this->assertFalse(ReviewRequestCampaign::query()->whereKey($campaign->id)->exists());
    }

    public function test_default_templates_are_created_and_pass_compliance(): void
    {
        $tenant = $this->createTenant();

        app(ReviewRequestDefaultTemplateService::class)->ensureForTenant($tenant);

        $templates = ReviewRequestTemplate::query()
            ->where('tenant_id', $tenant->id)
            ->orderBy('name')
            ->get();

        $this->assertCount(6, $templates);
        $this->assertTrue($templates->contains('name', 'Default Email Review Request'));
        $this->assertTrue($templates->contains('name', 'Default SMS Review Request'));
        $this->assertTrue($templates->contains('name', 'Healthcare-safe Email Review Request'));
        $this->assertTrue($templates->contains('name', 'Healthcare-safe SMS Review Request'));
        $this->assertTrue($templates->contains('name', 'Legal-safe Email Review Request'));
        $this->assertTrue($templates->contains('name', 'Legal-safe SMS Review Request'));

        foreach ($templates as $template) {
            $result = app(ReviewRequestComplianceValidator::class)->validateTemplate($template->body, $template->subject, null, $template->channel);

            $this->assertTrue($result['valid'], $template->name);
        }
    }

    public function test_missing_review_link_copy_is_available_in_campaign_form(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEW_REQUESTS,
            TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEW_REQUESTS,
        ]);
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
            'google_maps_url' => null,
        ]);

        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);

        Livewire::test(CreateReviewRequestCampaign::class)
            ->fillForm([
                'location_id' => $location->id,
            ])
            ->assertSee('Google review link')
            ->assertSee('Needs setup')
            ->assertSee('Fix review link')
            ->assertSee('Greplio could not find a Google review link for this location yet.');
    }

    public function test_tenant_admin_role_can_see_review_request_navigation_resources(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant);

        app(TenantPermissionService::class)->assignTenantUserRole(
            $tenant,
            $user,
            TenancyPermissionConstants::ROLE_ADMIN,
        );

        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);

        $this->assertTrue(ReviewRequestCampaignResource::canAccess());
        $this->assertTrue(ReviewRequestTemplateResource::canAccess());
        $this->assertTrue(ReviewRequestRecipientResource::canAccess());
        $this->assertTrue(ReviewRequestSendingSettingResource::canAccess());
    }

    public function test_sms_manual_add_and_edit_reject_local_phone_format(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEW_REQUESTS,
            TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEW_REQUESTS,
        ]);
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $campaign = ReviewRequestCampaign::factory()->sms()->create([
            'location_id' => $location->id,
            'channel' => 'sms',
        ]);
        $recipient = ReviewRequestRecipient::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'phone' => '+40712345678',
            'phone_normalized' => '+40712345678',
            'sms_consent' => true,
        ]);
        $campaignRecipient = app(ReviewRequestCampaignService::class)->attachRecipient($campaign, $recipient);

        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);

        Livewire::test(CampaignRecipientsRelationManager::class, [
            'ownerRecord' => $campaign,
            'pageClass' => EditReviewRequestCampaign::class,
        ])
            ->callTableAction('addLead', null, [
                'phone' => '0712345678',
                'sms_consent' => true,
                'channel_preference' => 'sms',
            ])
            ->callTableAction('editLead', $campaignRecipient, [
                'phone' => '0712345678',
                'sms_consent' => true,
                'channel_preference' => 'sms',
            ])
            ->assertHasNoTableActionErrors();

        $this->assertFalse(ReviewRequestRecipient::query()
            ->where('tenant_id', $tenant->id)
            ->where('location_id', $location->id)
            ->where('phone', '0712345678')
            ->exists());
        $this->assertSame('+40712345678', $recipient->refresh()->phone_normalized);
    }
}
