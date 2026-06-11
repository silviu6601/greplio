<?php

namespace Tests\Feature;

use App\Models\Location;
use App\Models\LocationSeoProviderTask;
use App\Models\ReviewSyncRun;
use Illuminate\Support\Facades\Artisan;

class GreplioFailedJobsAuditCommandTest extends FeatureTest
{
    public function test_failed_jobs_audit_includes_dataforseo_and_seo_summary_without_secrets(): void
    {
        config()->set('services.dataforseo.login', 'secret-login');
        config()->set('services.dataforseo.password', 'secret-password');
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        LocationSeoProviderTask::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'status' => 'pending',
        ]);
        ReviewSyncRun::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'provider_slug' => 'dataforseo',
            'error_message' => 'Provider failed for secret-login and secret-password.',
        ]);

        $exitCode = Artisan::call('greplio:failed-jobs-audit', [
            '--json' => true,
        ]);
        $output = Artisan::output();
        $payload = json_decode($output, true);

        $this->assertSame(0, $exitCode);
        $this->assertGreaterThanOrEqual(1, $payload['dataforseo_provider_tasks']['pending']);
        $this->assertContains('review_sync', collect($payload['latest_provider_errors'])->pluck('source')->all());
        $this->assertStringNotContainsString('secret-login', $output);
        $this->assertStringNotContainsString('secret-password', $output);
        $this->assertStringContainsString('[redacted]', $output);
    }
}
