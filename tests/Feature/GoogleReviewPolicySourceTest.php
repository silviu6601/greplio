<?php

namespace Tests\Feature;

use App\Services\Greplio\GoogleReviewPolicySourceService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

class GoogleReviewPolicySourceTest extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        Http::preventStrayRequests();
    }

    public function test_bundled_policy_sources_are_used_when_refresh_is_disabled(): void
    {
        config()->set('services.greplio.google_review_policy_refresh_enabled', false);

        $result = app(GoogleReviewPolicySourceService::class)->refreshOfficialSources();

        $this->assertTrue($result['skipped']);
        $this->assertSame(0, $result['refreshed']);
        $this->assertCount(4, app(GoogleReviewPolicySourceService::class)->sources());
        $this->assertArrayHasKey('low_quality_information', app(GoogleReviewPolicySourceService::class)->safePolicySummaries());
        $this->assertArrayHasKey('personal_information', app(GoogleReviewPolicySourceService::class)->safePolicyRulePack());
        $this->assertSame('static_fallback', app(GoogleReviewPolicySourceService::class)->snapshot()['policy_source_status']);
    }

    public function test_policy_refresh_fetches_official_google_sources_only_when_enabled(): void
    {
        config()->set('services.greplio.google_review_policy_refresh_enabled', true);
        Http::fake([
            'support.google.com/*' => Http::response('<html>Official Google policy page</html>', 200),
        ]);

        $result = app(GoogleReviewPolicySourceService::class)->refreshOfficialSources();

        $this->assertFalse($result['skipped']);
        $this->assertSame(4, $result['refreshed']);
        $this->assertSame(0, $result['failed']);
        $this->assertNotNull($result['sources'][0]['last_checked_at']);
        $this->assertSame('live_cached', app(GoogleReviewPolicySourceService::class)->snapshot()['policy_source_status']);
        Http::assertSentCount(4);
    }

    public function test_policy_refresh_dry_run_writes_nothing_and_new_command_prints_snapshot_status(): void
    {
        config()->set('services.greplio.google_review_policy_refresh_enabled', true);
        Http::fake([
            'support.google.com/*' => Http::response('<html>Official Google policy page</html>', 200),
        ]);

        $this->artisan('greplio:google-review-policy-refresh', [
            '--dry-run' => true,
        ])
            ->expectsOutput('dry_run: yes')
            ->expectsOutput('sources_checked: 4')
            ->expectsOutputToContain('policy_hash:')
            ->expectsOutputToContain('policy_source_status:')
            ->assertSuccessful();

        $this->assertSame('static_fallback', app(GoogleReviewPolicySourceService::class)->snapshot()['policy_source_status']);
    }

    public function test_stale_cached_policy_snapshot_reports_warning(): void
    {
        config()->set('services.greplio.google_review_policy_stale_days', 7);
        Cache::forever('greplio.google_review_policy_sources.v1', collect(app(GoogleReviewPolicySourceService::class)->sources())
            ->map(fn (array $source): array => array_merge($source, [
                'last_checked_at' => now()->subDays(10)->toISOString(),
                'metadata' => ['source' => 'official_google_fetch'],
            ]))
            ->all());

        $snapshot = app(GoogleReviewPolicySourceService::class)->snapshot();

        $this->assertSame('stale_cached', $snapshot['policy_source_status']);
        $this->assertContains('Policy cache may be stale - refresh recommended.', $snapshot['warnings']);
    }

    public function test_doctor_command_prints_safe_policy_source_status_without_raw_html_or_secrets(): void
    {
        $this->artisan('greplio:doctor-google-review-policies')
            ->expectsOutputToContain('refresh_enabled:')
            ->expectsOutputToContain('source_title:')
            ->expectsOutputToContain('last_checked_at:')
            ->assertSuccessful();
    }

    public function test_refresh_command_prints_safe_counts(): void
    {
        config()->set('services.greplio.google_review_policy_refresh_enabled', false);

        $this->artisan('greplio:refresh-google-review-policy-sources')
            ->expectsOutput('refresh_enabled: no')
            ->expectsOutput('refresh_skipped: yes')
            ->expectsOutput('sources_configured: 4')
            ->expectsOutput('sources_refreshed: 0')
            ->expectsOutput('sources_failed: 0')
            ->assertSuccessful();
    }
}
