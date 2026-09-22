<?php

namespace Tests\Feature;

use App\Constants\GoogleProfileHealthIssueStatus;
use App\Constants\GoogleProfileManager;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Pages\GoogleProfileHealth;
use App\Models\BusinessProfileSnapshot;
use App\Models\GoogleProfileHealthIssue;
use App\Models\GoogleProfileManagerAnalysis;
use App\Models\Location;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Greplio\Ai\GreplioAiRouter;
use App\Services\Greplio\ProfileManager\GoogleProfileFactsBuilder;
use App\Services\Greplio\ProfileManager\GoogleProfileHealthIssueMaterializer;
use App\Services\Greplio\ProfileManager\GoogleProfileIssuePredicate;
use App\Services\Greplio\ProfileManager\GoogleProfileManagerForensicArchiveService;
use App\Services\Greplio\ProfileManager\GoogleProfileManagerIntelligenceEngine;
use App\Services\Greplio\ProfileManager\GoogleProfilePlaybookService;
use App\Services\Greplio\ProfileManager\ProfileHealthStep35aForensics;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Mockery\MockInterface;

/**
 * Step 35A — Profile Health product-value forensic proofs.
 *
 * Predicate truth, status truth, capability truth, tenant isolation and the
 * "no provider or AI call on render" contract. No provider call is made: HTTP
 * is faked and any AI router use is asserted against.
 */
