<?php

namespace Tests\Feature;

use App\Constants\AlertNotificationChannel;
use App\Constants\GreplioAlertType;
use App\Models\AlertNotificationPreference;
use App\Models\Location;
use App\Models\LocationUserAssignment;
use App\Models\Review;
use App\Models\ReviewRequestSendingSetting;
use App\Models\User;
use App\Models\WeeklyReportDelivery;
use Carbon\Carbon;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;

class WeeklyReportDeliveryChannelsTest extends FeatureTest
{
    public function test_sms_weekly_report_notice_sends_when_configured_and_preferred(): void
    {
        Mail::fake();
        Http::fake(['api.twilio.com/*' => Http::response(['sid' => 'SM123'], 201)]);
        [$tenant, $location] = $this->fixture();
        ReviewRequestSendingSetting::factory()->readyForSms()->create(['tenant_id' => $tenant->id]);
        $user = $this->reportUser($tenant, $location, ['phone_number' => '+40712345678']);
        $this->enablePreference($tenant, $user, AlertNotificationChannel::SMS);

        $this->artisan("greplio:send-weekly-reports --tenant={$tenant->id} --channels=sms")->assertSuccessful();

        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), 'api.twilio.com')
            && str_contains((string) $request['Body'], '1 locations')
            && ! str_contains((string) $request['Body'], 'Private customer text'));
        $this->assertDelivery($user, AlertNotificationChannel::SMS, 'sent');
    }

    public function test_sms_notice_skips_when_sender_missing_or_preference_disabled(): void
    {
        Mail::fake();
        Http::preventStrayRequests();
        [$tenant, $location] = $this->fixture();
        $missingSender = $this->reportUser($tenant, $location, ['phone_number' => '+40712345678']);
        $disabledPreference = $this->reportUser($tenant, $location, ['phone_number' => '+40712345679']);
        $this->enablePreference($tenant, $missingSender, AlertNotificationChannel::SMS);
        $this->disablePreference($tenant, $disabledPreference, AlertNotificationChannel::SMS);

        $this->artisan("greplio:send-weekly-reports --tenant={$tenant->id} --channels=sms")->assertSuccessful();

        $this->assertSame('sender_not_configured', $this->assertDelivery($missingSender, AlertNotificationChannel::SMS, 'skipped')->metadata['reason']);
        $this->assertSame('preference_disabled', $this->assertDelivery($disabledPreference, AlertNotificationChannel::SMS, 'skipped')->metadata['reason']);
    }

    public function test_slack_and_teams_notices_send_safe_summary_cards(): void
    {
        Mail::fake();
        Http::fake([
            'hooks.slack.com/*' => Http::response('ok'),
            'example.webhook.office.com/*' => Http::response('ok'),
        ]);
        [$tenant, $location] = $this->fixture();
        ReviewRequestSendingSetting::factory()->readyForSlack()->readyForTeams()->create(['tenant_id' => $tenant->id]);
        $user = $this->reportUser($tenant, $location);
        $this->enablePreference($tenant, $user, AlertNotificationChannel::SLACK);
        $this->enablePreference($tenant, $user, AlertNotificationChannel::TEAMS);

        $this->artisan("greplio:send-weekly-reports --tenant={$tenant->id} --channels=slack,teams")->assertSuccessful();

        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), 'hooks.slack.com')
            && str_contains(json_encode($request->data()), '1 accessible location')
            && ! str_contains(json_encode($request->data()), 'Private customer text')
            && ! str_contains(json_encode($request->data()), 'secret'));
        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), 'example.webhook.office.com')
            && str_contains(json_encode($request->data()), '1 accessible location')
            && ! str_contains(json_encode($request->data()), 'Private customer text')
            && ! str_contains(json_encode($request->data()), 'secret'));
        $this->assertDelivery($user, AlertNotificationChannel::SLACK, 'sent');
        $this->assertDelivery($user, AlertNotificationChannel::TEAMS, 'sent');
    }

    public function test_webhook_notices_skip_when_disabled_missing_or_preference_disabled(): void
    {
        Mail::fake();
        Http::preventStrayRequests();
        [$tenant, $location] = $this->fixture();
        ReviewRequestSendingSetting::factory()->create([
            'tenant_id' => $tenant->id,
            'slack_enabled' => true,
            'slack_webhook_url_encrypted' => null,
            'teams_enabled' => false,
        ]);
        $user = $this->reportUser($tenant, $location);
        $disabledPreference = $this->reportUser($tenant, $location);
        $this->enablePreference($tenant, $user, AlertNotificationChannel::SLACK);
        $this->enablePreference($tenant, $user, AlertNotificationChannel::TEAMS);
        $this->disablePreference($tenant, $disabledPreference, AlertNotificationChannel::SLACK);

        $this->artisan("greplio:send-weekly-reports --tenant={$tenant->id} --channels=slack,teams")->assertSuccessful();

        $this->assertSame('slack_not_configured', $this->assertDelivery($user, AlertNotificationChannel::SLACK, 'skipped')->metadata['reason']);
        $this->assertSame('sender_disabled', $this->assertDelivery($user, AlertNotificationChannel::TEAMS, 'skipped')->metadata['reason']);
        $this->assertSame('preference_disabled', $this->assertDelivery($disabledPreference, AlertNotificationChannel::SLACK, 'skipped')->metadata['reason']);
    }

    public function test_channel_idempotency_and_failed_retry_are_safe(): void
    {
        Mail::fake();
        Http::fake(['hooks.slack.com/*' => Http::sequence()->push('secret webhook failure', 500)->push('ok')]);
        [$tenant, $location] = $this->fixture();
        ReviewRequestSendingSetting::factory()->readyForSlack()->create(['tenant_id' => $tenant->id]);
        $user = $this->reportUser($tenant, $location);
        $this->enablePreference($tenant, $user, AlertNotificationChannel::SLACK);

        $this->artisan("greplio:send-weekly-reports --tenant={$tenant->id} --channels=slack")->assertSuccessful();
        $failed = $this->assertDelivery($user, AlertNotificationChannel::SLACK, 'failed');
        $this->assertStringNotContainsString('https://hooks.slack.com', $failed->error_message);

        $this->artisan("greplio:send-weekly-reports --tenant={$tenant->id} --channels=slack")->assertSuccessful();
        $this->artisan("greplio:send-weekly-reports --tenant={$tenant->id} --channels=slack")->assertSuccessful();

        Http::assertSentCount(2);
        $this->assertSame(1, WeeklyReportDelivery::query()
            ->where('user_id', $user->id)
            ->where('channel', AlertNotificationChannel::SLACK)
            ->where('status', 'sent')
            ->count());
    }

    public function test_unassigned_user_receives_no_channel_notice(): void
    {
        Mail::fake();
        Http::preventStrayRequests();
        [$tenant] = $this->fixture();
        ReviewRequestSendingSetting::factory()->readyForSlack()->create(['tenant_id' => $tenant->id]);
        $user = $this->createUser($tenant, attributes: ['email' => $this->email('unassigned')]);
        $this->enablePreference($tenant, $user, AlertNotificationChannel::SLACK);

        $this->artisan("greplio:send-weekly-reports --tenant={$tenant->id} --channels=slack")->assertSuccessful();

        $this->assertSame(0, WeeklyReportDelivery::query()->where('user_id', $user->id)->count());
    }

    private function fixture(): array
    {
        Carbon::setTestNow(Carbon::parse('2026-06-10 12:00:00', 'UTC'));
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id, 'name' => 'Alpha']);
        $foreignLocation = Location::factory()->create(['name' => 'Foreign']);

        Review::factory()->create([
            'location_id' => $location->id,
            'rating' => 5,
            'review_text' => 'Private customer text',
            'reviewed_at' => Carbon::parse('2026-06-03 12:00:00', 'UTC'),
        ]);
        Review::factory()->create([
            'location_id' => $foreignLocation->id,
            'rating' => 1,
            'review_text' => 'Foreign private text',
            'reviewed_at' => Carbon::parse('2026-06-03 12:00:00', 'UTC'),
        ]);

        return [$tenant, $location];
    }

    private function reportUser($tenant, Location $location, array $attributes = []): User
    {
        $user = $this->createUser($tenant, attributes: [
            'email' => $this->email('report-user'),
            ...$attributes,
        ]);

        LocationUserAssignment::query()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'user_id' => $user->id,
            'receives_reports' => true,
        ]);

        return $user;
    }

    private function enablePreference($tenant, User $user, string $channel): void
    {
        AlertNotificationPreference::query()->create([
            'tenant_id' => $tenant->id,
            'user_id' => $user->id,
            'channel' => $channel,
            'alert_type' => GreplioAlertType::WEEKLY_REPORT,
            'enabled' => true,
        ]);
    }

    private function disablePreference($tenant, User $user, string $channel): void
    {
        AlertNotificationPreference::query()->create([
            'tenant_id' => $tenant->id,
            'user_id' => $user->id,
            'channel' => $channel,
            'alert_type' => GreplioAlertType::WEEKLY_REPORT,
            'enabled' => false,
        ]);
    }

    private function assertDelivery(User $user, string $channel, string $status): WeeklyReportDelivery
    {
        $delivery = WeeklyReportDelivery::query()
            ->where('user_id', $user->id)
            ->where('channel', $channel)
            ->firstOrFail();

        $this->assertSame($status, $delivery->status);
        $this->assertStringNotContainsString('secret', json_encode($delivery->metadata));
        $this->assertStringNotContainsString('hooks.slack.com', (string) $delivery->destination_snapshot);

        return $delivery;
    }

    private function email(string $prefix): string
    {
        return $prefix.'-'.str()->uuid().'@example.test';
    }
}
