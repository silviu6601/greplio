<?php

namespace Tests\Feature;

use App\Constants\ReviewRequestCampaignStatus;
use App\Constants\ReviewRequestChannel;
use App\Constants\ReviewRequestRecipientStatus;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\AlertNotificationPreferences\Pages\ListAlertNotificationPreferences;
use App\Filament\Dashboard\Resources\ReviewRequestCampaigns\Pages\ListReviewRequestCampaigns;
use App\Filament\Dashboard\Resources\ReviewRequestSendingSettings\Pages\EditReviewRequestSendingSetting;
use App\Filament\Dashboard\Resources\ReviewRequestSendingSettings\Pages\ListReviewRequestSendingSettings;
use App\Models\Location;
use App\Models\ReviewRequestCampaign;
use App\Models\ReviewRequestRecipient;
use App\Models\ReviewRequestSendingSetting;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Greplio\ReviewRequestCampaignCustomerStateService;
use App\Services\Greplio\ReviewRequestCampaignService;
use App\Services\Greplio\ReviewRequestSendingReadinessService;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;

/**
 * Step 32A — focused coverage for the KISS customer experience of Review
 * Requests: one customer status per campaign, one obvious primary action, an
 * optional SMS, compliance that only appears when it blocks sending, a
 * tenant-scoped drawer, no rendered secrets and no provider calls on render.
 */
