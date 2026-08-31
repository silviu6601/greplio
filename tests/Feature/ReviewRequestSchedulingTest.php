<?php

namespace Tests\Feature;

use App\Constants\ReviewRequestCampaignStatus;
use App\Constants\ReviewRequestChannel;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\ReviewRequestCampaigns\Pages\EditReviewRequestCampaign;
use App\Mail\Greplio\ReviewRequestMail;
use App\Models\Location;
use App\Models\ReviewRequestCampaign;
use App\Models\ReviewRequestRecipient;
use App\Models\ReviewRequestSendingSetting;
use App\Services\Greplio\ReviewRequestCampaignService;
use Filament\Facades\Filament;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;

class ReviewRequestSchedulingTest extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.greplio.review_request_sending.enabled', true);
        config()->set('services.greplio.review_request_sending.quiet_hours_start', '00:00');
        config()->set('services.greplio.review_request_sending.quiet_hours_end', '23:59');
    }

    public function test_schedule_action_accepts_valid_timezone_and_rejects_invalid_timezone(): void
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEW_REQUESTS,
            TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEW_REQUESTS,
            TenancyPermissionConstants::PERMISSION_SEND_REVIEW_REQUESTS,
        ]);
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        ReviewRequestSendingSetting::factory()->readyForEmail()->create(['tenant_id' => $tenant->id]);
        $campaign = ReviewRequestCampaign::factory()->ready()->create([
            'location_id' => $location->id,
            'channel' => ReviewRequestChannel::EMAIL,
        ]);
        $recipient = ReviewRequestRecipient::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'email_consent' => true,
        ]);
        app(ReviewRequestCampaignService::class)->attachRecipient($campaign, $recipient);

        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);

        Livewire::test(EditReviewRequestCampaign::class, ['record' => $campaign->id])
            ->callAction('schedule', [
                'scheduled_at' => now()->addDay()->toDateTimeString(),
                'scheduled_timezone' => 'Europe/Bucharest',
            ])
            ->assertHasNoActionErrors();

        $this->assertSame('Europe/Bucharest', $campaign->refresh()->scheduled_timezone);

        $campaign->update(['status' => ReviewRequestCampaignStatus::READY]);

        Livewire::test(EditReviewRequestCampaign::class, ['record' => $campaign->id])
            ->callAction('schedule', [
                'scheduled_at' => now()->addDay()->toDateTimeString(),
                'scheduled_timezone' => 'Not/AZone',
            ])
            ->assertHasActionErrors(['scheduled_timezone']);
    }

    public function test_schedule_timezone_default_uses_app_timezone_fallback(): void
    {
        config()->set('app.timezone', 'Europe/Bucharest');
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEW_REQUESTS,
            TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEW_REQUESTS,
            TenancyPermissionConstants::PERMISSION_SEND_REVIEW_REQUESTS,
        ]);
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        ReviewRequestSendingSetting::factory()->readyForEmail()->create(['tenant_id' => $tenant->id]);
        $campaign = ReviewRequestCampaign::factory()->ready()->create([
            'location_id' => $location->id,
            'channel' => ReviewRequestChannel::EMAIL,
        ]);
        app(ReviewRequestCampaignService::class)->attachRecipient($campaign, ReviewRequestRecipient::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'email_consent' => true,
        ]));

        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);

        Livewire::test(EditReviewRequestCampaign::class, ['record' => $campaign->id])
            ->mountAction('schedule')
            ->assertSchemaStateSet(['scheduled_timezone' => 'Europe/Bucharest']);
    }

    public function test_schedule_action_stores_selected_local_time_as_utc_instant(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-06-09 12:00:00', 'UTC'));
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEW_REQUESTS,
            TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_MANAGE_REVIEW_REQUESTS,
            TenancyPermissionConstants::PERMISSION_SEND_REVIEW_REQUESTS,
        ]);
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        ReviewRequestSendingSetting::factory()->readyForEmail()->create(['tenant_id' => $tenant->id]);
        $campaign = ReviewRequestCampaign::factory()->ready()->create([
            'location_id' => $location->id,
            'channel' => ReviewRequestChannel::EMAIL,
        ]);
        app(ReviewRequestCampaignService::class)->attachRecipient($campaign, ReviewRequestRecipient::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'email_consent' => true,
        ]));

        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);

        Livewire::test(EditReviewRequestCampaign::class, ['record' => $campaign->id])
            ->callAction('schedule', [
                'scheduled_at' => '2026-06-09 16:36:00',
                'scheduled_timezone' => 'Europe/Bucharest',
            ])
            ->assertHasNoActionErrors();

        $campaign->refresh();
        $this->assertSame('2026-06-09 13:36:00', $campaign->scheduled_at->utc()->format('Y-m-d H:i:s'));
        $this->assertSame('2026-06-09 16:36:00', $campaign->scheduledAtInTimezone()->format('Y-m-d H:i:s'));
        Carbon::setTestNow();
    }

    public function test_scheduled_command_uses_utc_instant_for_europe_bucharest_campaign(): void
    {
        Mail::fake();
        Carbon::setTestNow(Carbon::parse('2026-06-09 12:35:00', 'UTC'));

        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        ReviewRequestSendingSetting::factory()->readyForEmail()->create([
            'tenant_id' => $tenant->id,
            'from_email' => 'reviews@example.com',
        ]);
        $campaign = ReviewRequestCampaign::factory()->create([
            'location_id' => $location->id,
            'channel' => ReviewRequestChannel::EMAIL,
            'status' => ReviewRequestCampaignStatus::SCHEDULED,
            'scheduled_at' => ReviewRequestCampaign::scheduledLocalTimeToUtc('2026-06-09 15:36:00', 'Europe/Bucharest'),
            'scheduled_timezone' => 'Europe/Bucharest',
        ]);
        app(ReviewRequestCampaignService::class)->attachRecipient($campaign, ReviewRequestRecipient::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'email_consent' => true,
        ]));

        $this->artisan('greplio:send-scheduled-review-request-campaigns')->assertExitCode(0);
        Mail::assertNothingSent();
        $this->assertSame(ReviewRequestCampaignStatus::SCHEDULED, $campaign->refresh()->status);

        Carbon::setTestNow(Carbon::parse('2026-06-09 12:36:00', 'UTC'));

        $this->artisan('greplio:send-scheduled-review-request-campaigns')->assertExitCode(0);
        Mail::assertSent(ReviewRequestMail::class, 1);
        $this->assertSame(ReviewRequestCampaignStatus::COMPLETED, $campaign->refresh()->status);
        Carbon::setTestNow();
    }

    public function test_scheduled_command_sends_due_campaigns_and_skips_future_campaigns(): void
    {
        Mail::fake();

        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        ReviewRequestSendingSetting::factory()->readyForEmail()->create([
            'tenant_id' => $tenant->id,
            'from_email' => 'reviews@example.com',
        ]);
        $dueCampaign = ReviewRequestCampaign::factory()->create([
            'location_id' => $location->id,
            'channel' => ReviewRequestChannel::EMAIL,
            'status' => ReviewRequestCampaignStatus::SCHEDULED,
            'scheduled_at' => now()->subMinute(),
            'scheduled_timezone' => config('app.timezone'),
        ]);
        $futureCampaign = ReviewRequestCampaign::factory()->create([
            'location_id' => $location->id,
            'channel' => ReviewRequestChannel::EMAIL,
            'status' => ReviewRequestCampaignStatus::SCHEDULED,
            'scheduled_at' => now()->addHour(),
            'scheduled_timezone' => config('app.timezone'),
        ]);
        $dueRecipient = ReviewRequestRecipient::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'email_consent' => true,
        ]);
        $futureRecipient = ReviewRequestRecipient::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'email_consent' => true,
        ]);

        app(ReviewRequestCampaignService::class)->attachRecipient($dueCampaign, $dueRecipient);
        app(ReviewRequestCampaignService::class)->attachRecipient($futureCampaign, $futureRecipient);
        $dueCampaignRecipient = $dueCampaign->campaignRecipients()->firstOrFail();

        $this->artisan('greplio:send-scheduled-review-request-campaigns')
            ->assertExitCode(0);

        Mail::assertSent(
            ReviewRequestMail::class,
            fn (ReviewRequestMail $mail): bool => $mail->campaignRecipient->is($dueCampaignRecipient),
        );
        $this->assertSame(ReviewRequestCampaignStatus::COMPLETED, $dueCampaign->refresh()->status);
        $this->assertNotNull($dueCampaign->last_sent_at);
        $this->assertSame(ReviewRequestCampaignStatus::SCHEDULED, $futureCampaign->refresh()->status);
        $this->assertNull($futureCampaign->last_sent_at);
    }

    public function test_scheduled_command_fails_due_campaign_when_readiness_is_missing(): void
    {
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        $campaign = ReviewRequestCampaign::factory()->create([
            'location_id' => $location->id,
            'status' => ReviewRequestCampaignStatus::SCHEDULED,
            'scheduled_at' => now()->subMinute(),
        ]);

        $this->artisan('greplio:send-scheduled-review-request-campaigns')
            ->assertExitCode(0);

        $campaign->refresh();

        $this->assertSame(ReviewRequestCampaignStatus::FAILED, $campaign->status);
        $this->assertArrayHasKey('scheduled_send_failure', $campaign->metadata);
    }

    public function test_scheduled_command_does_not_duplicate_completed_sends(): void
    {
        Mail::fake();

        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        ReviewRequestSendingSetting::factory()->readyForEmail()->create([
            'tenant_id' => $tenant->id,
            'from_name' => 'Client Reviews',
            'from_email' => 'reviews@example.com',
        ]);
        $campaign = ReviewRequestCampaign::factory()->create([
            'location_id' => $location->id,
            'channel' => ReviewRequestChannel::EMAIL,
            'status' => ReviewRequestCampaignStatus::SCHEDULED,
            'scheduled_at' => now()->subMinute(),
            'scheduled_timezone' => config('app.timezone'),
        ]);
        $recipient = ReviewRequestRecipient::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'email_consent' => true,
        ]);
        app(ReviewRequestCampaignService::class)->attachRecipient($campaign, $recipient);

        $this->artisan('greplio:send-scheduled-review-request-campaigns')->assertExitCode(0);
        $this->artisan('greplio:send-scheduled-review-request-campaigns')->assertExitCode(0);

        Mail::assertSent(ReviewRequestMail::class, 1);
        $this->assertSame(ReviewRequestCampaignStatus::COMPLETED, $campaign->refresh()->status);
    }
}
