<?php

namespace Tests\Feature;

use App\Filament\Dashboard\Pages\Overview;
use App\Models\AlertNotificationDelivery;
use App\Models\Location;
use App\Models\ReputationTask;
use App\Models\Review;
use App\Models\Tenant;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;

class GreplioDemoDataCommandTest extends FeatureTest
{
    public function test_command_is_registered_with_description(): void
    {
        $this->artisan('list greplio')
            ->expectsOutputToContain('greplio:seed-demo-data')
            ->assertSuccessful();

        $source = file_get_contents(app_path('Console/Commands/GreplioSeedDemoDataCommand.php'));

        $this->assertStringContainsString('Seed safe Greplio staging demo data without external API calls or real notifications.', $source);
    }

    public function test_dry_run_does_not_write_records(): void
    {
        $before = $this->counts();

        $this->artisan('greplio:seed-demo-data --create-tenant --dry-run')
            ->expectsOutputToContain('Dry run only')
            ->assertSuccessful();

        $this->assertSame($before, $this->counts());
    }

    public function test_seeding_existing_tenant_creates_demo_locations_reviews_tasks_and_notifications(): void
    {
        $tenant = $this->createTenant();

        $this->artisan('greplio:seed-demo-data --tenant='.$tenant->id)
            ->expectsOutputToContain('Greplio demo data seeded')
            ->assertSuccessful();

        $this->assertSame(3, Location::query()->where('tenant_id', $tenant->id)->where('slug', 'like', 'greplio-demo-%')->count());
        $this->assertGreaterThanOrEqual(15, Review::query()->where('tenant_id', $tenant->id)->where('external_review_id', 'like', 'greplio-demo-%')->count());
        $this->assertGreaterThan(0, ReputationTask::query()->where('tenant_id', $tenant->id)->where('source_key', 'like', 'greplio-demo:%')->count());
        $this->assertGreaterThan(0, AlertNotificationDelivery::query()->where('tenant_id', $tenant->id)->where('metadata->demo_seed_batch', 'greplio-staging-demo-v1')->count());
    }

    public function test_seeded_records_are_tenant_scoped(): void
    {
        $tenant = $this->createTenant();
        $otherTenant = $this->createTenant();

        $this->artisan('greplio:seed-demo-data --tenant='.$tenant->uuid)->assertSuccessful();

        $this->assertSame(3, Location::query()->where('tenant_id', $tenant->id)->where('slug', 'like', 'greplio-demo-%')->count());
        $this->assertSame(0, Location::query()->where('tenant_id', $otherTenant->id)->where('slug', 'like', 'greplio-demo-%')->count());
        $this->assertSame(0, Review::query()->where('tenant_id', $otherTenant->id)->where('external_review_id', 'like', 'greplio-demo-%')->count());
    }

    public function test_reset_removes_only_demo_marked_records_for_selected_tenant(): void
    {
        $tenant = $this->createTenant();
        $otherTenant = $this->createTenant();
        $realLocation = Location::factory()->create(['tenant_id' => $tenant->id, 'slug' => 'real-location']);

        $this->artisan('greplio:seed-demo-data --tenant='.$tenant->id)->assertSuccessful();
        $this->artisan('greplio:seed-demo-data --tenant='.$otherTenant->id)->assertSuccessful();

        $this->artisan('greplio:seed-demo-data --tenant='.$tenant->id.' --reset')
            ->expectsOutputToContain('Greplio demo data reset complete')
            ->assertSuccessful();

        $this->assertModelExists($realLocation);
        $this->assertSame(0, Location::query()->where('tenant_id', $tenant->id)->where('slug', 'like', 'greplio-demo-%')->count());
        $this->assertSame(3, Location::query()->where('tenant_id', $otherTenant->id)->where('slug', 'like', 'greplio-demo-%')->count());
    }

    public function test_command_does_not_send_mail_http_or_notifications(): void
    {
        Mail::fake();
        Notification::fake();
        Http::preventStrayRequests();

        $tenant = $this->createTenant();

        $this->artisan('greplio:seed-demo-data --tenant='.$tenant->id)->assertSuccessful();

        Mail::assertNothingSent();
        Mail::assertNothingQueued();
        Notification::assertNothingSent();
        Http::assertNothingSent();
    }

    public function test_output_does_not_expose_secrets(): void
    {
        $tenant = $this->createTenant();

        Artisan::call('greplio:seed-demo-data', [
            '--tenant' => $tenant->id,
            '--json' => true,
        ]);

        $output = Artisan::output();

        $this->assertStringNotContainsString('smtp-secret-value', $output);
        $this->assertStringNotContainsString('twilio-secret-value', $output);
        $this->assertStringNotContainsString('password', $output);
        $this->assertStringNotContainsString('hooks.slack.com', $output);
    }

    public function test_selected_unknown_tenant_fails_safely(): void
    {
        $exitCode = Artisan::call('greplio:seed-demo-data', [
            '--tenant' => 'missing-demo-tenant',
            '--json' => true,
        ]);

        $this->assertSame(1, $exitCode);
        $payload = json_decode(Artisan::output(), true);
        $this->assertSame('fail', $payload['status']);
    }

    public function test_demo_data_makes_scorecard_and_onboarding_counts_non_empty(): void
    {
        $tenant = $this->createTenant();

        $this->artisan('greplio:seed-demo-data --tenant='.$tenant->id)->assertSuccessful();

        $user = $tenant->users()->where('email', 'demo-owner@greplio.test')->firstOrFail();
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);

        $overview = new Overview;
        $overview->mount();

        $this->assertNotEmpty($overview->atRiskLocationScorecards());
        $this->assertGreaterThan(0, collect($overview->onboardingChecklist()['items'])->where('completed', true)->count());
    }

    public function test_docs_mention_demo_data_command_and_staging_only_intent(): void
    {
        $doc = file_get_contents(base_path('docs/greplio-staging-deploy-readiness.md'));

        $this->assertStringContainsString('greplio:seed-demo-data', $doc);
        $this->assertStringContainsString('--reset', $doc);
        $this->assertStringContainsString('staging/manual QA only', $doc);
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
            'tasks' => ReputationTask::query()->count(),
            'notifications' => AlertNotificationDelivery::query()->count(),
        ];
    }
}
