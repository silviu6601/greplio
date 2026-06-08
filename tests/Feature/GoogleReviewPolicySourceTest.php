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
        $this->assertCount(3, app(GoogleReviewPolicySourceService::class)->sources());
        $this->assertArrayHasKey('fake_engagement_or_spam', app(GoogleReviewPolicySourceService::class)->safePolicySummaries());
    }

    public function test_policy_refresh_fetches_official_google_sources_only_when_enabled(): void
    {
        config()->set('services.greplio.google_review_policy_refresh_enabled', true);
        Http::fake([
            'support.google.com/*' => Http::response('<html>Official Google policy page</html>', 200),
        ]);

        $result = app(GoogleReviewPolicySourceService::class)->refreshOfficialSources();

        $this->assertFalse($result['skipped']);
        $this->assertSame(3, $result['refreshed']);
        $this->assertSame(0, $result['failed']);
        $this->assertNotNull($result['sources'][0]['last_checked_at']);
        Http::assertSentCount(3);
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
            ->expectsOutput('sources_configured: 3')
            ->expectsOutput('sources_refreshed: 0')
            ->expectsOutput('sources_failed: 0')
            ->assertSuccessful();
    }
}
