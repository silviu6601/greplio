<?php

namespace Tests\Feature;

use App\Services\Greplio\GoogleReviewPolicySourceService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

class GoogleReviewPolicyRefreshCommandTest extends FeatureTest
{
    public function test_refresh_records_trusted_sources_timestamp_category_hash_and_fallback_version(): void
    {
        Cache::flush();
        config()->set('services.greplio.google_review_policy_refresh_enabled', true);
        Http::fake(['support.google.com/*' => Http::response('<html>Google policy</html>')]);

        $this->artisan('greplio:google-review-policy-refresh', ['--force' => true])
            ->expectsOutput('sources_refreshed: 4')
            ->expectsOutputToContain('policy_hash:')
            ->assertSuccessful();

        $snapshot = app(GoogleReviewPolicySourceService::class)->snapshot();
        $this->assertSame('live_cached', $snapshot['policy_source_status']);
        $this->assertNotNull($snapshot['policy_last_checked_at']);
        $this->assertNotEmpty($snapshot['policy_category_version']);
        $this->assertSame('static-google-review-policy-pack:v3', $snapshot['fallback_policy_pack_version']);
        $this->assertContains('https://support.google.com/business/answer/4596773', collect($snapshot['policy_sources'])->pluck('url'));
    }
}
