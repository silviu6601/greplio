<?php

namespace Tests\Feature;

use App\Models\FreeAuditConnection;
use App\Models\ProfileSnapshot;
use App\Models\ProspectReport;
use App\Services\GoogleBusiness\BundleSocialClient;
use App\Services\ProfileAudit\ComprehensiveProfileAuditService;
use App\Services\ProfileOptimization\GoogleProfileReadService;
use App\Services\ProfileOptimization\ProfileAnalysisEngine;
use App\Services\ProfileOptimization\ProfileOptimizationException;
use App\Services\Prospects\ConnectedFreeAuditService;
use App\Services\Prospects\FreeAuditConnectionService;
use Illuminate\Support\Str;
use Mockery;

class ConnectedFreeAuditTest extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.bundle_social.enabled', true);
        config()->set('services.bundle_social.api_key', 'test-bundle-key');
        config()->set('services.bundle_social.base_url', 'https://bundle.test');
        config()->set('services.free_audit.enabled', true);
    }

    public function test_start_creates_a_short_lived_connection_and_returns_a_google_url(): void
    {
        $client = Mockery::mock(BundleSocialClient::class);
        $client->shouldReceive('isConfigured')->once()->andReturn(true);
        $client->shouldReceive('createTeam')->once()->andReturn(['id' => 'team_free_1']);
        $client->shouldReceive('connectGoogleBusinessAccount')
            ->once()
            ->with('team_free_1', Mockery::on(fn (string $url): bool => str_contains($url, '/free-audit/google/callback/')))
            ->andReturn(['url' => 'https://accounts.google.com/o/oauth2/v2/auth?client_id=test']);
        $this->app->instance(BundleSocialClient::class, $client);

        $started = app(FreeAuditConnectionService::class)->start();

        $this->assertSame('https://accounts.google.com/o/oauth2/v2/auth?client_id=test', $started['url']);
        $this->assertDatabaseHas('free_audit_connections', [
            'id' => $started['connection']->getKey(),
            'team_id' => 'team_free_1',
            'status' => 'pending',
        ]);
    }

    public function test_build_creates_a_connected_report_without_persisting_a_location(): void
    {
        $connection = FreeAuditConnection::query()->create([
            'uuid' => (string) Str::uuid(),
            'team_id' => 'team_connected_1',
            'state_hash' => hash('sha256', Str::random(64)),
            'status' => 'selected',
            'selected_channel_id' => 'locations/9074792219385707227',
            'selected_channel_name' => 'Harbor & Bean Coffee Co.',
            'selected_channel_address' => '123 W Lake St, Chicago, IL 60601, USA',
            'expires_at' => now()->addMinutes(30),
        ]);

        $snapshot = new ProfileSnapshot([
            'uuid' => (string) Str::uuid(),
            'provider' => 'bundle_social',
            'status' => 'completed',
            'identity_match_status' => 'verified',
            'normalized' => [
                'business_name' => 'Harbor & Bean Coffee Co.',
                'description' => 'A neighborhood coffee shop on Lake Street.',
                'website' => 'https://harborandbean.example',
                'primary_phone' => '+13125550123',
                'address' => ['locality' => 'Chicago', 'administrativeArea' => 'IL'],
                'primary_category' => ['displayName' => 'Coffee shop'],
                'regular_hours' => ['periods' => []],
                'service_items' => [],
                'media_count' => 3,
                'search_keywords' => [['searchKeyword' => 'coffee shop', 'value' => 18, 'threshold' => 15]],
            ],
            'capability_matrix' => ['location' => 'available'],
            'provider_metadata' => ['place_id' => 'ChIJtest'],
            'captured_at' => now(),
            'cost_usd' => 0,
            'cost_basis' => 'no_charge',
        ]);

        $comprehensive = [
            'registry_version' => 3,
            'coverage_summary' => ['assessed_definitions' => 12],
            'section_analysis' => [],
            'evidence_graph' => [],
            'website_evidence' => [],
            'opportunities' => [],
            'service_opportunities' => [],
            'attribute_opportunities' => [],
            'limitations' => ['Read-only review.'],
        ];

        $profiles = Mockery::mock(GoogleProfileReadService::class);
        $profiles->shouldReceive('transientSnapshot')
            ->once()
            ->with('team_connected_1', Mockery::on(fn (array $channel): bool => $channel['id'] === 'locations/9074792219385707227'))
            ->andReturn($snapshot);
        $audits = Mockery::mock(ComprehensiveProfileAuditService::class);
        $audits->shouldReceive('connected')->once()->andReturn($comprehensive);
        $engine = Mockery::mock(ProfileAnalysisEngine::class);
        $engine->shouldReceive('analyze')->andThrow(new ProfileOptimizationException('ai_unavailable', 'AI unavailable in test.'));

        $this->app->instance(GoogleProfileReadService::class, $profiles);
        $this->app->instance(ComprehensiveProfileAuditService::class, $audits);
        $this->app->instance(ProfileAnalysisEngine::class, $engine);

        $report = app(ConnectedFreeAuditService::class)->build($connection);

        $this->assertInstanceOf(ProspectReport::class, $report);
        $this->assertSame('connected', $report->audit_mode);
        $this->assertSame($connection->getKey(), $report->connection_id);
        $this->assertSame('completed', $report->status);
        $this->assertSame('Harbor & Bean Coffee Co.', $report->business_name);
        $this->assertSame('authorized_google', $report->identity_verification);
        $this->assertSame('completed', $connection->refresh()->status);
        $this->assertDatabaseHas('prospect_reports', [
            'id' => $report->getKey(),
            'audit_mode' => 'connected',
            'connection_id' => $connection->getKey(),
            'prospect_search_id' => null,
        ]);
    }

    public function test_connected_page_renders_without_a_live_provider_call(): void
    {
        $this->get(route('free-audit.connected'))
            ->assertSuccessful()
            ->assertSee('Connect Google for your free audit');
    }
}
