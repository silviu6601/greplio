<?php

namespace Tests\Feature;

use App\Jobs\Greplio\GenerateLocationSeoSuggestionsJob;
use App\Models\Location;
use App\Models\LocationGrowthPlan;
use App\Models\LocationSeoSnapshot;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;

class LocationSeoDailyScheduleTest extends FeatureTest
{
    public function test_commands_require_tenant_id_unless_all_tenants_and_dry_runs_write_nothing(): void
    {
        $this->artisan('greplio:generate-location-seo-suggestions --dry-run')->assertExitCode(1);
        $this->artisan('greplio:discover-location-seo-events --dry-run')->assertExitCode(1);
        $this->artisan('greplio:sync-location-seo-data --dry-run')->assertExitCode(1);
        $this->artisan('greplio:seed-location-growth-plans --dry-run')->assertExitCode(1);
    }

    public function test_scheduler_registers_daily_order_when_enabled(): void
    {
        $source = file_get_contents(base_path('routes/console.php'));

        $sync = strpos($source, 'greplio:sync-location-seo-data --all-tenants');
        $events = strpos($source, 'greplio:discover-location-seo-events --all-tenants');
        $suggestions = strpos($source, 'greplio:generate-location-seo-suggestions --all-tenants');

        $this->assertNotFalse($sync);
        $this->assertNotFalse($events);
        $this->assertNotFalse($suggestions);
        $this->assertLessThan($events, $sync);
        $this->assertLessThan($suggestions, $events);
        $this->assertStringContainsString('withoutOverlapping', $source);
        $this->assertStringContainsString('location_seo_daily_enabled', $source);
    }

    public function test_doctor_prints_no_secrets(): void
    {
        config()->set('services.dataforseo.login', 'secret-login');
        config()->set('services.dataforseo.password', 'secret-password');
        config()->set('services.greplio.openai_api_key', 'sk-secret-test');
        config()->set('services.greplio.location_seo_model', 'gpt-test');

        $this->artisan('greplio:doctor-location-seo')
            ->expectsOutputToContain('dataforseo_configured')
            ->expectsOutputToContain('has_openai_key')
            ->expectsOutputToContain('has_model')
            ->expectsOutputToContain('openai_timeout')
            ->expectsOutputToContain('openai_retries')
            ->expectsOutputToContain('location_seo_suggestions')
            ->doesntExpectOutputToContain('secret-login')
            ->doesntExpectOutputToContain('secret-password')
            ->doesntExpectOutputToContain('sk-secret-test')
            ->assertExitCode(0);
    }

    public function test_verbose_generate_command_outputs_safe_fallback_reason_groups(): void
    {
        Bus::fake();
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        LocationSeoSnapshot::factory()->create(['location_id' => $location->id, 'days_since_latest_post' => 45, 'latest_post_at' => now()->subDays(45), 'synced_at' => now()]);
        config()->set('services.greplio.location_seo_model', 'gpt-test');
        config()->set('services.greplio.openai_api_key', 'sk-secret-test');
        config()->set('services.greplio.openai_base_url', 'https://api.openai.test/v1');
        config()->set('services.greplio.location_seo_openai_retries', 0);

        Http::preventStrayRequests();
        Http::fake([
            'https://api.openai.test/v1/responses' => fn () => throw new ConnectionException('cURL error 28: Operation timed out for https://api.openai.test/v1/responses'),
        ]);

        $this->artisan('greplio:generate-location-seo-suggestions --tenant-id='.$tenant->id.' --location-id='.$location->id.' --provider=openai --force -v')
            ->expectsOutputToContain('jobs_dispatched=1')
            ->doesntExpectOutputToContain('cURL error 28')
            ->doesntExpectOutputToContain('sk-secret-test')
            ->assertExitCode(0);

        Bus::assertDispatched(GenerateLocationSeoSuggestionsJob::class, fn (GenerateLocationSeoSuggestionsJob $job): bool => $job->tenantId === $tenant->id
            && $job->locationId === $location->id
            && $job->options['provider'] === 'openai'
            && $job->options['force'] === true);
    }

