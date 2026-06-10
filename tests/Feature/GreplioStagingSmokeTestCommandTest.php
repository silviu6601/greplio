<?php

namespace Tests\Feature;

use App\Models\AlertNotificationDelivery;
use App\Models\Location;
use App\Models\Review;
use App\Models\ReviewRequestAsset;
use App\Models\ReviewRequestCampaign;
use App\Models\ReviewRequestSendingSetting;
use App\Models\Tenant;
use App\Models\WeeklyReportDelivery;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;

class GreplioStagingSmokeTestCommandTest extends FeatureTest
{
    public function test_command_is_registered_with_description(): void
    {
        $this->artisan('list greplio')
            ->expectsOutputToContain('greplio:staging-smoke-test')
            ->assertSuccessful();

        $source = file_get_contents(app_path('Console/Commands/GreplioStagingSmokeTestCommand.php'));

        $this->assertStringContainsString('Run read-only Greplio staging deploy smoke checks without sending external requests.', $source);
    }

    public function test_command_runs_without_selected_tenant(): void
    {
        $this->artisan('greplio:staging-smoke-test')
            ->expectsOutputToContain('No tenant selected')
            ->assertExitCode(0);
    }

    public function test_command_runs_with_selected_tenant_and_counts_data(): void
    {
        $tenant = $this->createTenant();
        Location::factory()->create(['tenant_id' => $tenant->id]);
        ReviewRequestSendingSetting::factory()->create([
            'tenant_id' => $tenant->id,
            'smtp_password_encrypted' => 'smtp-secret-value',
            'twilio_auth_token_encrypted' => 'twilio-secret-value',
            'slack_webhook_url_encrypted' => 'https://hooks.slack.com/services/secret/path',
            'teams_webhook_url_encrypted' => 'https://outlook.office.com/webhook/secret/path',
        ]);

        $this->artisan('greplio:staging-smoke-test --tenant='.$tenant->id)
            ->expectsOutputToContain('Selected tenant exists')
            ->expectsOutputToContain('locations count checked')
            ->doesntExpectOutputToContain('smtp-secret-value')
            ->doesntExpectOutputToContain('twilio-secret-value')
            ->doesntExpectOutputToContain('https://hooks.slack.com/services/secret/path')
            ->doesntExpectOutputToContain('https://outlook.office.com/webhook/secret/path')
            ->assertExitCode(0);
    }

    public function test_json_output_is_valid_and_structured(): void
    {
        $tenant = $this->createTenant();

        $exitCode = Artisan::call('greplio:staging-smoke-test', [
            '--json' => true,
            '--tenant' => $tenant->uuid,
        ]);

        $this->assertSame(0, $exitCode);
        $payload = json_decode(Artisan::output(), true);

        $this->assertIsArray($payload);
        $this->assertArrayHasKey('status', $payload);
        $this->assertArrayHasKey('summary', $payload);
        $this->assertArrayHasKey('checks', $payload);
        $this->assertArrayHasKey('pass', $payload['summary']);
        $this->assertArrayHasKey('warn', $payload['summary']);
        $this->assertArrayHasKey('fail', $payload['summary']);
    }

    public function test_missing_app_url_returns_failure_exit_code(): void
    {
        config()->set('app.url', '');

        $exitCode = Artisan::call('greplio:staging-smoke-test', [
            '--json' => true,
        ]);

        $this->assertSame(1, $exitCode);
        $this->assertSame('fail', json_decode(Artisan::output(), true)['status']);
    }

    public function test_command_does_not_send_external_requests_and_is_read_only_by_default(): void
    {
        Mail::fake();
        Http::preventStrayRequests();
        $tenant = $this->createTenant();
        Location::factory()->create(['tenant_id' => $tenant->id]);

        $before = $this->counts();

        $this->artisan('greplio:staging-smoke-test --tenant='.$tenant->id)
            ->assertExitCode(0);

        Mail::assertNothingSent();
        Mail::assertNothingQueued();
        Http::assertNothingSent();
        $this->assertSame($before, $this->counts());
    }

    public function test_unknown_tenant_returns_failure_exit_code(): void
    {
        $exitCode = Artisan::call('greplio:staging-smoke-test', [
            '--tenant' => 'missing-tenant',
            '--json' => true,
        ]);

        $this->assertSame(1, $exitCode);
        $payload = json_decode(Artisan::output(), true);
        $this->assertSame('fail', $payload['status']);
        $this->assertSame('tenant.selected', collect($payload['checks'])->firstWhere('status', 'fail')['check']);
    }

    public function test_docs_mention_smoke_test_command(): void
    {
        $docs = file_get_contents(base_path('docs/greplio-staging-deploy-readiness.md'))."\n"
            .file_get_contents(base_path('docs/greplio-operations-readiness.md'));

        $this->assertStringContainsString('greplio:staging-smoke-test', $docs);
        $this->assertStringContainsString('--json', $docs);
    }

    /**
     * @return array<string, int>
     */
    private function counts(): array
    {
        return [
            'tenants' => Tenant::query()->count(),
            'locations' => Location::query()->count(),
            'reviews' => Review::query()->count(),
            'review_requests' => ReviewRequestCampaign::query()->count(),
            'qr_assets' => ReviewRequestAsset::query()->count(),
            'notification_deliveries' => AlertNotificationDelivery::query()->count(),
            'weekly_report_deliveries' => WeeklyReportDelivery::query()->count(),
        ];
    }
}
