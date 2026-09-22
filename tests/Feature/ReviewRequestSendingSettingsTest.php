<?php

namespace Tests\Feature;

use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\ReviewRequestCampaigns\Pages\ListReviewRequestCampaigns;
use App\Filament\Dashboard\Resources\ReviewRequestSendingSettings\Pages\CreateReviewRequestSendingSetting;
use App\Filament\Dashboard\Resources\ReviewRequestSendingSettings\Pages\EditReviewRequestSendingSetting;
use App\Mail\Greplio\ReviewRequestTestMail;
use App\Models\ReviewRequestCampaignRecipient;
use App\Models\ReviewRequestSendingSetting;
use App\Services\Greplio\ReviewRequestSendingReadinessService;
use Filament\Facades\Filament;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;

class ReviewRequestSendingSettingsTest extends FeatureTest
{
    public function test_tenant_smtp_and_twilio_settings_are_encrypted_and_not_rendered(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEW_REQUEST_SETTINGS,
        ]);

        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);

        Livewire::test(CreateReviewRequestSendingSetting::class)
            ->fillForm([
                'email_enabled' => true,
                'smtp_host' => 'smtp.client.test',
                'smtp_port' => 587,
                'smtp_encryption' => 'tls',
                'smtp_username' => 'sender@example.com',
                'smtp_password_encrypted' => 'smtp-secret-value',
                'from_name' => 'Client Reviews',
                'from_email' => 'sender@example.com',
                'reply_to_email' => 'reply@example.com',
                'imap_host' => 'imap.client.test',
                'imap_port' => 993,
                'imap_encryption' => 'ssl',
                'imap_username' => 'inbox@example.com',
                'imap_password_encrypted' => 'imap-secret-value',
                'sms_enabled' => true,
                'twilio_account_sid_encrypted' => 'ACCLIENT123',
                'twilio_auth_token_encrypted' => 'twilio-secret-value',
                'twilio_from_number' => '+15555550199',
                'twilio_messaging_service_sid_encrypted' => 'MGCLIENT123',
                'compliance_acknowledged' => true,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $setting = ReviewRequestSendingSetting::query()->where('tenant_id', $tenant->id)->firstOrFail();
        $raw = DB::table('review_request_sending_settings')->where('id', $setting->id)->first();

        $this->assertSame('smtp-secret-value', $setting->smtp_password_encrypted);
        $this->assertSame('twilio-secret-value', $setting->twilio_auth_token_encrypted);
        $this->assertNotSame('smtp-secret-value', $raw->smtp_password_encrypted);
        $this->assertNotSame('twilio-secret-value', $raw->twilio_auth_token_encrypted);
        $this->assertNotNull($setting->compliance_acknowledged_at);

        Livewire::test(EditReviewRequestSendingSetting::class, ['record' => $setting->id])
            ->assertSee('Sending Settings')
            ->assertSee('Connect your email and SMS senders for review request campaigns.')
            ->assertSee('Back to Review Requests')
            ->assertSee('Configure email when you want Greplio to send review requests from your business address.')
            ->assertSee('For Gmail/Google Workspace, use an app password.')
            ->assertSee('smtp.gmail.com')
            ->assertSee('Your Business')
            ->assertSee('reviews@company.com')
            ->assertSee('support@company.com')
            ->assertSee('Optional — connect SMS if you also want to send text-message review requests.')
            ->assertSee('Connected')
            ->assertSee('+12058469990')
            ->assertSee('Twilio phone numbers must be E.164, for example +40712345678.')
            ->assertSee('Twilio credentials saved')
            ->assertSee('Account SID')
            ->assertSee('Auth token')
            ->assertSee('Configured')
            ->assertSee('saved')
            ->assertSee('A credential is saved. Leave this blank unless you want to replace it.')
            ->assertSee('Send Test Email')
            ->assertSee('Send Test SMS')
            ->assertDontSee('smtp-secret-value')
            ->assertDontSee('imap-secret-value')
            ->assertDontSee('ACCLIENT123')
            ->assertDontSee('twilio-secret-value');
    }

    public function test_sender_readiness_reports_exact_missing_required_fields(): void
    {
        $tenant = $this->createTenant();
        $emailSetting = ReviewRequestSendingSetting::factory()->create([
            'tenant_id' => $tenant->id,
            'email_enabled' => true,
            'smtp_host' => null,
            'smtp_port' => null,
            'smtp_encryption' => null,
            'smtp_username' => null,
            'smtp_password_encrypted' => null,
            'from_name' => null,
            'from_email' => null,
        ]);

        $email = app(ReviewRequestSendingReadinessService::class)->checkEmailSetting($emailSetting);
        $this->assertContains('Missing required email fields: SMTP host, SMTP port, SMTP encryption, SMTP username, SMTP password, From name, From email.', $email['errors']);

        $smsTenant = $this->createTenant();
        $smsSetting = ReviewRequestSendingSetting::factory()->create([
            'tenant_id' => $smsTenant->id,
            'sms_enabled' => true,
            'twilio_account_sid_encrypted' => null,
            'twilio_auth_token_encrypted' => null,
            'twilio_from_number' => null,
            'sms_from_number' => null,
            'twilio_messaging_service_sid_encrypted' => null,
        ]);

        $sms = app(ReviewRequestSendingReadinessService::class)->checkSmsSetting($smsSetting);
        $this->assertContains('Missing required SMS fields: Twilio Account SID, Twilio Auth Token, Twilio From Number or Messaging Service SID.', $sms['errors']);
    }

    public function test_leaving_secret_fields_blank_keeps_saved_encrypted_values_and_readiness_detects_them(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEW_REQUEST_SETTINGS,
        ]);
        $setting = ReviewRequestSendingSetting::factory()->readyForEmail()->readyForSms()->create([
            'tenant_id' => $tenant->id,
            'from_name' => 'Client Reviews',
            'from_email' => 'reviews@example.com',
            'smtp_password_encrypted' => 'old-smtp-secret',
            'imap_password_encrypted' => 'old-imap-secret',
            'twilio_account_sid_encrypted' => 'ACOLDCLIENT123',
            'twilio_auth_token_encrypted' => 'old-twilio-secret',
            'twilio_messaging_service_sid_encrypted' => 'MGOLDCLIENT123',
        ]);

        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);

        Livewire::test(EditReviewRequestSendingSetting::class, ['record' => $setting->id])
            ->fillForm([
                'from_name' => 'Updated Reviews',
                'smtp_password_encrypted' => '',
                'imap_password_encrypted' => '',
                'twilio_account_sid_encrypted' => '',
                'twilio_auth_token_encrypted' => '',
                'twilio_messaging_service_sid_encrypted' => '',
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $setting->refresh();

        $this->assertSame('old-smtp-secret', $setting->smtp_password_encrypted);
        $this->assertSame('old-imap-secret', $setting->imap_password_encrypted);
        $this->assertSame('ACOLDCLIENT123', $setting->twilio_account_sid_encrypted);
        $this->assertSame('old-twilio-secret', $setting->twilio_auth_token_encrypted);
        $this->assertSame('MGOLDCLIENT123', $setting->twilio_messaging_service_sid_encrypted);
        $this->assertTrue(app(ReviewRequestSendingReadinessService::class)->checkEmail($tenant->fresh())['is_ready']);
        $this->assertTrue(app(ReviewRequestSendingReadinessService::class)->checkSms($tenant->fresh())['is_ready']);
    }

    public function test_ready_sender_state_uses_the_same_source_of_truth_without_dashboard_cards(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEW_REQUESTS,
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEW_REQUEST_SETTINGS,
        ]);
        ReviewRequestSendingSetting::factory()->readyForEmail()->readyForSms()->create([
            'tenant_id' => $tenant->id,
            'from_name' => 'Client Reviews',
            'from_email' => 'reviews@example.com',
            'twilio_from_number' => '+15555550199',
        ]);

        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);

        $readiness = app(ReviewRequestSendingReadinessService::class);

        $this->assertTrue($readiness->checkEmail($tenant->fresh())['is_ready']);
        $this->assertTrue($readiness->checkSms($tenant->fresh())['is_ready']);

        Livewire::test(ListReviewRequestCampaigns::class)
            /* The permanent status dashboards are gone once sending is ready. */
            ->assertDontSee('Email sender')
            ->assertDontSee('SMS sender')
            ->assertDontSee('Last campaign')
            ->assertDontSee('Email is not ready')
            ->assertDontSee('SMS is not ready')
            ->assertDontSee('Connect email to start sending review requests.')
            ->assertDontSee('Finish sender setup before this campaign can be sent.');
    }

    public function test_missing_twilio_token_is_optional_and_never_a_main_page_warning(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEW_REQUESTS,
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEW_REQUEST_SETTINGS,
        ]);
        ReviewRequestSendingSetting::factory()->readyForEmail()->create([
            'tenant_id' => $tenant->id,
            'from_name' => 'Client Reviews',
            'from_email' => 'reviews@example.com',
            'sms_enabled' => true,
            'twilio_account_sid_encrypted' => 'ACTENANT123',
            'twilio_auth_token_encrypted' => null,
            'twilio_from_number' => '+15555550199',
        ]);

        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);

        Livewire::test(ListReviewRequestCampaigns::class)
            ->assertDontSee('SMS is not ready')
            ->assertDontSee('SMS sender')
            ->assertDontSee('Add SMS sending')
            ->assertDontSee('Not configured');
    }

    public function test_send_test_email_requires_valid_recipient_and_uses_tenant_smtp_settings(): void
    {
        Mail::fake();
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEW_REQUEST_SETTINGS,
        ]);
        $setting = ReviewRequestSendingSetting::factory()->readyForEmail()->create([
            'tenant_id' => $tenant->id,
            'smtp_host' => 'smtp.tenant.test',
            'smtp_port' => 2525,
            'smtp_username' => 'tenant-smtp-user',
            'smtp_password_encrypted' => 'tenant-smtp-password',
            'from_name' => 'Tenant Reviews',
            'from_email' => 'reviews@tenant.test',
            'reply_to_email' => 'support@tenant.test',
        ]);
        $campaignRecipientCount = ReviewRequestCampaignRecipient::query()->count();

        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);

        Livewire::test(EditReviewRequestSendingSetting::class, ['record' => $setting->id])
            ->callAction('sendTestEmail', [
                'recipient_email' => 'not-an-email',
            ])
            ->assertHasActionErrors(['recipient_email']);

        Livewire::test(EditReviewRequestSendingSetting::class, ['record' => $setting->id])
            ->callAction('sendTestEmail', [
                'recipient_email' => 'owner@example.test',
                'subject' => 'Settings test',
                'message' => 'This is a safe test message.',
            ])
            ->assertHasNoActionErrors();

        Mail::assertSent(ReviewRequestTestMail::class, 1);
        $this->assertSame('smtp', config('mail.mailers.review_request_tenant_smtp_'.$tenant->id.'.transport'));
        $this->assertSame('smtp.tenant.test', config('mail.mailers.review_request_tenant_smtp_'.$tenant->id.'.host'));
        $this->assertSame('tenant-smtp-user', config('mail.mailers.review_request_tenant_smtp_'.$tenant->id.'.username'));
        $this->assertSame('tenant-smtp-password', config('mail.mailers.review_request_tenant_smtp_'.$tenant->id.'.password'));
        $this->assertSame($campaignRecipientCount, ReviewRequestCampaignRecipient::query()->count());
    }

    public function test_send_test_email_fails_cleanly_when_smtp_readiness_is_missing(): void
    {
        Mail::fake();
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEW_REQUEST_SETTINGS,
        ]);
        $setting = ReviewRequestSendingSetting::factory()->create([
            'tenant_id' => $tenant->id,
            'email_enabled' => true,
            'smtp_password_encrypted' => null,
            'from_name' => 'Tenant Reviews',
            'from_email' => 'reviews@tenant.test',
        ]);
        $campaignRecipientCount = ReviewRequestCampaignRecipient::query()->count();

        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);

        Livewire::test(EditReviewRequestSendingSetting::class, ['record' => $setting->id])
            ->callAction('sendTestEmail', [
                'recipient_email' => 'owner@example.test',
            ])
            ->assertHasNoActionErrors()
            ->assertDontSee('secret-password');

        Mail::assertNothingSent();
        $this->assertSame($campaignRecipientCount, ReviewRequestCampaignRecipient::query()->count());
    }

    public function test_send_test_sms_requires_valid_recipient_and_uses_tenant_twilio_settings(): void
    {
        Http::fake([
            'api.twilio.com/*' => Http::response(['sid' => 'SMTEST'], 201),
        ]);
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEW_REQUEST_SETTINGS,
        ]);
        $setting = ReviewRequestSendingSetting::factory()->readyForSms()->create([
            'tenant_id' => $tenant->id,
            'twilio_account_sid_encrypted' => 'ACTESTTENANT',
            'twilio_auth_token_encrypted' => 'tenant-twilio-token',
            'twilio_from_number' => '+15555550199',
        ]);
        $campaignRecipientCount = ReviewRequestCampaignRecipient::query()->count();

        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);

        Livewire::test(EditReviewRequestSendingSetting::class, ['record' => $setting->id])
            ->callAction('sendTestSms', [
                'recipient_phone' => 'abc',
            ])
            ->assertHasActionErrors(['recipient_phone']);

        Livewire::test(EditReviewRequestSendingSetting::class, ['record' => $setting->id])
            ->callAction('sendTestSms', [
                'recipient_phone' => '+15555550123',
                'message' => 'This is a test SMS from your Greplio review request settings.',
            ])
            ->assertHasNoActionErrors();

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/Accounts/ACTESTTENANT/Messages.json')
            && $request->hasHeader('Authorization', 'Basic '.base64_encode('ACTESTTENANT:tenant-twilio-token'))
            && $request['To'] === '+15555550123');
        $this->assertSame($campaignRecipientCount, ReviewRequestCampaignRecipient::query()->count());
    }

    public function test_test_sms_is_hidden_and_sends_nothing_when_twilio_readiness_is_missing(): void
    {
        Http::fake();
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEW_REQUEST_SETTINGS,
        ]);
        $setting = ReviewRequestSendingSetting::factory()->create([
            'tenant_id' => $tenant->id,
            'sms_enabled' => true,
            'twilio_account_sid_encrypted' => 'ACTESTTENANT',
            'twilio_auth_token_encrypted' => null,
            'twilio_from_number' => '+15555550199',
        ]);
        $campaignRecipientCount = ReviewRequestCampaignRecipient::query()->count();

        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);

        Livewire::test(EditReviewRequestSendingSetting::class, ['record' => $setting->id])
            /* Test SMS is only offered when SMS has enough configuration to test. */
            ->assertActionHidden('sendTestSms')
            ->assertDontSee('ACTESTTENANT');

        Http::assertNothingSent();
        $this->assertSame($campaignRecipientCount, ReviewRequestCampaignRecipient::query()->count());
    }
}
