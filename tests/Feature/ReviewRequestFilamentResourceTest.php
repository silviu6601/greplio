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
use Illuminate\Support\Facades\Storage;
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
        $this->assertSame('Growth Assets', ReviewRequestCampaignResource::getNavigationGroup());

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
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEW_REQUESTS,
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEW_REQUEST_SETTINGS,
        ]);

        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);

        Livewire::test(ListReviewRequestCampaigns::class)
            ->assertSee('Review Requests')
            ->assertSee('Send honest feedback requests by email or SMS.')
            ->assertSee('1. Choose a location')
            ->assertSee('2. Add leads')
            ->assertSee('3. Preview and schedule')
            ->assertSee('Create Campaign')
            ->assertSee('Download Sample CSV')
            ->assertSee('Export All Leads')
            ->assertSee('Sending Settings')
            ->assertSee('Email is not ready')
            ->assertSee('SMS is not ready')
            ->assertSee('Compliance acknowledgement required')
            ->assertSee('No review request campaigns yet');
    }

    public function test_new_campaign_page_shows_wizard_steps(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEW_REQUESTS,
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEW_REQUESTS,
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEW_REQUEST_SETTINGS,
        ]);

        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);

        Livewire::test(CreateReviewRequestCampaign::class)
            ->assertSee('Campaign')
            ->assertSee('Message')
            ->assertSee('Leads')
            ->assertSee('Send or Schedule')
            ->assertSee('Review link preview')
            ->assertSee('Advanced review link override')
            ->assertSee('Review Sending Settings')
            ->assertSee('Download Sample CSV')
            ->assertSee('Save this campaign as a draft, then upload a CSV or add leads manually on the builder page.')
            ->assertSee('Upload CSV after saving')
            ->assertSee('Add Lead Manually after saving')
            ->assertSee('Save Draft & Add Leads')
            ->assertDontSee('Upload a CSV or add contacts manually after saving this campaign')
            ->assertDontSee('Create & create another');
    }

    public function test_campaign_create_redirects_to_edit_page_for_contact_actions(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEW_REQUESTS,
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
            ->assertSee('Add Lead Manually')
            ->assertSee('Import Leads')
            ->assertSee('Download Sample CSV')
            ->assertSee('Export Campaign Leads')
            ->assertSee('Preview')
            ->assertSee('Send Now')
            ->assertSee('Schedule')
            ->assertSee('Settings');
    }

    public function test_edit_page_manual_add_contact_attaches_contact_to_campaign(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEW_REQUESTS,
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

        Livewire::test(EditReviewRequestCampaign::class, ['record' => $campaign->id])
            ->callAction('addRecipient', [
                'first_name' => 'Ana',
                'last_name' => 'Example',
                'email' => 'ana@example.com',
                'email_consent' => true,
                'sms_consent' => false,
                'channel_preference' => 'email',
            ])
            ->assertHasNoActionErrors();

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

    public function test_edit_page_csv_upload_action_imports_and_attaches_contacts(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEW_REQUESTS,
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

        Livewire::test(EditReviewRequestCampaign::class, ['record' => $campaign->id])
            ->callAction('importCsv', [
                'csv_content' => "first_name,last_name,email,phone,email_consent,sms_consent,channel_preference\nMark,Example,mark@example.com,,yes,no,email",
            ])
            ->assertHasNoActionErrors();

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

    public function test_edit_page_csv_file_upload_imports_and_attaches_leads(): void
    {
        Storage::fake('local');

        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEW_REQUESTS,
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEW_REQUESTS,
        ]);
        $location = Location::factory()->create([
            'tenant_id' => $tenant->id,
        ]);
        $campaign = ReviewRequestCampaign::factory()->create([
            'location_id' => $location->id,
        ]);
        Storage::disk('local')->put('review-request-imports/leads.csv', "first_name,last_name,email,phone,email_consent,sms_consent,channel_preference\nFile,Lead,filelead@example.com,,yes,no,email");

        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);

        Livewire::test(EditReviewRequestCampaign::class, ['record' => $campaign->id])
            ->callAction('importCsv', [
                'csv_file' => ['review-request-imports/leads.csv'],
            ])
            ->assertHasNoActionErrors();

        $recipient = ReviewRequestRecipient::query()
            ->where('tenant_id', $tenant->id)
            ->where('location_id', $location->id)
            ->where('email', 'filelead@example.com')
            ->firstOrFail();

        $this->assertDatabaseHas('review_request_campaign_recipients', [
            'campaign_id' => $campaign->id,
            'recipient_id' => $recipient->id,
            'is_selected' => true,
        ]);
    }

    public function test_leads_can_be_selected_and_deselected_for_campaign(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEW_REQUESTS,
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
            ->assertSee('Leads')
            ->assertSee('Import Leads')
            ->assertSee('Add Lead Manually')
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

    public function test_draft_campaign_can_be_deleted_from_campaign_table(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEW_REQUESTS,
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
            ->assertSee('This location does not have a review link yet.')
            ->assertSee('Create a QR review asset or add a Google review link before sending.');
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
}