class ProfileHealthValueStep35aTest extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        Http::fake();
        config()->set('services.greplio.google_profile_manager_canonical_enabled', true);
    }

    public function test_every_stored_issue_is_classified_into_the_proposed_state(): void
    {
        [$tenant] = $this->actor();
        $location = $this->location($tenant, 'Classification Location');
        $this->snapshot($location);

        foreach ([
            'missing_phone' => ProfileHealthStep35aForensics::STATE_NEEDS_YOU,
            'missing_hours' => ProfileHealthStep35aForensics::STATE_NEEDS_YOU,
            'missing_description' => ProfileHealthStep35aForensics::STATE_NEEDS_YOU,
            'missing_logo' => ProfileHealthStep35aForensics::STATE_NEEDS_YOU,
            'missing_special_hours' => ProfileHealthStep35aForensics::STATE_MONITORING,
            'publish_google_post' => ProfileHealthStep35aForensics::STATE_DO_NOT_SURFACE,
            'unclaimed_profile' => ProfileHealthStep35aForensics::STATE_NEEDS_YOU,
        ] as $issueKey => $expectedState) {
            GoogleProfileHealthIssue::factory()->create([
                'tenant_id' => $tenant->id,
                'location_id' => $location->id,
                'issue_key' => $issueKey,
                'status' => GoogleProfileHealthIssueStatus::NEEDS_ACTION,
            ]);
        }

        $forensics = app(ProfileHealthStep35aForensics::class);
        $rows = $forensics->truthRows(
            collect([$location]),
            GoogleProfileHealthIssue::query()->where('tenant_id', $tenant->id)->get(),
        );

        $byKey = collect($rows)->keyBy('issue_key');

        $this->assertSame(ProfileHealthStep35aForensics::STATE_NEEDS_YOU, $byKey['missing_phone']['proposed_state']);
        $this->assertSame(ProfileHealthStep35aForensics::STATE_NEEDS_YOU, $byKey['missing_hours']['proposed_state']);
        $this->assertSame(ProfileHealthStep35aForensics::STATE_MONITORING, $byKey['missing_special_hours']['proposed_state']);
        $this->assertSame(ProfileHealthStep35aForensics::STATE_DO_NOT_SURFACE, $byKey['publish_google_post']['proposed_state']);
        $this->assertSame(ProfileHealthStep35aForensics::TIER_FACT_CONTACT, $byKey['missing_phone']['proposed_tier']);
        $this->assertSame(ProfileHealthStep35aForensics::TIER_COSMETIC, $byKey['missing_logo']['proposed_tier']);
    }

    public function test_a_verified_fixed_issue_is_not_surfaced_and_states_the_fixed_truth(): void
    {
        [$tenant] = $this->actor();
        $location = $this->location($tenant, 'Fixed Category Location');
        $this->snapshot($location, ['primary_category' => 'bar']);

        GoogleProfileHealthIssue::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'issue_key' => 'missing_primary_category',
            'status' => GoogleProfileHealthIssueStatus::RESOLVED,
            'resolution_source' => GoogleProfileHealthIssueStatus::RESOLUTION_VERIFIED,
            'verification' => [
                'result' => GoogleProfileIssuePredicate::RESULT_FIXED,
                'exists' => false,
                'trust' => 'high',
                'source' => 'verified_profile.primary_category',
                'detail' => 'No primary category is set.',
            ],
        ]);

        $forensics = app(ProfileHealthStep35aForensics::class);
        $rows = $forensics->truthRows(
            collect([$location]),
            GoogleProfileHealthIssue::query()->where('tenant_id', $tenant->id)->get(),
        );

        $this->assertSame(ProfileHealthStep35aForensics::STATE_DO_NOT_SURFACE, $rows[0]['proposed_state']);

        $verification = $this->predicateSection($tenant);

        /*
         * Step 35B fixed the Step 35A contradiction: a fixed condition no
         * longer keeps problem-worded detail.
         */
        $this->assertSame(0, $verification['summary']['fixed_issues_with_problem_worded_detail']);
        $this->assertSame(0, $verification['summary']['stored_vs_live_mismatches']);
        $this->assertSame('A primary category is now set on the profile.', $verification['rows'][0]['live_detail']);
    }

    public function test_predicate_truth_resolves_and_reopens_issues_independently_of_the_plan_wording(): void
    {
        [$tenant] = $this->actor();
        $location = $this->location($tenant, 'Status Truth Location');
        $this->plan($tenant, $location, ['primary_category' => 'bar']);

        $this->snapshot($location, ['phone' => '+15550001111']);
        $this->refreshPlanFingerprint($tenant, $location);

        $issue = GoogleProfileHealthIssue::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'issue_key' => 'missing_phone',
            'status' => GoogleProfileHealthIssueStatus::NEEDS_ACTION,
        ]);

        /* The verified facts have a phone: the open issue is verified fixed. */
        app(GoogleProfileHealthIssueMaterializer::class)->materializeLocation($location);

        $issue->refresh();
        $this->assertSame(GoogleProfileHealthIssueStatus::RESOLVED, $issue->status);
        $this->assertSame(GoogleProfileHealthIssueStatus::RESOLUTION_VERIFIED, $issue->resolution_source);
        $this->assertNotNull($issue->verified_fixed_at);

        /*
         * The phone disappears again. Verification only runs for a completed
         * analysis, so the plan fingerprint is refreshed the way the sync +
         * analyze job would; then the resolved issue reopens as still detected.
         */
        $this->snapshot($location, ['phone' => null]);
        $this->refreshPlanFingerprint($tenant, $location);
        app(GoogleProfileHealthIssueMaterializer::class)->materializeLocation($location);

        $issue->refresh();
        $this->assertSame(GoogleProfileHealthIssueStatus::NEEDS_ACTION, $issue->status);
    }

    public function test_capability_truth_never_claims_profile_field_writes(): void
    {
        [$tenant] = $this->actor();
        $location = $this->location($tenant, 'Capability Location');
        $this->snapshot($location);

        GoogleProfileHealthIssue::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'issue_key' => 'missing_description',
            'action_capability' => GoogleProfileManager::CAPABILITY_OPEN_GOOGLE,
        ]);
        GoogleProfileHealthIssue::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'issue_key' => 'publish_google_post',
            'action_capability' => GoogleProfileManager::CAPABILITY_GREPLIO_CAN_DO,
        ]);

        $matrix = app(ProfileHealthStep35aForensics::class)->truthRows(
            collect([$location]),
            GoogleProfileHealthIssue::query()->where('tenant_id', $tenant->id)->get(),
        );

        $rows = collect($matrix)->keyBy('issue_key');

        $this->assertSame(
            ProfileHealthStep35aForensics::STATE_DO_NOT_SURFACE,
            $rows['publish_google_post']['proposed_state'],
            'a post cadence issue belongs to the Google Posts workflow',
        );
        $this->assertSame(
            ProfileHealthStep35aForensics::STATE_NEEDS_YOU,
            $rows['missing_description']['proposed_state'],
            'Greplio cannot write the description into Google, so it needs the customer',
        );
        $this->assertNotSame(
            ProfileHealthStep35aForensics::STATE_GREPLIO_CAN_HANDLE,
            $rows['missing_description']['proposed_state'],
        );
    }

    public function test_the_page_shows_issues_without_any_provider_or_ai_call(): void
    {
        [$tenant, $user] = $this->actor();
        $location = $this->location($tenant, 'Render Location');
        $this->snapshot($location);

        GoogleProfileHealthIssue::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'status' => GoogleProfileHealthIssueStatus::NEEDS_ACTION,
            'title' => 'Add your opening hours',
        ]);

        $foreignTenant = $this->createTenant();
        $foreignLocation = $this->location($foreignTenant, 'Foreign Location');
        GoogleProfileHealthIssue::factory()->create([
            'tenant_id' => $foreignTenant->id,
            'location_id' => $foreignLocation->id,
            'status' => GoogleProfileHealthIssueStatus::NEEDS_ACTION,
            'title' => 'A foreign tenant issue',
        ]);

        $this->mock(GreplioAiRouter::class, function (MockInterface $mock): void {
            $mock->shouldNotReceive('run');
        });

        $this->actingAs($user);
        $this->setDashboardTenant($tenant);

        Livewire::test(GoogleProfileHealth::class)
            ->assertOk()
            ->assertSee('Render Location')
            ->assertDontSee('A foreign tenant issue');

        Http::assertNothingSent();
    }

    public function test_the_step35a_forensic_section_is_packaged_and_secret_scanned(): void
    {
        [$tenant] = $this->actor();
        $location = $this->location($tenant, 'Archive Location');
        $this->snapshot($location);

        GoogleProfileHealthIssue::factory()->create([
            'tenant_id' => $tenant->id,
            'location_id' => $location->id,
            'issue_key' => 'missing_phone',
            'status' => GoogleProfileHealthIssueStatus::NEEDS_ACTION,
        ]);

        $path = storage_path('app/greplio/google-profile-manager-test/step35a.zip');
        File::ensureDirectoryExists(dirname($path));
        config()->set('services.greplio.google_profile_manager_archive_path', $path);
        config()->set('services.greplio.google_profile_manager_archive_dir', storage_path('app/greplio/google-profile-manager-test'));

        $result = app(GoogleProfileManagerForensicArchiveService::class)->build($tenant);

        $this->assertTrue($result['zip_valid']);
        $this->assertSame('PASS', $result['secret_scan']['result']);
        $this->assertFileExists($result['zip']);

        $root = storage_path('app/greplio/google-profile-manager-test/'.GoogleProfileManagerForensicArchiveService::ROOT_DIR_NAME);

        foreach ([
            'architecture-map.md',
            'issues-truth-table.json',
            'issues-truth-table.csv',
            'predicate-state-verification.json',
            'value-classification.json',
            'capability-matrix.json',
            'duplicate-overlap-audit.json',
            'prioritization-contract.md',
            'customer-simulation.md',
            'google-source-notes.md',
            'current-ux-forensic.md',
        ] as $file) {
            $this->assertFileExists($root.'/step35a/'.$file, $file.' is missing from the Step 35A forensic section');
        }

        $classification = json_decode((string) File::get($root.'/step35a/value-classification.json'), true);
        $this->assertArrayHasKey('counts', $classification);
        $this->assertArrayHasKey(ProfileHealthStep35aForensics::STATE_NEEDS_YOU, $classification['counts']);

        $capacity = json_decode((string) File::get($root.'/step35a/capability-matrix.json'), true);
        $this->assertFalse($capacity['greplio_profile_write_capability']['can_update_google_profile_fields']);

        File::deleteDirectory(storage_path('app/greplio/google-profile-manager-test'));
        config()->set('services.greplio.google_profile_manager_archive_path', null);
        config()->set('services.greplio.google_profile_manager_archive_dir', null);
    }

    // ── helpers ──────────────────────────────────────────────

    /**
     * @return array<string, mixed>
     */
    private function predicateSection(Tenant $tenant): array
    {
        $forensics = app(ProfileHealthStep35aForensics::class);
        $build = $forensics->build($tenant);
        $decoded = json_decode($build['predicate-state-verification.json'], true);

        $this->assertIsArray($decoded, 'predicate verification must be JSON');

        return $decoded;
    }

    /**
     * @return array{0: Tenant, 1: User}
     */
    private function actor(): array
    {
        $tenant = $this->createTenant();

        return [$tenant, $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS,
        ])];
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function location(Tenant $tenant, string $name, array $attributes = []): Location
    {
        return Location::factory()->create($attributes + [
            'tenant_id' => $tenant->id,
            'name' => $name,
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function snapshot(Location $location, array $attributes = []): BusinessProfileSnapshot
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
            'is_claimed' => true,
            'description' => 'A neighbourhood place customers keep coming back to.',
            'raw_payload' => ['logo' => true, 'services' => [['name' => 'Dinner']], 'attributes' => [['name' => 'Outdoor seating']]],
            'synced_at' => now()->subHour(),
        ]);
    }

    /**
     * @param  array<string, mixed>  $profileAttributes
     */
    private function plan(Tenant $tenant, Location $location, array $profileAttributes = []): GoogleProfileManagerAnalysis
    {
        $this->snapshot($location, $profileAttributes);

        $context = app(GoogleProfileFactsBuilder::class)->build(
            $location,
            app(GoogleProfilePlaybookService::class)->summary()['hash'],
            GoogleProfileManagerIntelligenceEngine::PROMPT_VERSION,
        );

        return GoogleProfileManagerAnalysis::query()->updateOrCreate(
            [
                'tenant_id' => $tenant->id,
                'location_id' => $location->id,
                'prompt_version' => GoogleProfileManagerIntelligenceEngine::PROMPT_VERSION,
            ],
            [
                'playbook_version' => 'google-profile-playbook:test',
                'playbook_hash' => app(GoogleProfilePlaybookService::class)->summary()['hash'],
                'context_fingerprint' => $context['fingerprint'],
                'provider' => 'deepseek',
                'model' => 'deepseek-v4-pro',
                'profile_state' => GoogleProfileManager::STATE_IMPROVE,
                'contract_valid' => true,
                'facts' => $context['facts'],
                'top_action' => null,
                'other_actions' => [],
                'what_is_good' => [],
                'deferred_actions' => [],
                'warnings' => [],
                'capability_audit' => [],
                'analyzed_at' => now(),
            ],
        );
    }

    private function setDashboardTenant(Tenant $tenant): void
    {
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);
    }

    /**
     * Simulate the completed analysis that follows a profile sync: the stored
     * plan now matches the current verified facts, so verification may run.
     */
    private function refreshPlanFingerprint(Tenant $tenant, Location $location): void
    {
        $context = app(GoogleProfileFactsBuilder::class)->build(
            $location,
            app(GoogleProfilePlaybookService::class)->summary()['hash'],
            GoogleProfileManagerIntelligenceEngine::PROMPT_VERSION,
        );

        GoogleProfileManagerAnalysis::query()
            ->where('tenant_id', $tenant->id)
            ->where('location_id', $location->id)
            ->update([
                'context_fingerprint' => $context['fingerprint'],
                'facts' => $context['facts'],
                'analyzed_at' => now(),
            ]);
    }
}