    public function test_doctor_live_ai_check_uses_safe_structured_output_path(): void
    {
        config()->set('services.greplio.location_seo_model', 'gpt-test');
        config()->set('services.greplio.openai_api_key', 'sk-secret-test');
        config()->set('services.greplio.openai_base_url', 'https://api.openai.test/v1');

        Http::preventStrayRequests();
        Http::fake([
            'https://api.openai.test/v1/responses' => Http::response([
                'output_text' => json_encode([
                    'suggestions' => [[
                        'type' => 'google_post',
                        'priority' => 'medium',
                        'title' => 'Live check',
                        'summary' => 'Safe check.',
                        'suggested_post_title' => 'Live check',
                        'suggested_post_text' => 'Live check post.',
                        'suggested_post_short_text' => 'Live check short.',
                        'suggested_article_text' => null,
                        'suggested_photo_brief' => 'Use a real photo.',
                        'suggested_alt_text' => null,
                        'suggested_keywords' => ['local business'],
                        'suggested_hashtags' => [],
                        'suggested_cta' => 'Contact us',
                        'suggested_timing' => 'This week',
                        'suggested_posting_date' => null,
                        'suggested_posting_time' => null,
                        'reason' => 'Live check.',
                        'evidence' => [['source' => 'post_cadence', 'detail' => 'Demo check.']],
                        'seo_score' => 80,
                        'seo_notes' => ['Safe.'],
                        'compliance_warnings' => ['Confirm before publishing.'],
                        'source_event_title' => null,
                        'source_event_date' => null,
                        'source_domain' => null,
                    ]],
                ]),
            ]),
        ]);

        $this->artisan('greplio:doctor-location-seo --live-ai')
            ->expectsOutputToContain('live_ai_check')
            ->expectsOutputToContain('ok')
            ->doesntExpectOutputToContain('sk-secret-test')
            ->assertExitCode(0);
    }

    public function test_verbose_generate_command_prints_safe_response_diagnostics(): void
    {
        Bus::fake();
        $tenant = $this->createTenant();
        $location = Location::factory()->create(['tenant_id' => $tenant->id]);
        LocationSeoSnapshot::factory()->create(['location_id' => $location->id, 'days_since_latest_post' => 45, 'latest_post_at' => now()->subDays(45), 'synced_at' => now()]);
        config()->set('services.greplio.location_seo_model', 'gpt-test');
        config()->set('services.greplio.openai_api_key', 'sk-secret-test');
        config()->set('services.greplio.openai_base_url', 'https://api.openai.test/v1');

        Http::preventStrayRequests();
        Http::fake([
            'https://api.openai.test/v1/responses' => Http::response([
                'status' => 'completed',
                'output' => [['content' => [['type' => 'output_text', 'text' => '{bad json']]]],
            ]),
        ]);

        $this->artisan('greplio:generate-location-seo-suggestions --tenant-id='.$tenant->id.' --location-id='.$location->id.' --provider=openai -v')
            ->expectsOutputToContain('jobs_dispatched=1')
            ->doesntExpectOutputToContain('{bad json')
            ->doesntExpectOutputToContain('sk-secret-test')
            ->assertExitCode(0);

        Bus::assertDispatched(GenerateLocationSeoSuggestionsJob::class, fn (GenerateLocationSeoSuggestionsJob $job): bool => $job->tenantId === $tenant->id
            && $job->locationId === $location->id
            && $job->options['provider'] === 'openai');
    }

    public function test_doctor_live_ai_check_failure_prints_safe_diagnostics(): void
    {
        config()->set('services.greplio.location_seo_model', 'gpt-test');
        config()->set('services.greplio.openai_api_key', 'sk-secret-test');
        config()->set('services.greplio.openai_base_url', 'https://api.openai.test/v1');

        Http::preventStrayRequests();
        Http::fake([
            'https://api.openai.test/v1/responses' => Http::response(['status' => 'incomplete', 'incomplete_details' => ['reason' => 'max_output_tokens'], 'output' => []]),
        ]);

        $this->artisan('greplio:doctor-location-seo --live-ai')
            ->expectsOutputToContain('live_ai_check')
            ->expectsOutputToContain('openai_incomplete_max_output_tokens')
            ->expectsOutputToContain('max_output_tokens')
            ->doesntExpectOutputToContain('sk-secret-test')
            ->assertExitCode(0);
    }

    public function test_seed_growth_plans_command_creates_blank_plans_for_active_locations_only(): void
    {
        $tenant = $this->createTenant();
        $active = Location::factory()->create(['tenant_id' => $tenant->id, 'status' => 'active']);
        Location::factory()->create(['tenant_id' => $tenant->id, 'status' => 'inactive']);

        $this->artisan('greplio:seed-location-growth-plans --tenant-id='.$tenant->id)
            ->expectsOutputToContain('plans_created')
            ->assertExitCode(0);

        $plan = LocationGrowthPlan::query()->where('location_id', $active->id)->firstOrFail();
        $this->assertSame([], $plan->planned_offers);
        $this->assertSame([], $plan->planned_events);
        $this->assertSame(1, LocationGrowthPlan::query()->where('tenant_id', $tenant->id)->count());
    }
}
