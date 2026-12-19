<?php

namespace Tests\Feature;

use App\Models\FreeAuditConnection;
use App\Models\ProfileSnapshot;
use App\Models\ProspectReport;
use App\Services\GoogleBusiness\BundleSocialClient;
use App\Services\GoogleBusiness\BundleSocialException;
use App\Services\GoogleBusiness\GoogleBusinessConnectionService;
use App\Services\ProfileAudit\ComprehensiveProfileAuditService;
use App\Services\ProfileOptimization\GoogleProfileReadService;
use App\Services\ProfileOptimization\ProfileAnalysisEngine;
use App\Services\ProfileOptimization\ProfileOptimizationException;
use App\Services\Prospects\ConnectedFreeAuditService;
use App\Services\Prospects\FreeAuditConnectionService;
use App\Services\Prospects\ProspectReportService;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Mockery;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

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
        $this->assertTrue(strlen($started['state']) >= 40);
        $this->assertDatabaseHas('free_audit_connections', [
            'id' => $started['connection']->getKey(),
            'team_id' => 'team_free_1',
            'status' => 'pending',
        ]);
    }

    public function test_callback_state_is_consumed_once_and_bound_to_the_session(): void
    {
        $state = Str::random(64);
        $connection = FreeAuditConnection::query()->create([
            'uuid' => (string) Str::uuid(),
            'team_id' => 'team_state_1',
            'state_hash' => hash('sha256', $state),
            'status' => 'pending',
            'expires_at' => now()->addMinutes(30),
        ]);
        $service = app(FreeAuditConnectionService::class);

        $resolved = $service->resolveByState($state, hash('sha256', $state));
        $this->assertSame($connection->getKey(), $resolved->getKey());
        $this->assertNotNull($resolved->refresh()->state_consumed_at);

        try {
            $service->resolveByState($state, hash('sha256', $state));
            $this->fail('Expected a replayed state to be rejected.');
        } catch (BundleSocialException) {
            $this->assertTrue(true);
        }

        $this->expectException(BundleSocialException::class);
        $service->resolveByState(Str::random(64), hash('sha256', 'wrong-session'));
    }

    public function test_select_channel_rejects_a_location_that_already_had_a_free_audit(): void
    {
        $channelId = 'accounts/1/locations/111';
        FreeAuditConnection::query()->create([
            'uuid' => (string) Str::uuid(),
            'team_id' => 'team_completed',
            'state_hash' => hash('sha256', Str::random(64)),
            'status' => 'completed',
            'selected_channel_id' => $channelId,
            'expires_at' => now()->addMinutes(30),
        ]);
        $fresh = FreeAuditConnection::query()->create([
            'uuid' => (string) Str::uuid(),
            'team_id' => 'team_fresh',
            'state_hash' => hash('sha256', Str::random(64)),
            'status' => 'connected',
            'expires_at' => now()->addMinutes(30),
        ]);

        $this->expectException(ValidationException::class);
        app(FreeAuditConnectionService::class)->selectChannel($fresh, $channelId);
    }

    public function test_connected_report_and_activation_require_the_matching_session(): void
    {
        $connection = FreeAuditConnection::query()->create([
            'uuid' => (string) Str::uuid(),
            'team_id' => 'team_authz',
            'state_hash' => hash('sha256', Str::random(64)),
            'status' => 'completed',
            'selected_channel_id' => 'locations/1',
            'selected_channel_name' => 'Authz Cafe',
            'expires_at' => now()->addMinutes(30),
        ]);
        $report = ProspectReport::query()->create([
            'uuid' => (string) Str::uuid(),
            'prospect_search_id' => null,
            'listing_key' => 'connected:'.$connection->uuid,
            'business_name' => 'Authz Cafe',
            'category' => 'Coffee shop',
            'identity_verification' => 'authorized_google',
            'audit_mode' => 'connected',
            'connection_id' => $connection->getKey(),
            'status' => 'completed',
            'summary' => 'Authorized review.',
            'public_token_hash' => hash('sha256', Str::random(64)),
            'expires_at' => now()->addDays(1),
        ]);

        try {
            $this->get(route('free-audit.connected.pdf', ['connection' => $connection->uuid, 'report' => $report->getKey()]));
            $this->fail('Expected an unauthorized connected PDF to be rejected.');
        } catch (NotFoundHttpException) {
            $this->assertTrue(true);
        }

        try {
            $this->get(route('free-audit.activate', ['connection' => $connection->uuid]));
            $this->fail('Expected an unauthorized activation to be rejected.');
        } catch (NotFoundHttpException) {
            $this->assertTrue(true);
        }

        $this->withSession(['free_audit_connection_uuid' => $connection->uuid])
            ->get(route('free-audit.activate', ['connection' => $connection->uuid]))
            ->assertRedirect(route('plan.start'));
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
        $audits->shouldReceive('promptPayload')->andReturn([]);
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
        $stages = collect($report->progress['stages'])->keyBy('key');
        $this->assertSame('completed', $stages['generating_report']['status']);
        $this->assertSame('skipped', $stages['ai_understanding']['status']);
        $this->assertSame('skipped', $stages['collecting_dataforseo']['status']);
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

    public function test_completed_connection_can_be_activated_after_the_temporary_oauth_window_expires(): void
    {
        $connection = FreeAuditConnection::query()->create([
            'uuid' => (string) Str::uuid(),
            'team_id' => 'team_expired_completed',
            'state_hash' => hash('sha256', Str::random(64)),
            'status' => 'completed',
            'selected_channel_id' => 'locations/expired-completed',
            'selected_channel_name' => 'Expired Completed HVAC Co.',
            'expires_at' => now()->subMinute(),
        ]);
        ProspectReport::query()->create([
            'uuid' => (string) Str::uuid(),
            'prospect_search_id' => null,
            'listing_key' => 'connected:'.$connection->uuid,
            'business_name' => 'Expired Completed HVAC Co.',
            'category' => 'HVAC contractor',
            'identity_verification' => 'authorized_google',
            'audit_mode' => 'connected',
            'connection_id' => $connection->getKey(),
            'status' => 'completed',
            'summary' => 'Authorized review.',
            'public_token_hash' => hash('sha256', Str::random(64)),
            'expires_at' => now()->addDays(1),
        ]);

        $this->withSession(['free_audit_connection_uuid' => $connection->uuid])
            ->get(route('free-audit.activate', ['connection' => $connection->uuid]))
            ->assertRedirect(route('plan.start'));
    }

    public function test_build_reuses_public_research_for_a_connected_audit(): void
    {
        $connection = FreeAuditConnection::query()->create([
            'uuid' => (string) Str::uuid(),
            'team_id' => 'team_connected_research',
            'state_hash' => hash('sha256', Str::random(64)),
            'status' => 'selected',
            'selected_channel_id' => 'locations/9074792219385707228',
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
                'media_count' => 0,
                'search_keywords' => [['searchKeyword' => 'coffee shop', 'value' => 18, 'threshold' => 15]],
            ],
            'capability_matrix' => ['location' => 'available'],
            'provider_metadata' => ['place_id' => 'ChIJtest'],
            'captured_at' => now(),
            'cost_usd' => 0,
            'cost_basis' => 'no_charge',
        ]);

        $public = [
            'business_name' => 'Harbor & Bean Coffee Co.',
            'address' => '123 W Lake St, Chicago, IL 60601, USA',
            'category' => 'Coffee shop',
            'rating' => 4.7,
            'review_count' => 184,
            'description' => 'A neighborhood coffee shop on Lake Street.',
            'website' => 'https://harborandbean.example',
            'phone' => '+13125550123',
            'work_hours' => [],
            'services' => [['name' => 'Espresso']],
            'total_photos' => 12,
            'place_id' => 'ChIJtest',
            'cid' => null,
            'is_claimed' => true,
            'observed_at' => now()->toIso8601String(),
            'source' => 'public_observation',
            'identity_verification' => 'place_id_exact',
            'capability_matrix' => ['public_observation' => 'available'],
        ];

        $research = Mockery::mock(ProspectReportService::class);
        $research->shouldReceive('researchConnected')
            ->once()
            ->with(
                Mockery::on(fn (array $identity): bool => ($identity['place_id'] ?? null) === 'ChIJtest'),
                Mockery::on(fn (string $reference): bool => str_starts_with($reference, 'connected-audit:')),
                Mockery::type('bool'),
            )
            ->andReturn([
                'business' => $public,
                'queries' => ['coffee shop in Chicago'],
                'sightings' => [],
                'competitors' => [],
                'visibility' => [
                    'scope' => 'Sampled Google Maps search positions.',
                    'queries' => [[
                        'query' => 'coffee shop in Chicago',
                        'status' => 'observed',
                        'position' => 3,
                    ]],
                ],
                'comparison' => [
                    'business' => ['rating' => 4.7, 'review_count' => 184],
                    'competitors' => [],
                ],
                'cost_usd' => 0.01,
                'identity' => 'place_id_exact',
                'limitations' => [],
            ]);
        $research->shouldReceive('refreshGrowthOpportunities')
            ->once()
            ->andReturnUsing(fn (ProspectReport $report): ProspectReport => $report);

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
        $profiles->shouldReceive('transientSnapshot')->once()->andReturn($snapshot);
        $audits = Mockery::mock(ComprehensiveProfileAuditService::class);
        $audits->shouldReceive('connected')
            ->once()
            ->with(
                Mockery::on(fn (ProfileSnapshot $authorized): bool => $authorized->normalized['business_name'] === 'Harbor & Bean Coffee Co.'),
                Mockery::on(fn (array $facts): bool => $facts === []),
                Mockery::on(fn (?ProfileSnapshot $publicSnapshot): bool => $publicSnapshot instanceof ProfileSnapshot
                    && $publicSnapshot->normalized['business_name'] === 'Harbor & Bean Coffee Co.'
                    && $publicSnapshot->normalized['rating'] === 4.7),
            )
            ->andReturn($comprehensive);
        $audits->shouldReceive('promptPayload')->andReturn([]);
        $engine = Mockery::mock(ProfileAnalysisEngine::class);
        $engine->shouldReceive('analyze')->andThrow(new ProfileOptimizationException('ai_unavailable', 'AI unavailable in test.'));

        $this->app->instance(ProspectReportService::class, $research);
        $this->app->instance(GoogleProfileReadService::class, $profiles);
        $this->app->instance(ComprehensiveProfileAuditService::class, $audits);
        $this->app->instance(ProfileAnalysisEngine::class, $engine);

        $report = app(ConnectedFreeAuditService::class)->build($connection);

        $this->assertSame('authorized_google_plus_public_match', $report->identity_verification);
        $this->assertSame(0.01, (float) $report->actual_provider_cost_usd);
        $this->assertSame('observed', data_get($report->search_visibility, 'queries.0.status'));
        $this->assertNotEmpty($report->competitor_comparison);
        $this->assertSame(4.7, data_get($report->business_snapshot, 'rating'));
        $this->assertSame('collected', data_get($report->source_comparison, 'sources.1.status'));
    }

    public function test_normal_connected_workflow_emits_empty_profile_opportunities_without_repair_command(): void
    {
        config()->set('profile_audit.website.allow_in_tests', true);

        $connection = FreeAuditConnection::query()->create([
            'uuid' => (string) Str::uuid(),
            'team_id' => 'team_connected_normal',
            'state_hash' => hash('sha256', Str::random(64)),
            'status' => 'selected',
            'selected_channel_id' => 'locations/9074792219385707229',
            'selected_channel_name' => 'Dental Clinic Demo Postify',
            'selected_channel_address' => 'Strada Neculau 2, Iași',
            'expires_at' => now()->addMinutes(30),
        ]);

        $snapshot = new ProfileSnapshot([
            'uuid' => (string) Str::uuid(),
            'provider' => 'bundle_social',
            'status' => 'completed',
            'identity_match_status' => 'verified',
            'normalized' => [
                'business_name' => 'Dental Clinic Demo Postify',
                'description' => '',
                'website' => 'https://dentalpostify.com/',
                'primary_phone' => '0746 401 137',
                'address' => ['locality' => 'Iași', 'regionCode' => 'RO', 'languageCode' => 'ro', 'addressLines' => ['Strada Neculau 2']],
                'primary_category' => ['name' => 'categories/gcid:dental_clinic', 'displayName' => 'Dental clinic'],
                'regular_hours' => ['periods' => []],
                'service_items' => [],
                'media_count' => 0,
                'media_items' => [],
                'current_attributes' => [],
                'available_attributes' => [],
                'search_keywords' => [],
                'metadata' => ['canModifyServiceList' => true],
            ],
            'capability_matrix' => ['location' => 'available', 'media' => 'available', 'service_list' => 'available'],
            'provider_metadata' => ['place_id' => 'ChIJtest'],
            'captured_at' => now(),
            'cost_usd' => 0,
            'cost_basis' => 'no_charge',
        ]);

        $research = [
            'business' => null,
            'queries' => [],
            'sightings' => [],
            'competitors' => [],
            'visibility' => ['scope' => 'Unavailable.', 'queries' => []],
            'search_demand' => ['scope' => 'Unavailable.', 'status' => 'unavailable', 'keywords' => []],
            'management_plan' => [],
            'comparison' => [],
            'cost_usd' => 0,
            'identity' => 'not_resolved',
            'limitations' => ['Public Maps research was not available.'],
        ];

        $profiles = Mockery::mock(GoogleProfileReadService::class);
        $profiles->shouldReceive('transientSnapshot')->once()->andReturn($snapshot);
        $reports = Mockery::mock(ProspectReportService::class);
        $reports->shouldReceive('researchConnected')->once()->andReturn($research);
        $reports->shouldReceive('refreshGrowthOpportunities')
            ->once()
            ->andReturnUsing(fn (ProspectReport $report): ProspectReport => $report);
        $engine = Mockery::mock(ProfileAnalysisEngine::class);
        $engine->shouldReceive('analyze')->andThrow(new ProfileOptimizationException('ai_unavailable', 'AI unavailable in test.'));

        $this->app->instance(GoogleProfileReadService::class, $profiles);
        $this->app->instance(ProspectReportService::class, $reports);
        $this->app->instance(ProfileAnalysisEngine::class, $engine);

        $report = app(ConnectedFreeAuditService::class)->build($connection);

        $fields = collect($report->opportunities)->pluck('field')->all();
        $this->assertContains('description', $fields);
        $this->assertContains('service_list', $fields);
        $this->assertContains('media', $fields);
        $this->assertSame('deterministic_connected', $report->business_understanding['mode'] ?? null);
        $this->assertStringNotContainsString('semantic', strtolower((string) $report->summary));
        $this->assertStringNotContainsString('No additional', (string) $report->summary);
    }

    public function test_select_channel_allows_repeated_audits_when_regeneration_is_authorized(): void
    {
        config()->set('services.free_audit.allow_regeneration', true);

        $channelId = 'locations/111';
        FreeAuditConnection::query()->create([
            'uuid' => (string) Str::uuid(),
            'team_id' => 'team_completed_again',
            'state_hash' => hash('sha256', Str::random(64)),
            'status' => 'completed',
            'selected_channel_id' => $channelId,
            'selected_channel_name' => 'Prior Cafe',
            'expires_at' => now()->addMinutes(30),
        ]);
        $fresh = FreeAuditConnection::query()->create([
            'uuid' => (string) Str::uuid(),
            'team_id' => 'team_fresh_again',
            'state_hash' => hash('sha256', Str::random(64)),
            'status' => 'connected',
            'expires_at' => now()->addMinutes(30),
        ]);

        $connections = Mockery::mock(GoogleBusinessConnectionService::class);
        $connections->shouldReceive('selectFreeAuditChannel')
            ->once()
            ->with('team_fresh_again', $channelId)
            ->andReturn(['id' => $channelId, 'name' => 'Prior Cafe', 'address' => '123 Main St']);
        $this->app->instance(GoogleBusinessConnectionService::class, $connections);

        $selected = app(FreeAuditConnectionService::class)->selectChannel($fresh, $channelId);

        $this->assertSame($channelId, $selected['id']);
        $this->assertSame('selected', $fresh->refresh()->status);
    }

    public function test_queue_distinguishes_in_progress_duplicate_from_intentional_fresh_run(): void
    {
        config()->set('services.free_audit.allow_regeneration', true);

        $channelId = 'locations/222';
        $connection = FreeAuditConnection::query()->create([
            'uuid' => (string) Str::uuid(),
            'team_id' => 'team_repeat',
            'state_hash' => hash('sha256', Str::random(64)),
            'status' => 'selected',
            'selected_channel_id' => $channelId,
            'selected_channel_name' => 'Repeat Cafe',
            'expires_at' => now()->addMinutes(30),
        ]);
        $service = app(ConnectedFreeAuditService::class);

        $first = $service->queue($connection, $channelId, fresh: false, dispatch: false);
        $first->forceFill(['status' => 'running'])->save();
        $duplicate = $service->queue($connection, $channelId, fresh: false, dispatch: false);
        $fresh = $service->queue($connection, $channelId, fresh: true, dispatch: false);

        $this->assertSame($first->getKey(), $duplicate->getKey());
        $this->assertNotSame($first->getKey(), $fresh->getKey());
        $this->assertSame(2, ProspectReport::query()->where('connection_id', $connection->getKey())->count());
    }
}
