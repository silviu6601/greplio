<?php

namespace Tests\Feature;

use App\Constants\GoogleProfileManager;
use App\Constants\GreplioAiTask;
use App\Constants\TenancyPermissionConstants;
use App\Jobs\Greplio\AnalyzeGoogleProfileManagerJob;
use App\Models\BusinessProfileSnapshot;
use App\Models\GoogleProfileManagerAnalysis;
use App\Models\GoogleProfilePlaybook;
use App\Models\Location;
use App\Models\LocationSeoSnapshot;
use App\Models\Review;
use App\Models\Tenant;
use App\Services\Greplio\Ai\GreplioAiException;
use App\Services\Greplio\Ai\GreplioAiResult;
use App\Services\Greplio\Ai\GreplioAiRouter;
use App\Services\Greplio\GoogleProfileHealthService;
use App\Services\Greplio\ProfileManager\GoogleProfileFactsBuilder;
use App\Services\Greplio\ProfileManager\GoogleProfileManagerForensicArchiveService;
use App\Services\Greplio\ProfileManager\GoogleProfileManagerIntelligenceEngine;
use App\Services\Greplio\ProfileManager\GoogleProfilePlaybookService;
use App\Services\TenantPermissionService;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Mockery\MockInterface;

/**
 * Step 28A — Google Profile Manager Intelligence (shadow).
 *
 * No external provider calls: HTTP is faked and the AI router is mocked.
 */