class ReviewRequestKissUxTest extends FeatureTest
{
    /**
     * @return array{0: Tenant, 1: User, 2: Location}
     */
    private function actor(): array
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
            'google_maps_url' => 'https://maps.google.com/?cid=12345',
        ]);

        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);

        return [$tenant, $user, $location];
    }

    private function readyEmailSetting(Tenant $tenant, array $attributes = []): ReviewRequestSendingSetting
    {
        $setting = ReviewRequestSendingSetting::factory()->readyForEmail()->create([
            'tenant_id' => $tenant->id,
            'from_name' => 'Tenant Reviews',
            'from_email' => 'reviews@tenant.test',
            ...$attributes,
        ]);

        $tenant->setRelation('reviewRequestSendingSetting', $setting);

        return $setting;
    }

    private function state(ReviewRequestCampaign $campaign, Tenant $tenant): array
    {
        return app(ReviewRequestCampaignCustomerStateService::class)->state($campaign->fresh(), $tenant->fresh());
    }

    public function test_ready_email_without_sms_shows_no_warning_or_error_state(): void
    {
        $tenant = $this->createTenant();
        $this->readyEmailSetting($tenant);

        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEW_REQUESTS,
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEW_REQUESTS,
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEW_REQUEST_SETTINGS,
        ]);
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);

        $page = Livewire::test(ListReviewRequestCampaigns::class);

        $page
            ->assertSee('Review Requests')
            ->assertSee('Send review requests to real customers who gave permission.')
            ->assertSee('How it works?')
            ->assertSee('New campaign')
            ->assertSee('Sending setup')
            ->assertDontSee('SMS sender')
            ->assertDontSee('SMS is not ready')
            ->assertDontSee('Email is not ready')
            ->assertDontSee('Not configured')
            ->assertDontSee('Connect email to start sending review requests.')
            ->assertDontSee('Finish sender setup before this campaign can be sent.');

        $this->assertNull($page->instance()->setupBanner());
        $this->assertTrue(app(ReviewRequestSendingReadinessService::class)->checkEmail($tenant)['is_ready']);
        $this->assertFalse(app(ReviewRequestSendingReadinessService::class)->checkSms($tenant)['is_ready']);
    }

    public function test_compliance_acknowledged_does_not_dominate_the_normal_main_page(): void
    {
        $tenant = $this->createTenant();
        $this->readyEmailSetting($tenant);

        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEW_REQUESTS,
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEW_REQUEST_SETTINGS,
        ]);
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);

        Livewire::test(ListReviewRequestCampaigns::class)
            ->assertDontSee('Compliance requirements acknowledged')
            ->assertDontSee('Needs acknowledgement')
            ->assertDontSee('Last campaign')
            ->assertDontSee('Email sender')
            ->assertDontSee('Acknowledged');
    }

    public function test_missing_compliance_is_surfaced_contextually_only_when_it_blocks_sending(): void
    {
        $tenant = $this->createTenant();
        $this->readyEmailSetting($tenant, ['compliance_acknowledged_at' => null]);

        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEW_REQUESTS,
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEW_REQUEST_SETTINGS,
        ]);
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);

        $page = Livewire::test(ListReviewRequestCampaigns::class);

        $page
            ->assertSee('Finish sender setup before this campaign can be sent.')
            ->assertSee('Finish setup');

        $this->assertSame('Finish setup', $page->instance()->setupBanner()['action_label']);
    }

    public function test_no_sender_shows_one_compact_setup_banner(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEW_REQUESTS,
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEW_REQUEST_SETTINGS,
        ]);
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);

        Livewire::test(ListReviewRequestCampaigns::class)
            ->assertSee('Connect email to start sending review requests.')
            ->assertSee('Set up email')
            ->assertSee('Ask recent customers for honest feedback.');
    }

    public function test_internal_status_and_approval_normalize_into_one_customer_status(): void
    {
        $tenant = $this->createTenant();
        $this->readyEmailSetting($tenant);
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        $completed = ReviewRequestCampaign::factory()->create([
            'location_id' => $location->id,
            'status' => ReviewRequestCampaignStatus::COMPLETED,
            'eligible_recipients_count' => 0,
            'sent_count' => 4,
            'last_sent_at' => now()->subDay(),
        ]);
        $this->assertSame(ReviewRequestCampaignCustomerStateService::STATE_COMPLETED, $this->state($completed, $tenant)['key']);

        $approved = ReviewRequestCampaign::factory()->ready()->create([
            'location_id' => $location->id,
            'approved_at' => now(),
            'eligible_recipients_count' => 3,
        ]);
        $this->assertSame(ReviewRequestCampaignCustomerStateService::STATE_READY_TO_SEND, $this->state($approved, $tenant)['key']);

        /* Internal "ready" status without approval still normalises to one state. */
        $readyUnapproved = ReviewRequestCampaign::factory()->ready()->create([
            'location_id' => $location->id,
            'eligible_recipients_count' => 2,
        ]);
        $this->assertSame(ReviewRequestCampaignCustomerStateService::STATE_READY_TO_SEND, $this->state($readyUnapproved, $tenant)['key']);

        $draftWithCustomers = ReviewRequestCampaign::factory()->create([
            'location_id' => $location->id,
            'eligible_recipients_count' => 5,
        ]);
        $this->assertSame(ReviewRequestCampaignCustomerStateService::STATE_NEEDS_REVIEW, $this->state($draftWithCustomers, $tenant)['key']);

        $failed = ReviewRequestCampaign::factory()->create([
            'location_id' => $location->id,
            'status' => ReviewRequestCampaignStatus::FAILED,
        ]);
        $this->assertSame(ReviewRequestCampaignCustomerStateService::STATE_FAILED, $this->state($failed, $tenant)['key']);

        $scheduled = ReviewRequestCampaign::factory()->scheduled()->create([
            'location_id' => $location->id,
        ]);
        $this->assertSame(ReviewRequestCampaignCustomerStateService::STATE_SCHEDULED, $this->state($scheduled, $tenant)['key']);

        /* The table no longer exposes a second "Approval" customer column. */
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEW_REQUESTS,
            TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEW_REQUESTS,
        ]);
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);

        Livewire::test(ListReviewRequestCampaigns::class)
            ->assertSee('Needs review')
            ->assertSee('Completed')
            ->assertDontSee('Awaiting approval')
            ->assertDontSee('Approved ');
    }

    public function test_campaign_state_chooses_the_correct_primary_action(): void
    {
        $tenant = $this->createTenant();
        $this->readyEmailSetting($tenant);
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);

        $expectations = [
            [['eligible_recipients_count' => 0], ReviewRequestCampaignCustomerStateService::STATE_NEEDS_CUSTOMERS, 'Add customers'],
            [['eligible_recipients_count' => 4], ReviewRequestCampaignCustomerStateService::STATE_NEEDS_REVIEW, 'Review campaign'],
        ];

        foreach ($expectations as [$attributes, $expectedKey, $expectedLabel]) {
            $campaign = ReviewRequestCampaign::factory()->create([
                'location_id' => $location->id,
                ...$attributes,
            ]);
            $state = $this->state($campaign, $tenant);

            $this->assertSame($expectedKey, $state['key']);
            $this->assertSame($expectedLabel, $state['action_label']);
        }

        $ready = ReviewRequestCampaign::factory()->ready()->create([
            'location_id' => $location->id,
            'approved_at' => now(),
            'eligible_recipients_count' => 6,
        ]);
        $this->assertSame(ReviewRequestCampaignCustomerStateService::ACTION_REVIEW_AND_SEND, $this->state($ready, $tenant)['action']);

        $scheduled = ReviewRequestCampaign::factory()->scheduled()->create(['location_id' => $location->id]);
        $this->assertSame(ReviewRequestCampaignCustomerStateService::ACTION_VIEW_SCHEDULE, $this->state($scheduled, $tenant)['action']);

        $completed = ReviewRequestCampaign::factory()->create([
            'location_id' => $location->id,
            'status' => ReviewRequestCampaignStatus::COMPLETED,
            'sent_count' => 2,
        ]);
        $this->assertSame(ReviewRequestCampaignCustomerStateService::ACTION_VIEW_RESULTS, $this->state($completed, $tenant)['action']);

        $failed = ReviewRequestCampaign::factory()->create([
            'location_id' => $location->id,
            'status' => ReviewRequestCampaignStatus::FAILED,
        ]);
        $this->assertSame(ReviewRequestCampaignCustomerStateService::ACTION_REVIEW_PROBLEM, $this->state($failed, $tenant)['action']);

        /* Missing review link, sender and compliance each keep the setup CTA contextual. */
        $noSenderTenant = $this->createTenant();
        $noSenderLocation = Location::factory()->create(['tenant_id' => $noSenderTenant->id]);
        $noSender = ReviewRequestCampaign::factory()->create([
            'location_id' => $noSenderLocation->id,
            'eligible_recipients_count' => 3,
        ]);
        $noSenderState = $this->state($noSender, $noSenderTenant);
        $this->assertSame(ReviewRequestCampaignCustomerStateService::STATE_NEEDS_SETUP, $noSenderState['key']);
        $this->assertSame(ReviewRequestCampaignCustomerStateService::ACTION_FINISH_SETUP, $noSenderState['action']);
    }

    public function test_completed_campaign_has_no_send_cta(): void
    {
        [$tenant, , $location] = $this->actor();
        $this->readyEmailSetting($tenant);

        $completed = ReviewRequestCampaign::factory()->create([
            'location_id' => $location->id,
            'name' => 'Completed spring campaign',
            'status' => ReviewRequestCampaignStatus::COMPLETED,
            'sent_count' => 3,
            'last_sent_at' => now()->subDay(),
        ]);

        Livewire::test(ListReviewRequestCampaigns::class)
            ->assertSee('Completed spring campaign')
            ->assertSee('View results')
            ->assertDontSee('Review & send')
            ->assertDontSee('Send Now');

        $this->assertSame(ReviewRequestCampaignCustomerStateService::ACTION_VIEW_RESULTS, $this->state($completed, $tenant)['action']);
    }

    public function test_zero_recipient_campaign_cannot_send(): void
    {
        [$tenant, , $location] = $this->actor();
        $setting = $this->readyEmailSetting($tenant, ['compliance_acknowledged_at' => now()]);
        $campaign = ReviewRequestCampaign::factory()->create([
            'location_id' => $location->id,
            'name' => 'Empty audience campaign',
            'eligible_recipients_count' => 0,
            'sent_count' => 0,
        ]);

        /* The real send gate stays closed and no recipient exists. */
        $readiness = app(ReviewRequestCampaignService::class)->validateReadiness($campaign);
        $this->assertFalse($readiness['is_ready']);
        $this->assertSame(0, $readiness['selected_eligible_leads_count']);
        $this->assertNotNull($setting->compliance_acknowledged_at);

        Livewire::test(ListReviewRequestCampaigns::class)
            ->assertSee('Empty audience campaign')
            ->assertSee('0 recipients')
            ->assertSee('Add customers')
            ->assertDontSee('Review & send');
    }

    public function test_campaign_drawer_is_tenant_scoped_and_reads_no_provider(): void
    {
        Http::fake();
        Mail::fake();

        [$tenant, , $location] = $this->actor();
        $this->readyEmailSetting($tenant);

        $campaign = ReviewRequestCampaign::factory()->create([
            'location_id' => $location->id,
            'name' => 'Rooftop spring request',
            'eligible_recipients_count' => 2,
            'sent_count' => 0,
        ]);

        $otherTenant = $this->createTenant();
        $otherLocation = Location::factory()->create(['tenant_id' => $otherTenant->id]);
        $otherCampaign = ReviewRequestCampaign::factory()->create([
            'location_id' => $otherLocation->id,
            'name' => 'Other tenant campaign',
        ]);

        $html = Livewire::test(ListReviewRequestCampaigns::class)
            ->mountAction(TestAction::make('view')->table($campaign))
            ->getMountedActionModalHtml();

        $this->assertStringContainsString('Rooftop spring request', $html);
        $this->assertStringContainsString('Recipients', $html);
        $this->assertStringContainsString('Review destination', $html);
        $this->assertStringContainsString('Results', $html);
        $this->assertStringNotContainsString('Other tenant campaign', $html);

        Livewire::test(ListReviewRequestCampaigns::class)
            ->assertCanNotSeeTableRecords([$otherCampaign]);

        Http::assertNothingSent();
        Mail::assertNothingSent();
    }

    public function test_no_secret_credentials_are_rendered_anywhere(): void
    {
        [$tenant] = $this->actor();
        $setting = ReviewRequestSendingSetting::factory()->readyForEmail()->readyForSms()->readyForSlack()->readyForTeams()->create([
            'tenant_id' => $tenant->id,
            'from_name' => 'Tenant Reviews',
            'from_email' => 'reviews@tenant.test',
            'smtp_password_encrypted' => 'smtp-secret-kiss',
            'imap_password_encrypted' => 'imap-secret-kiss',
            'twilio_account_sid_encrypted' => 'ACKISS123',
            'twilio_auth_token_encrypted' => 'twilio-secret-kiss',
            'twilio_messaging_service_sid_encrypted' => 'MGKISS123',
            'slack_webhook_url_encrypted' => 'https://hooks.slack.com/services/kiss/secret',
            'teams_webhook_url_encrypted' => 'https://example.webhook.office.com/kiss-secret',
        ]);
        $tenant->setRelation('reviewRequestSendingSetting', $setting);

        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $campaign = ReviewRequestCampaign::factory()->create([
            'location_id' => $location->id,
            'eligible_recipients_count' => 1,
        ]);

        $drawerHtml = Livewire::test(ListReviewRequestCampaigns::class)
            ->mountAction(TestAction::make('view')->table($campaign))
            ->getMountedActionModalHtml();

        $settingsHtml = Livewire::test(EditReviewRequestSendingSetting::class, ['record' => $setting->id])
            ->assertOk()
            ->html();

        $settingsListHtml = Livewire::test(ListReviewRequestSendingSettings::class)
            ->assertOk()
            ->html();

        foreach ([
            'smtp-secret-kiss',
            'imap-secret-kiss',
            'ACKISS123',
            'twilio-secret-kiss',
            'MGKISS123',
            'https://hooks.slack.com/services/kiss/secret',
            'https://example.webhook.office.com/kiss-secret',
        ] as $secret) {
            foreach ([$drawerHtml, $settingsHtml, $settingsListHtml] as $html) {
                $this->assertStringNotContainsString($secret, $html);
                /* Livewire ships JSON in wire:snapshot: secrets must never appear escaped either. */
                $this->assertStringNotContainsString(str_replace('/', '\\/', $secret), $html);
            }
        }

        /* Customer-facing sender identity stays visible. */
        $this->assertStringContainsString('reviews@tenant.test', $settingsHtml);
    }

    public function test_slack_and_teams_no_longer_render_in_review_request_sending_settings(): void
    {
        [$tenant] = $this->actor();
        $setting = ReviewRequestSendingSetting::factory()->readyForEmail()->readyForSlack()->readyForTeams()->create([
            'tenant_id' => $tenant->id,
            'from_name' => 'Tenant Reviews',
            'from_email' => 'reviews@tenant.test',
        ]);
        $tenant->setRelation('reviewRequestSendingSetting', $setting);

        Livewire::test(EditReviewRequestSendingSetting::class, ['record' => $setting->id])
            ->assertOk()
            ->assertDontSee('Slack')
            ->assertDontSee('Teams')
            ->assertDontSee('Webhook notifications')
            ->assertSee('Email')
            ->assertSee('SMS — optional')
            ->assertSee('Advanced')
            ->assertSee('Compliance');
    }

    public function test_existing_slack_and_teams_configuration_stays_persisted_and_moves_to_notifications(): void
    {
        [$tenant] = $this->actor();
        $setting = ReviewRequestSendingSetting::factory()->readyForEmail()->readyForSlack()->readyForTeams()->create([
            'tenant_id' => $tenant->id,
            'from_name' => 'Tenant Reviews',
            'from_email' => 'reviews@tenant.test',
        ]);
        $tenant->setRelation('reviewRequestSendingSetting', $setting);

        Livewire::test(EditReviewRequestSendingSetting::class, ['record' => $setting->id])
            ->fillForm(['from_name' => 'Updated Reviews'])
            ->call('save')
            ->assertHasNoFormErrors();

        $setting->refresh();
        $this->assertTrue($setting->slack_enabled);
        $this->assertSame('https://hooks.slack.com/services/T000/B000/secret', $setting->slack_webhook_url_encrypted);
        $this->assertTrue($setting->teams_enabled);
        $this->assertSame('https://example.webhook.office.com/webhookb2/secret', $setting->teams_webhook_url_encrypted);
        $this->assertSame('Updated Reviews', $setting->from_name);

        $notifications = Livewire::test(ListAlertNotificationPreferences::class)
            ->assertOk()
            ->assertSee('Slack & Teams');

        $modalHtml = $notifications
            ->mountAction('notificationDestinations')
            ->getMountedActionModalHtml();

        $this->assertStringContainsString('Slack configured', $modalHtml);
        $this->assertStringContainsString('Teams configured', $modalHtml);
        $this->assertStringNotContainsString('https://hooks.slack.com/services/T000/B000/secret', $modalHtml);
    }

    public function test_list_drawer_and_settings_render_make_no_provider_calls_and_send_nothing(): void
    {
        Http::fake();
        Mail::fake();

        [$tenant, , $location] = $this->actor();
        $setting = $this->readyEmailSetting($tenant, ['compliance_acknowledged_at' => now()]);

        $recipient = ReviewRequestRecipient::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'email' => 'kiss@example.test',
            'email_consent' => true,
        ]);
        $campaign = ReviewRequestCampaign::factory()->create([
            'location_id' => $location->id,
            'eligible_recipients_count' => 1,
        ]);
        $campaignRecipient = app(ReviewRequestCampaignService::class)->attachRecipient($campaign, $recipient);
        $campaign->refresh()->forceFill(['approved_at' => now(), 'status' => ReviewRequestCampaignStatus::READY])->save();

        Livewire::test(ListReviewRequestCampaigns::class)->assertOk();
        Livewire::test(ListReviewRequestCampaigns::class)
            ->mountAction(TestAction::make('view')->table($campaign));
        Livewire::test(EditReviewRequestSendingSetting::class, ['record' => $setting->id])->assertOk();

        Http::assertNothingSent();
        Mail::assertNothingSent();
        $this->assertSame(ReviewRequestRecipientStatus::PENDING, $campaignRecipient->refresh()->status);
        $this->assertSame(0, (int) $campaign->refresh()->sent_count);
        $this->assertSame('ready', $campaign->status);
    }

    public function test_sms_optional_sender_is_never_a_blocking_state(): void
    {
        [$tenant, , $location] = $this->actor();
        $setting = $this->readyEmailSetting($tenant);

        $campaign = ReviewRequestCampaign::factory()->create([
            'location_id' => $location->id,
            'eligible_recipients_count' => 2,
        ]);

        $state = $this->state($campaign, $tenant);

        $this->assertFalse((bool) $setting->sms_enabled);
        $this->assertTrue($state['sender_ready']);
        $this->assertSame('Email sender ready', $state['sender_label']);
        $this->assertSame(ReviewRequestChannel::EMAIL, $campaign->channel);
        $this->assertSame(ReviewRequestCampaignCustomerStateService::STATE_NEEDS_REVIEW, $state['key']);
    }
}
