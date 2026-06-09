<?php

namespace Tests\Feature;

use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\ReviewRequestSendingSettings\Pages\EditReviewRequestSendingSetting;
use App\Mail\Greplio\ReviewRequestTestMail;
use App\Models\ReviewRequestCampaignRecipient;
use App\Models\ReviewRequestSendingSetting;
use Filament\Facades\Filament;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;

class ReviewRequestTestSenderSettingsTest extends FeatureTest
{
    public function test_test_email_and_sms_actions_are_visible_and_use_fakes(): void
    {
        Mail::fake();
        Http::fake([
            'api.twilio.com/*' => Http::response(['sid' => 'SMTESTSETTINGS'], 201),
        ]);

        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEW_REQUEST_SETTINGS,
        ]);
        $setting = ReviewRequestSendingSetting::factory()->readyForEmail()->readyForSms()->create([
            'tenant_id' => $tenant->id,
            'from_name' => 'Tenant Reviews',
            'from_email' => 'reviews@example.test',
            'smtp_host' => 'smtp.example.test',
            'smtp_password_encrypted' => 'smtp-test-secret',
            'twilio_account_sid_encrypted' => 'ACTESTSETTINGS',
            'twilio_auth_token_encrypted' => 'twilio-test-secret',
            'twilio_from_number' => '+15555550199',
        ]);
        $campaignRecipientCount = ReviewRequestCampaignRecipient::query()->count();

        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);

        Livewire::test(EditReviewRequestSendingSetting::class, ['record' => $setting->id])
            ->assertSee('Send Test Email')
            ->assertSee('Send Test SMS')
            ->callAction('sendTestEmail', [
                'recipient_email' => 'owner@example.test',
                'subject' => 'Greplio test email',
                'message' => 'This is a test email from your Greplio review request settings.',
            ])
            ->assertHasNoActionErrors()
            ->callAction('sendTestSms', [
                'recipient_phone' => '+15555550123',
                'message' => 'This is a test SMS from your Greplio review request settings.',
            ])
            ->assertHasNoActionErrors()
            ->assertDontSee('smtp-test-secret')
            ->assertDontSee('twilio-test-secret');

        Mail::assertSent(ReviewRequestTestMail::class, 1);
        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/Accounts/ACTESTSETTINGS/Messages.json')
            && $request['To'] === '+15555550123');
        $this->assertSame($campaignRecipientCount, ReviewRequestCampaignRecipient::query()->count());
    }
}
