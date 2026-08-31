<?php

namespace Tests\Feature;

use App\Constants\ReviewRequestCampaignStatus;
use App\Constants\ReviewRequestChannel;
use App\Constants\ReviewRequestRecipientStatus;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\ReviewRequestCampaigns\Pages\EditReviewRequestCampaign;
use App\Filament\Dashboard\Resources\ReviewRequestCampaigns\RelationManagers\CampaignRecipientsRelationManager;
use App\Models\Location;
use App\Models\ReviewRequestCampaign;
use App\Models\ReviewRequestCampaignRecipient;
use App\Models\ReviewRequestRecipient;
use App\Models\ReviewRequestSendingSetting;
use App\Services\Greplio\ReviewRequestCampaignService;
use App\Services\Greplio\ReviewRequestSendingReadinessService;
use Filament\Facades\Filament;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

class ReviewRequestReadinessTest extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.greplio.review_request_sending.enabled', true);
    }

    public function test_selected_pending_sms_lead_counts_as_eligible(): void
    {
        [$campaign] = $this->readySmsCampaignWithRecipient();

        $readiness = app(ReviewRequestSendingReadinessService::class)->check($campaign->tenant, $campaign);

        $this->assertTrue($readiness['is_ready']);
        $this->assertSame(1, $readiness['selected_eligible_leads_count']);
        $this->assertSame('1', $readiness['checklist']['selected_eligible_leads']['message']);
    }

    public function test_deselected_sms_lead_does_not_count(): void
    {
        [$campaign, , $campaignRecipient] = $this->readySmsCampaignWithRecipient();
        $campaignRecipient->update(['is_selected' => false]);

        $readiness = app(ReviewRequestSendingReadinessService::class)->check($campaign->tenant, $campaign);

        $this->assertFalse($readiness['is_ready']);
        $this->assertSame(0, $readiness['selected_eligible_leads_count']);
        $this->assertContains('No selected eligible leads', $readiness['errors']);
    }

    public function test_opted_out_sms_lead_does_not_count(): void
    {
        [$campaign, $recipient] = $this->readySmsCampaignWithRecipient();
        $recipient->update(['sms_opted_out_at' => now()]);

        $readiness = app(ReviewRequestSendingReadinessService::class)->check($campaign->tenant, $campaign);

        $this->assertSame(0, $readiness['selected_eligible_leads_count']);
    }

    public function test_selected_pending_email_lead_counts_as_eligible(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        ReviewRequestSendingSetting::factory()->readyForEmail()->create(['tenant_id' => $tenant->id]);
        $campaign = ReviewRequestCampaign::factory()->ready()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'channel' => ReviewRequestChannel::EMAIL,
        ]);
        $recipient = ReviewRequestRecipient::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'email' => 'ready@example.com',
            'email_consent' => true,
            'email_opted_out_at' => null,
            'opted_out_at' => null,
        ]);
        app(ReviewRequestCampaignService::class)->attachRecipient($campaign, $recipient);

        $readiness = app(ReviewRequestSendingReadinessService::class)->check($campaign->tenant, $campaign);

        $this->assertTrue($readiness['is_ready']);
        $this->assertSame(1, $readiness['selected_eligible_leads_count']);
    }

    public function test_already_sent_campaign_recipient_is_not_counted_for_duplicate_resend(): void
    {
        [$campaign, , $campaignRecipient] = $this->readySmsCampaignWithRecipient();
        $campaignRecipient->update([
            'status' => ReviewRequestRecipientStatus::SENT,
            'sent_at' => now(),
        ]);

        $readiness = app(ReviewRequestSendingReadinessService::class)->check($campaign->tenant, $campaign);

        $this->assertFalse($readiness['is_ready']);
        $this->assertSame(0, $readiness['selected_eligible_leads_count']);
    }

    public function test_send_now_action_is_enabled_when_readiness_is_ready(): void
    {
        Http::fake([
            'api.twilio.com/*' => Http::response(['sid' => 'SMREADY'], 201),
        ]);
        [$campaign] = $this->readySmsCampaignWithRecipient();
        $user = $this->createUser($campaign->tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEW_REQUESTS,
            TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEW_REQUESTS,
            TenancyPermissionConstants::PERMISSION_SEND_REVIEW_REQUESTS,
        ]);

        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($campaign->tenant);

        Livewire::test(EditReviewRequestCampaign::class, ['record' => $campaign->id])
            ->callAction('send')
            ->assertHasNoActionErrors();

        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/Accounts/ACTENANTREADY/Messages.json'));
        $this->assertSame(ReviewRequestCampaignStatus::COMPLETED, $campaign->refresh()->status);
    }

    public function test_schedule_action_is_enabled_when_readiness_is_ready(): void
    {
        [$campaign] = $this->readySmsCampaignWithRecipient();
        $user = $this->createUser($campaign->tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEW_REQUESTS,
            TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEW_REQUESTS,
            TenancyPermissionConstants::PERMISSION_SEND_REVIEW_REQUESTS,
        ]);

        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($campaign->tenant);

        Livewire::test(EditReviewRequestCampaign::class, ['record' => $campaign->id])
            ->callAction('schedule', [
                'scheduled_at' => now()->addDay(),
                'scheduled_timezone' => config('app.timezone'),
            ])
            ->assertHasNoActionErrors();

        $this->assertSame(ReviewRequestCampaignStatus::SCHEDULED, $campaign->refresh()->status);
        $this->assertNotNull($campaign->scheduled_at);
    }

    public function test_not_ready_campaign_shows_exact_reason_and_ready_campaign_hides_warning(): void
    {
        [$campaign] = $this->readySmsCampaignWithRecipient();
        $user = $this->createUser($campaign->tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEW_REQUESTS,
            TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEW_REQUESTS,
            TenancyPermissionConstants::PERMISSION_SEND_REVIEW_REQUESTS,
        ]);

        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($campaign->tenant);

        Livewire::test(EditReviewRequestCampaign::class, ['record' => $campaign->id])
            ->assertDontSee('Sending is not ready yet')
            ->assertSee('Ready to send')
            ->assertSee('Ready to send to 1 selected leads.');

        ReviewRequestCampaignRecipient::query()->where('campaign_id', $campaign->id)->update(['is_selected' => false]);

        Livewire::test(EditReviewRequestCampaign::class, ['record' => $campaign->id])
            ->assertSee('Sending is not ready yet')
            ->assertSee('No selected eligible leads');
    }

    public function test_readiness_updates_after_manual_lead_add(): void
    {
        [$campaign] = $this->readySmsCampaignWithoutRecipient();
        $user = $this->createUser($campaign->tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEW_REQUESTS,
            TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEW_REQUESTS,
            TenancyPermissionConstants::PERMISSION_SEND_REVIEW_REQUESTS,
        ]);

        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($campaign->tenant);

        Livewire::test(EditReviewRequestCampaign::class, ['record' => $campaign->id])
            ->assertSee('No selected eligible leads');

        Livewire::test(CampaignRecipientsRelationManager::class, [
            'ownerRecord' => $campaign,
            'pageClass' => EditReviewRequestCampaign::class,
        ])
            ->callTableAction('addLead', null, [
                'first_name' => 'Sam',
                'last_name' => 'Ready',
                'phone' => '+15555550124',
                'sms_consent' => true,
                'email_consent' => false,
                'channel_preference' => 'sms',
                'consent_source' => 'manual',
                'consented_at' => now()->toDateTimeString(),
            ])
            ->assertHasNoTableActionErrors();

        Livewire::test(EditReviewRequestCampaign::class, ['record' => $campaign->id])
            ->assertSee('Ready to send')
            ->assertSee('Ready to send to 1 selected leads.');
    }

    public function test_readiness_updates_after_csv_import(): void
    {
        [$campaign] = $this->readySmsCampaignWithoutRecipient();
        $user = $this->createUser($campaign->tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEW_REQUESTS,
            TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEW_REQUESTS,
            TenancyPermissionConstants::PERMISSION_SEND_REVIEW_REQUESTS,
        ]);

        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($campaign->tenant);

        Livewire::test(CampaignRecipientsRelationManager::class, [
            'ownerRecord' => $campaign,
            'pageClass' => EditReviewRequestCampaign::class,
        ])
            ->callTableAction('pasteCsv', null, [
                'csv_content' => implode("\n", [
                    'first_name,last_name,email,phone,email_consent,sms_consent,channel_preference,consent_source,consented_at,consent_note',
                    'Csv,Ready,,+15555550125,no,yes,sms,csv,2026-06-01 10:00:00,Asked at checkout',
                ]),
            ])
            ->assertHasNoTableActionErrors();

        Livewire::test(EditReviewRequestCampaign::class, ['record' => $campaign->id])
            ->assertSee('Ready to send')
            ->assertSee('Ready to send to 1 selected leads.');
    }

    /**
     * @return array{0: ReviewRequestCampaign, 1: ReviewRequestRecipient, 2: ReviewRequestCampaignRecipient}
     */
    private function readySmsCampaignWithRecipient(): array
    {
        [$campaign] = $this->readySmsCampaignWithoutRecipient();
        $recipient = ReviewRequestRecipient::factory()->create([
            'tenant_id' => $campaign->tenant_id,
            'location_id' => $campaign->location_id,
            'phone' => '+15555550123',
            'sms_consent' => true,
            'sms_opted_out_at' => null,
            'opted_out_at' => null,
        ]);
        $campaignRecipient = app(ReviewRequestCampaignService::class)->attachRecipient($campaign, $recipient);

        return [$campaign->refresh(), $recipient->refresh(), $campaignRecipient->refresh()];
    }

    /**
     * @return array{0: ReviewRequestCampaign}
     */
    private function readySmsCampaignWithoutRecipient(): array
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        ReviewRequestSendingSetting::factory()->readyForSms()->create([
            'tenant_id' => $tenant->id,
            'twilio_account_sid_encrypted' => 'ACTENANTREADY',
            'twilio_auth_token_encrypted' => 'tenant-ready-token',
            'twilio_from_number' => '+15555550199',
        ]);
        $campaign = ReviewRequestCampaign::factory()->sms()->ready()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'review_url' => 'https://search.google.com/local/writereview?placeid=ChIJReadyPlace123',
            'review_url_source' => 'location_place_id',
        ]);

        return [$campaign->refresh()];
    }
}