class GoogleProfileManagerStep28ATest extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        Http::fake();
    }

    public function test_facts_builder_separates_verified_facts_from_real_conflicts(): void
    {
        $location = $this->location([
            'phone' => null,
            'website_url' => 'https://example.test/',
            'formatted_address' => '1 Elm Street, Springfield, IL 62704, USA',
        ]);

        $this->profileSnapshot($location, [
            'phone' => null,
            'website' => 'https://example.test/',
            'address' => '1 Elm Street, Springfield, IL 62704',
            'primary_category' => 'restaurant',
            'work_hours' => ['timetable' => ['monday' => [['open' => ['hour' => 9]]]]],
            'total_photos' => 3,
            'raw_payload' => ['logo' => false, 'services' => [['name' => 'Dinner']]],
        ]);

        $context = app(GoogleProfileFactsBuilder::class)->build($location, 'hash', 'v1');
        $facts = $context['facts'];

        $this->assertTrue($facts['verified_profile']['available']);
        $this->assertNull($facts['verified_profile']['phone']);
        $this->assertTrue($facts['verified_profile']['hours_present']);
        $this->assertSame(1, $facts['verified_profile']['services_count']);
        $this->assertFalse($facts['verified_profile']['logo_present']);
        // A country-name difference is formatting, not a conflict.
        $this->assertSame([], array_values(array_filter($context['conflicts'], fn (array $c): bool => $c['code'] === 'stored_vs_verified_address')));

        $location->update(['formatted_address' => '99 Other Road, Springfield, IL 62704, USA']);
        $this->profileSnapshot($location, ['address' => '1 Elm Street, Springfield, IL 62704'], '2026-09-18 09:00:00');

        $conflicts = app(GoogleProfileFactsBuilder::class)->build($location, 'hash', 'v1')['conflicts'];

        $this->assertContains('stored_vs_verified_address', array_column($conflicts, 'code'));
    }

    public function test_engine_persists_one_prioritized_plan_per_location_in_shadow(): void
    {
        $location = $this->location(['phone' => null]);
        $this->profileSnapshot($location, ['phone' => null, 'primary_category' => 'bar']);

        $calls = 0;
        $this->mockRouter($this->plan(), $calls);

        $result = app(GoogleProfileManagerIntelligenceEngine::class)->analyze($location, true);

        $this->assertSame(1, $calls);
        $this->assertTrue($result->contractValid);
        $this->assertSame(GoogleProfileManager::STATE_FIX_FIRST, $result->state());

        $analysis = GoogleProfileManagerAnalysis::query()
            ->where('location_id', $location->id)
            ->where('prompt_version', GoogleProfileManagerIntelligenceEngine::PROMPT_VERSION)
            ->firstOrFail();

        $this->assertSame('missing_phone', $analysis->top_action['issue_code']);
        $this->assertCount(1, $analysis->other_actions);
        $this->assertSame('deepseek', $analysis->provider);
        $this->assertSame('deepseek-v4-pro', $analysis->model);
        // One plan per location, never a row per missing field.
        $this->assertSame(1, GoogleProfileManagerAnalysis::query()->where('location_id', $location->id)->count());
    }

    public function test_engine_corrects_a_capability_greplio_cannot_perform(): void
    {
        $location = $this->location();
        $this->profileSnapshot($location, [
            'work_hours' => null,
            'raw_payload' => ['logo' => true],
        ]);

        $plan = $this->plan();
        $plan['top_action']['action_capability'] = GoogleProfileManager::CAPABILITY_GREPLIO_CAN_DO;

        $this->mockRouter($plan);

        $result = app(GoogleProfileManagerIntelligenceEngine::class)->analyze($location, true);

        $this->assertSame(GoogleProfileManager::CAPABILITY_OPEN_GOOGLE, $result->topAction['action_capability']);
        $this->assertSame(1, $result->capabilityAudit['corrected']);
        $this->assertTrue((bool) GoogleProfileManagerAnalysis::query()->where('location_id', $location->id)->value('capability_corrected'));
    }

    public function test_engine_keeps_greplio_can_do_only_for_a_verified_google_post_destination(): void
    {
        $location = $this->location();
        $this->profileSnapshot($location);
        $this->connectVerifiedGoogleDestination($location);

        $plan = $this->plan();
        $plan['top_action'] = [
            'issue_code' => 'stale_google_posts',
            'title' => 'Publish a current update',
            'why_it_matters' => 'Recent updates can help customers see current information.',
            'recommended_action' => 'Draft and publish a short update about this season\'s opening hours.',
            'action_type' => 'greplio_publish_google_post',
            'priority' => 'KEEP_FRESH',
            'fact_basis' => ['greplio_observed.days_since_latest_post'],
            'customer_impact' => 'Customers see current information before they visit.',
            'local_visibility_relevance' => null,
            'action_capability' => GoogleProfileManager::CAPABILITY_GREPLIO_CAN_DO,
        ];
        $plan['other_actions'] = [];
        $plan['profile_state'] = GoogleProfileManager::STATE_IMPROVE;

        $this->mockRouter($plan);

        $result = app(GoogleProfileManagerIntelligenceEngine::class)->analyze($location, true);

        $this->assertSame(GoogleProfileManager::CAPABILITY_GREPLIO_CAN_DO, $result->topAction['action_capability']);
        $this->assertSame(0, $result->capabilityAudit['corrected']);
    }

    public function test_engine_records_unsupported_ranking_claims_instead_of_storing_mythology(): void
    {
        $location = $this->location();
        $this->profileSnapshot($location);

        $plan = $this->plan();
        $plan['top_action']['why_it_matters'] = 'Adding photos will rank higher and guarantee more customers.';

        $this->mockRouter($plan);

        $result = app(GoogleProfileManagerIntelligenceEngine::class)->analyze($location, true);

        $this->assertNotEmpty($result->capabilityAudit['ranking_claims']);
    }

    public function test_a_provider_failure_never_overwrites_a_stored_plan(): void
    {
        $location = $this->location();
        $this->profileSnapshot($location);

        $this->mockRouter($this->plan());
        app(GoogleProfileManagerIntelligenceEngine::class)->analyze($location, true);

        $before = GoogleProfileManagerAnalysis::query()->where('location_id', $location->id)->firstOrFail();

        $this->mockRouter(null);
        $result = app(GoogleProfileManagerIntelligenceEngine::class)->analyze($location, true);

        $this->assertFalse($result->contractValid);
        $this->assertSame('insufficient_balance', $result->failureReason);

        $after = GoogleProfileManagerAnalysis::query()->where('location_id', $location->id)->firstOrFail();

        $this->assertSame($before->id, $after->id);
        $this->assertTrue($after->contract_valid);
        $this->assertSame('missing_phone', $after->top_action['issue_code']);
    }

    public function test_plan_is_capped_to_one_top_action_and_three_next_actions(): void
    {
        $location = $this->location();
        $this->profileSnapshot($location);

        $plan = $this->plan();
        $plan['other_actions'] = [];

        foreach (['missing_logo', 'missing_description', 'weak_photos', 'missing_hours', 'missing_services', 'missing_attributes'] as $code) {
            $plan['other_actions'][] = $this->action($code);
        }

        $this->mockRouter($plan);

        $result = app(GoogleProfileManagerIntelligenceEngine::class)->analyze($location, true);
        $analysis = GoogleProfileManagerAnalysis::query()->where('location_id', $location->id)->firstOrFail();

        $this->assertSame('missing_phone', $result->topAction['issue_code']);
        $this->assertCount(3, $result->otherActions);
        $this->assertCount(3, $analysis->deferred_actions);
        $this->assertSame(4, $analysis->capability_audit['customer_actions']);
        $this->assertSame(3, $analysis->capability_audit['deferred_actions']);
    }

    public function test_review_replies_are_context_only_and_never_a_profile_action(): void
    {
        $location = $this->location();
        $this->profileSnapshot($location);

        Review::factory()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'rating' => 3,
            'review_text' => 'Fine but slow.',
            'owner_reply_text' => null,
        ]);

        $plan = $this->plan();
        $plan['other_actions'] = [$this->action('awaiting_review_reply')];

        $this->mockRouter($plan);

        $result = app(GoogleProfileManagerIntelligenceEngine::class)->analyze($location, true);

        $this->assertSame('missing_phone', $result->topAction['issue_code']);
        $this->assertSame([], array_column($result->otherActions, 'issue_code'));
        $this->assertSame('awaiting_review_reply', $result->deferredActions[0]['issue_code']);
        $this->assertSame('other_workflow', $result->deferredActions[0]['deferred_reason']);
        $this->assertSame('reviews_awaiting_reply', $result->contextSignals()[0]['code']);
        $this->assertSame(1, $result->contextSignals()[0]['count']);
    }

    public function test_internal_address_conflict_is_never_a_customer_google_action(): void
    {
        $location = $this->location([
            'formatted_address' => '1st St #1, Jersey City, NJ 07302, USA',
            'address_components' => [
                ['types' => ['route'], 'long_name' => '1st Street'],
                ['types' => ['locality'], 'long_name' => 'Jersey City'],
            ],
            'google_maps_url' => 'https://maps.google.com/?cid=17030817452629342147',
        ]);
        $this->profileSnapshot($location, ['address' => '1 Exchange Pl, Jersey City, NJ 07302']);

        $context = app(GoogleProfileFactsBuilder::class)->build($location, 'h', 'v2');
        $conflict = collect($context['conflicts'])->firstWhere('field', 'address');

        $this->assertSame('greplio_record_needs_review', $conflict['class']);
        $this->assertFalse($conflict['customer_action_safe']);
        $this->assertStringContainsString('Google address components', $conflict['stored_source']);

        $plan = $this->plan();
        $plan['profile_state'] = GoogleProfileManager::STATE_IMPROVE;
        $plan['top_action'] = $this->action('profile_data_conflict');
        $plan['other_actions'] = [];

        $this->mockRouter($plan);

        $result = app(GoogleProfileManagerIntelligenceEngine::class)->analyze($location, true);

        $this->assertNull($result->topAction);
        $this->assertSame('internal_data_quality', $result->deferredActions[0]['deferred_reason']);
        $this->assertTrue($result->contractValid);
    }

    public function test_claim_state_evidence_is_provider_based_and_wording_stays_conditional(): void
    {
        $location = $this->location();
        $this->profileSnapshot($location, ['is_claimed' => false]);

        $context = app(GoogleProfileFactsBuilder::class)->build($location, 'h', 'v2');
        $evidence = $context['facts']['verified_profile']['claimed_evidence'];

        $this->assertSame('not_claimed', $context['facts']['verified_profile']['claimed_state']);
        $this->assertSame('raw_payload.is_claimed', $evidence['provider_field']);
        $this->assertSame('business_profile_snapshots.is_claimed', $evidence['source_table'].'.'.$evidence['source_column']);
        $this->assertSame('medium', $evidence['trust']);

        $plan = $this->plan();
        $plan['top_action'] = $this->action('unclaimed_profile');
        $plan['top_action']['title'] = 'Your profile is not claimed';
        $plan['top_action']['why_it_matters'] = 'The profile is unclaimed, so customers see incomplete information.';
        $plan['other_actions'] = [];

        $this->mockRouter($plan);

        $result = app(GoogleProfileManagerIntelligenceEngine::class)->analyze($location, true);

        $this->assertSame('Check owner access to this profile', $result->topAction['title']);
        $this->assertNotEmpty($result->capabilityAudit['claim_overstatements']);
    }

    public function test_internal_jargon_titles_are_replaced_with_plain_customer_wording(): void
    {
        $location = $this->location();
        $this->profileSnapshot($location, ['description' => 'Strada Neculau 2, 700522 Iași']);

        $plan = $this->plan();
        $plan['top_action'] = $this->action('missing_description');
        $plan['top_action']['title'] = 'Replace the address-only description';
        $plan['other_actions'] = [];

        $this->mockRouter($plan);

        $result = app(GoogleProfileManagerIntelligenceEngine::class)->analyze($location, true);

        $this->assertSame('Improve your business description', $result->topAction['title']);

        // The model also uses description aliases; they must not leak jargon either.
        $plan['top_action'] = $this->action('incomplete_description');
        $plan['top_action']['title'] = 'Replace the address-only description with a plain description';
        $this->mockRouter($plan);

        $result = app(GoogleProfileManagerIntelligenceEngine::class)->analyze($location, true);

        $this->assertSame('Improve your business description', $result->topAction['title']);
        $this->assertNotContains('incomplete_description', $result->capabilityAudit['unknown_issue_codes']);
    }

    public function test_an_up_to_date_profile_keeps_freshness_as_optional_upkeep(): void
    {
        $location = $this->location();
        $this->profileSnapshot($location);

        $plan = $this->plan();
        $plan['profile_state'] = GoogleProfileManager::STATE_UP_TO_DATE;
        $plan['top_action'] = $this->action('stale_google_posts');
        $plan['top_action']['priority'] = GoogleProfileManager::PRIORITY_KEEP_FRESH;
        $plan['other_actions'] = [];

        $this->mockRouter($plan);

        $result = app(GoogleProfileManagerIntelligenceEngine::class)->analyze($location, true);

        $this->assertTrue($result->contractValid);
        $this->assertSame(GoogleProfileManager::STATE_UP_TO_DATE, $result->state());
        $this->assertNull($result->topAction);
        $this->assertCount(1, $result->otherActions);
        $this->assertSame('stale_google_posts', $result->otherActions[0]['issue_code']);
    }

    public function test_a_fix_action_flips_an_inconsistent_up_to_date_state(): void
    {
        $location = $this->location();
        $this->profileSnapshot($location);

        $plan = $this->plan();
        $plan['profile_state'] = GoogleProfileManager::STATE_UP_TO_DATE;
        $plan['other_actions'] = [];

        $this->mockRouter($plan);

        $result = app(GoogleProfileManagerIntelligenceEngine::class)->analyze($location, true);

        $this->assertSame(GoogleProfileManager::STATE_IMPROVE, $result->state());
        $this->assertSame('missing_phone', $result->topAction['issue_code']);
    }

    public function test_conflict_code_is_a_normal_action_without_an_internal_conflict(): void
    {
        $location = $this->location();
        $this->profileSnapshot($location);

        $plan = $this->plan();
        $plan['top_action'] = $this->action('profile_data_conflict');
        $plan['other_actions'] = [];

        $this->mockRouter($plan);

        $result = app(GoogleProfileManagerIntelligenceEngine::class)->analyze($location, true);

        $this->assertNotNull($result->topAction);
        $this->assertSame('profile_data_conflict', $result->topAction['issue_code']);
    }

    public function test_async_job_skips_paid_calls_when_the_fingerprint_is_unchanged(): void
    {
        $location = $this->location();
        $this->profileSnapshot($location);

        $calls = 0;
        $this->mockRouter($this->plan(), $calls);

        (new AnalyzeGoogleProfileManagerJob($location->id))->handle(
            app(GoogleProfileManagerIntelligenceEngine::class),
            app(GoogleProfileFactsBuilder::class),
            app(GoogleProfilePlaybookService::class),
        );
        $this->assertSame(1, $calls);

        (new AnalyzeGoogleProfileManagerJob($location->id))->handle(
            app(GoogleProfileManagerIntelligenceEngine::class),
            app(GoogleProfileFactsBuilder::class),
            app(GoogleProfilePlaybookService::class),
        );
        $this->assertSame(1, $calls);

        config()->set('queue.default', 'redis');
        $job = new AnalyzeGoogleProfileManagerJob($location->id);
        $this->assertSame('profile-intelligence', $job->queue);
        $this->assertSame('redis-intelligence', $job->connection);
    }

    public function test_playbook_is_versioned_immutable_and_never_fetches_pages_per_analysis(): void
    {
        $service = app(GoogleProfilePlaybookService::class);

        $first = $service->freeze(false);
        $second = $service->freeze(false);

        $this->assertSame($first->id, $second->id);
        $this->assertSame(1, GoogleProfilePlaybook::query()->count());

        $active = $service->active();

        $this->assertSame($first->version, $active['version']);
        $this->assertNotEmpty($active['sections']);
        $this->assertSame('https://support.google.com/business/answer/7091', $active['sources'][0]['url']);
        $this->assertSame(0, Http::recorded()->count());
    }

    public function test_shadow_command_writes_no_google_data_and_leaves_production_health_unchanged(): void
    {
        $location = $this->location(['phone' => null]);
        $this->profileSnapshot($location, ['phone' => null]);
        $tenant = Tenant::query()->findOrFail($location->tenant_id);

        $before = app(GoogleProfileHealthService::class)->issuesForTenant((int) $tenant->id)
            ->map(fn (array $issue): string => $issue['location_id'].'|'.$issue['code'])
            ->values()
            ->all();
        $snapshotsBefore = LocationSeoSnapshot::query()->count();

        $this->mockRouter($this->plan());

        $this->artisan('greplio:google-profile-manager:shadow', [
            '--tenant-id' => $tenant->id,
            '--output' => storage_path('app/greplio/google-profile-manager-test'),
        ])->assertSuccessful();

        $after = app(GoogleProfileHealthService::class)->issuesForTenant((int) $tenant->id)
            ->map(fn (array $issue): string => $issue['location_id'].'|'.$issue['code'])
            ->values()
            ->all();

        $this->assertSame($before, $after);
        $this->assertSame($snapshotsBefore, LocationSeoSnapshot::query()->count());
        $this->assertSame(0, Http::recorded()->count());

        File::deleteDirectory(storage_path('app/greplio/google-profile-manager-test'));
    }

    public function test_archive_download_is_restricted_to_the_tenant_admin(): void
    {
        $this->withExceptionHandling();

        $archivePath = storage_path('app/greplio/google-profile-manager-test/download.zip');
        File::ensureDirectoryExists(dirname($archivePath));
        File::put($archivePath, "PK\x03\x04 step28a test archive payload");

        config()->set('services.greplio.google_profile_manager_archive_path', $archivePath);

        $tenant = $this->createTenant();
        $admin = $this->createUser($tenant);
        app(TenantPermissionService::class)->assignTenantUserRole($tenant, $admin, TenancyPermissionConstants::ROLE_ADMIN);

        $response = $this->actingAs($admin)->get(route('dashboard.google-profile-manager-archive.download', $tenant));
        $response->assertOk();
        $response->assertHeader('content-type', 'application/zip');
        $this->assertStringContainsString(
            GoogleProfileManagerForensicArchiveService::ARCHIVE_NAME,
            (string) $response->headers->get('content-disposition'),
        );

        $otherTenant = $this->createTenant();
        $otherAdmin = $this->createUser($otherTenant);
        app(TenantPermissionService::class)->assignTenantUserRole($otherTenant, $otherAdmin, TenancyPermissionConstants::ROLE_ADMIN);

        $this->actingAs($otherAdmin)
            ->get(route('dashboard.google-profile-manager-archive.download', $tenant))
            ->assertForbidden();

        auth()->logout();
        $this->get(route('dashboard.google-profile-manager-archive.download', $tenant))->assertRedirect();

        File::delete($archivePath);
        File::deleteDirectory(storage_path('app/greplio/google-profile-manager-test'));
    }

    public function test_archive_packages_facts_plans_and_the_capability_audit_without_secrets(): void
    {
        $location = $this->location();
        $this->profileSnapshot($location);
        $tenant = Tenant::query()->findOrFail($location->tenant_id);

        $this->mockRouter($this->plan());
        app(GoogleProfileManagerIntelligenceEngine::class)->analyze($location, true);

        config()->set('services.greplio.google_profile_manager_archive_dir', storage_path('app/greplio/google-profile-manager-test'));
        config()->set('services.greplio.google_profile_manager_archive_path', storage_path('app/greplio/google-profile-manager-test/archive.zip'));

        $result = app(GoogleProfileManagerForensicArchiveService::class)->build($tenant);

        $this->assertTrue($result['zip_valid']);
        $this->assertSame('PASS', $result['secret_scan']['result']);
        $this->assertNotNull($result['sha256']);

        $zip = new \ZipArchive;
        $this->assertTrue($zip->open($result['zip']) === true);
        $names = [];

        for ($index = 0; $index < $zip->numFiles; $index++) {
            $names[] = (string) $zip->getNameIndex($index);
        }

        $zip->close();

        $this->assertContains('greplio-google-profile-manager-step28a/action-capability-audit.md', $names);
        $this->assertContains('greplio-google-profile-manager-step28a/prompt.json', $names);
        $this->assertContains('greplio-google-profile-manager-step28a/playbook.json', $names);

        File::deleteDirectory(storage_path('app/greplio/google-profile-manager-test'));
    }

    // ── helpers ──────────────────────────────────────────────

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function location(array $attributes = []): Location
    {
        $tenant = $this->createTenant();

        return Location::factory()->create($attributes + [
            'tenant_id' => $tenant->id,
            'name' => 'Profile Manager Location',
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function profileSnapshot(Location $location, array $attributes = [], ?string $syncedAt = null): BusinessProfileSnapshot
    {
        return BusinessProfileSnapshot::factory()->create($attributes + [
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'provider_slug' => 'dataforseo',
            'business_name' => (string) $location->name,
            'primary_category' => 'bar',
            'phone' => '+15550001111',
            'website' => 'https://example.test/',
            'address' => '1 Elm Street, Springfield, IL 62704',
            'work_hours' => ['timetable' => ['monday' => [['open' => ['hour' => 9]]]]],
            'total_photos' => 12,
            'description' => 'A neighbourhood place.',
            'raw_payload' => ['logo' => true, 'services' => [['name' => 'Dinner']]],
            'synced_at' => $syncedAt ?? now()->subHour(),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function action(string $issueCode): array
    {
        return [
            'issue_code' => $issueCode,
            'title' => 'Improve '.str_replace('_', ' ', $issueCode),
            'why_it_matters' => 'This helps customers see accurate information about the business and what it offers.',
            'recommended_action' => 'Update this detail and keep it accurate.',
            'action_type' => 'customer_edit_in_google',
            'priority' => 'IMPROVE',
            'fact_basis' => ['verified_profile'],
            'customer_impact' => 'Customers get clearer information.',
            'local_visibility_relevance' => null,
            'action_capability' => GoogleProfileManager::CAPABILITY_OPEN_GOOGLE,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function plan(): array
    {
        return [
            'profile_state' => GoogleProfileManager::STATE_FIX_FIRST,
            'top_action' => [
                'issue_code' => 'missing_phone',
                'title' => 'Add your phone number',
                'why_it_matters' => 'Customers cannot call the business without a current phone number.',
                'recommended_action' => 'Add the business phone number in Google so customers can reach you.',
                'action_type' => 'customer_edit_in_google',
                'priority' => 'FIX_FIRST',
                'fact_basis' => ['verified_profile.phone'],
                'customer_impact' => 'Customers can call before they visit.',
                'local_visibility_relevance' => null,
                'action_capability' => GoogleProfileManager::CAPABILITY_OPEN_GOOGLE,
            ],
            'other_actions' => [[
                'issue_code' => 'missing_logo',
                'title' => 'Upload a logo',
                'why_it_matters' => 'A logo makes the profile easy to recognise.',
                'recommended_action' => 'Upload the business logo in Google.',
                'action_type' => 'customer_edit_in_google',
                'priority' => 'IMPROVE',
                'fact_basis' => ['verified_profile.logo_present'],
                'customer_impact' => 'Customers recognise the brand faster.',
                'local_visibility_relevance' => null,
                'action_capability' => GoogleProfileManager::CAPABILITY_OPEN_GOOGLE,
            ]],
            'what_is_good' => ['Opening hours are complete.'],
            'warnings' => [],
        ];
    }

    /**
     * @param  array<string, mixed>|null  $structured
     */
    private function mockRouter(?array $structured, ?int &$calls = null): void
    {
        $calls = 0;

        $this->mock(GreplioAiRouter::class, function (MockInterface $mock) use ($structured, &$calls): void {
            $mock->shouldReceive('run')->andReturnUsing(function () use ($structured, &$calls): GreplioAiResult {
                $calls++;

                if ($structured === null) {
                    throw new GreplioAiException(
                        GreplioAiException::CATEGORY_INSUFFICIENT_BALANCE,
                        'AI provider request failed.',
                    );
                }

                return new GreplioAiResult(
                    task: GreplioAiTask::GOOGLE_PROFILE_MANAGER,
                    provider: 'deepseek',
                    model: 'deepseek-v4-pro',
                    protocol: 'responses',
                    content: (string) json_encode($structured),
                    structured: $structured,
                    inputTokens: 1200,
                    outputTokens: 400,
                    latencyMs: 2100.0,
                );
            });
        });
    }
}
