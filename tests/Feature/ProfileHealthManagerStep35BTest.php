<?php

namespace Tests\Feature;

use App\Constants\GoogleProfileHealthIssueStatus;
use App\Constants\GoogleProfileManager;
use App\Constants\GreplioAiTask;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Pages\GoogleProfileHealth;
use App\Models\BusinessProfileSnapshot;
use App\Models\GoogleProfileHealthIssue;
use App\Models\GoogleProfileManagerAnalysis;
use App\Models\Location;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Greplio\Ai\GreplioAiResult;
use App\Services\Greplio\Ai\GreplioAiRouter;
use App\Services\Greplio\ProfileManager\GoogleProfileFactsBuilder;
use App\Services\Greplio\ProfileManager\GoogleProfileHealthIssueMaterializer;
use App\Services\Greplio\ProfileManager\GoogleProfileHealthIssueWorkflowService;
use App\Services\Greplio\ProfileManager\GoogleProfileIssuePredicate;
use App\Services\Greplio\ProfileManager\GoogleProfileManagerIntelligenceEngine;
use App\Services\Greplio\ProfileManager\GoogleProfilePlaybookService;
use App\Services\Greplio\ProfileManager\ProfileBusinessInformationPreparer;
use App\Services\Greplio\ProfileManager\ProfileHealthCustomerContract;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Mockery\MockInterface;

/**
 * Step 35B — truth fixes and the KISS Profile Manager contract.
 *
 * No provider call: HTTP is faked and the AI router is mocked. AI is never
 * exercised on render.
 */
class ProfileHealthManagerStep35BTest extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        Http::fake();
        config()->set('services.greplio.google_profile_manager_canonical_enabled', true);
    }

    public function test_verification_runs_from_facts_even_when_the_ai_plan_is_stale(): void
    {
        [$tenant] = $this->actor();
        $location = $this->location($tenant, 'Stale Plan Location');
        $this->plan($tenant, $location, ['phone' => null]);

        $issue = GoogleProfileHealthIssue::factory()->forLocation($location, 'missing_phone')->create([
            'status' => GoogleProfileHealthIssueStatus::NEEDS_ACTION,
        ]);

        /* The plan stays stale (an old fingerprint), but the facts show a phone. */
        $this->snapshot($location, ['phone' => '+40711111111']);

        $result = app(GoogleProfileHealthIssueMaterializer::class)->materializeLocation($location);

        $this->assertFalse($result['materialized'], 'the stale plan must not create or update tasks');
        $this->assertSame('stale_plan', $result['reason']);
        $this->assertSame(1, $result['verified']);
        $this->assertSame(GoogleProfileHealthIssueStatus::RESOLVED, $issue->refresh()->status);
        $this->assertSame(GoogleProfileHealthIssueStatus::RESOLUTION_VERIFIED, $issue->resolution_source);
    }

    public function test_condition_signatures_track_the_material_condition_only(): void
    {
        [$tenant] = $this->actor();
        $location = $this->location($tenant, 'Signature Location');
        $this->snapshot($location, ['phone' => null]);

        $predicate = app(GoogleProfileIssuePredicate::class);
        $before = $predicate->signatures($location, ['missing_phone'])['missing_phone'];

        /* An unchanged condition keeps the signature, even after another sync. */
        $this->snapshot($location, ['phone' => null]);
        $this->assertSame($before, $predicate->signatures($location, ['missing_phone'])['missing_phone']);

        /* The material condition changes when a phone appears. */
        $this->snapshot($location, ['phone' => '+40722222222']);
        $after = $predicate->signatures($location, ['missing_phone'])['missing_phone'];

        $this->assertNotSame($before, $after);
    }

    public function test_a_dismissed_issue_stays_dismissed_until_the_condition_materially_changes(): void
    {
        [$tenant, $user] = $this->actor();
        $location = $this->location($tenant, 'Dismissal Location');
        $this->plan($tenant, $location, ['phone' => null]);
        app(GoogleProfileHealthIssueMaterializer::class)->materializeTenant((int) $tenant->getKey());

        $issue = GoogleProfileHealthIssue::query()->where('location_id', $location->id)->firstOrFail();
        app(GoogleProfileHealthIssueWorkflowService::class)->dismiss($issue, $user, 'other', 'Not needed now.');

        /* Same condition, fresh plan: stays dismissed. */
        $this->plan($tenant, $location, ['phone' => null]);
        app(GoogleProfileHealthIssueMaterializer::class)->materializeTenant((int) $tenant->getKey());
        $this->assertSame(GoogleProfileHealthIssueStatus::DISMISSED, $issue->refresh()->status);

        /*
         * A materially different condition (a phone now exists) is fixed by the
         * predicate; the human dismissal still wins for the row itself, and the
         * topic never becomes a customer task again.
         */
        $this->plan($tenant, $location, ['phone' => '+40733333333']);
        app(GoogleProfileHealthIssueMaterializer::class)->materializeTenant((int) $tenant->getKey());
        $this->assertSame(GoogleProfileHealthIssueStatus::DISMISSED, $issue->refresh()->status);
        $this->assertSame(
            GoogleProfileIssuePredicate::RESULT_FIXED,
            app(GoogleProfileIssuePredicate::class)->evaluateMany($location, ['missing_phone'])['missing_phone']['result'],
        );
        $this->assertSame([], app(ProfileHealthCustomerContract::class)->tasks($location));
    }

    public function test_a_fixed_condition_never_keeps_problem_worded_detail(): void
    {
        [$tenant] = $this->actor();
        $location = $this->location($tenant, 'Wording Location');
        $this->snapshot($location, ['phone' => '+40744444444']);

        $evaluation = app(GoogleProfileIssuePredicate::class)
            ->evaluateMany($location, ['missing_phone'])['missing_phone'];

        $this->assertSame(GoogleProfileIssuePredicate::RESULT_FIXED, $evaluation['result']);
        $this->assertStringContainsString('phone number is now published', (string) $evaluation['detail']);
        $this->assertStringNotContainsString('No phone number is published', (string) $evaluation['detail']);
        $this->assertSame(GoogleProfileIssuePredicate::TRUTH_FIXED, $evaluation['truth_label']);
    }

    public function test_publish_google_post_never_surfaces_as_a_profile_health_task(): void
    {
        [$tenant] = $this->actor();
        $location = $this->location($tenant, 'Posts Location');
        $this->snapshot($location);

        GoogleProfileHealthIssue::factory()->forLocation($location, 'publish_google_post')->create([
            'action_capability' => GoogleProfileManager::CAPABILITY_GREPLIO_CAN_DO,
        ]);
        GoogleProfileHealthIssue::factory()->forLocation($location, 'missing_hours')->create([
            'status' => GoogleProfileHealthIssueStatus::NEEDS_ACTION,
        ]);

        $contract = app(ProfileHealthCustomerContract::class);
        $detail = $contract->detail($location);

        $this->assertSame('Business hours', $detail['primary']['label']);
        $this->assertNotContains('Google Post activity', array_column($detail['secondary'], 'label'));
        $this->assertSame([], array_filter($detail['secondary'], fn (array $task): bool => $task['group'] === 'posting'));
    }

    public function test_related_issues_group_into_one_customer_task(): void
    {
        [$tenant] = $this->actor();
        $location = $this->location($tenant, 'Grouping Location');
        $this->snapshot($location, ['phone' => null, 'website' => null]);

        GoogleProfileHealthIssue::factory()->forLocation($location, 'missing_phone')->create();
        GoogleProfileHealthIssue::factory()->forLocation($location, 'missing_website')->create();

        $contract = app(ProfileHealthCustomerContract::class);
        $tasks = $contract->tasks($location);

        $this->assertCount(1, $tasks, 'phone and website are one customer job');
        $this->assertSame('contact_details', $tasks[0]['group']);
        $this->assertCount(2, $tasks[0]['issues']);
        $this->assertSame('CUSTOMER_ACTION_REQUIRED', $tasks[0]['capability']);
    }

    public function test_owner_access_never_outranks_a_stronger_factual_issue(): void
    {
        [$tenant] = $this->actor();
        $location = $this->location($tenant, 'Access Location');
        $this->snapshot($location, ['phone' => null, 'is_claimed' => false]);

        GoogleProfileHealthIssue::factory()->forLocation($location, 'unclaimed_profile')->create();
        GoogleProfileHealthIssue::factory()->forLocation($location, 'missing_phone')->create();

        $detail = app(ProfileHealthCustomerContract::class)->detail($location);

        $this->assertSame('Contact details', $detail['primary']['label']);
        $this->assertContains('Profile access', array_column($detail['secondary'], 'label'));
    }

    public function test_ready_for_you_requires_a_current_grounded_preparation(): void
    {
        [$tenant] = $this->actor();
        $location = $this->location($tenant, 'Preparation Location');
        $this->snapshot($location, [
            'description' => '1 Elm Street, Springfield, IL 62704',
            'phone' => '+15550001111',
            'raw_payload' => [
                'logo' => true,
                'services' => [['name' => 'Lunch'], ['name' => 'Dinner']],
            ],
        ]);

        GoogleProfileHealthIssue::factory()->forLocation($location, 'missing_description')->create();

        $this->mockRouter('A neighbourhood restaurant known for generous portions, a relaxed atmosphere and friendly service.');

        $preparation = app(ProfileBusinessInformationPreparer::class)->prepare($location);
        $this->assertNotNull($preparation);
        $this->assertNotEmpty($preparation->description());

        $contract = app(ProfileHealthCustomerContract::class);
        $detail = $contract->detail($location);

        $this->assertSame('ready_for_you', $detail['primary']['state']);
        $this->assertSame('GREPLIO_PREPARED', $detail['primary']['capability']);

        /*
         * Stale prepared wording must never render after the facts changed. The
         * explicit sync time makes the fingerprint change deterministic (the
         * verified snapshot time is part of the grounded context).
         */
        $this->snapshot($location, [
            'description' => '1 Elm Street, Springfield, IL 62704',
            'phone' => '+15559999999',
            'synced_at' => now()->subMinutes(5),
        ]);
        $stale = $contract->detail($location);

        $this->assertSame('needs_you', $stale['primary']['state']);
        $this->assertNull($stale['primary']['prepared']);
    }

    public function test_a_thin_profile_is_never_forced_into_ready_for_you(): void
    {
        [$tenant] = $this->actor();
        $location = $this->location($tenant, 'Thin Profile Location');
        $this->snapshot($location, [
            'description' => '1 Elm Street, Springfield, IL 62704',
            'primary_category' => null,
            'total_photos' => 0,
        ]);

        $this->mock(GreplioAiRouter::class, function (MockInterface $mock): void {
            $mock->shouldNotReceive('run');
        });

        $preparation = app(ProfileBusinessInformationPreparer::class)->prepare($location);

        $this->assertNull($preparation, 'without grounding facts Greplio prepares nothing');

        GoogleProfileHealthIssue::factory()->forLocation($location, 'missing_description')->create();
        $detail = app(ProfileHealthCustomerContract::class)->detail($location);

        $this->assertSame('needs_you', $detail['primary']['state']);
    }

    public function test_the_profile_summary_never_shows_a_raw_category_slug_or_broken_plural(): void
    {
        [$tenant] = $this->actor();
        $location = $this->location($tenant, 'Summary Location');
        $this->snapshot($location, ['primary_category' => 'dental_clinic', 'total_photos' => 1]);

        $summary = app(ProfileHealthCustomerContract::class)->detail($location)['profile_summary'];

        $this->assertStringContainsString('Dental clinic', $summary);
        $this->assertStringContainsString('1 photo', $summary);
        $this->assertStringNotContainsString('dental_clinic', $summary);
        $this->assertStringNotContainsString('1 photos', $summary);
    }

    public function test_the_manager_renders_without_provider_or_ai_calls_and_stays_tenant_scoped(): void
    {
        [$tenant, $user] = $this->actor();
        $location = $this->location($tenant, 'Visible Manager Location');
        $this->snapshot($location, ['phone' => null]);
        GoogleProfileHealthIssue::factory()->forLocation($location, 'missing_phone')->create();

        [$otherTenant] = $this->actor();
        $hidden = $this->location($otherTenant, 'Hidden Manager Location');
        $this->snapshot($hidden, ['phone' => null]);
        GoogleProfileHealthIssue::factory()->forLocation($hidden, 'missing_phone')->create();

        $this->mock(GreplioAiRouter::class, function (MockInterface $mock): void {
            $mock->shouldNotReceive('run');
        });

        $this->actingAs($user);
        $this->setDashboardTenant($tenant);

        Livewire::test(GoogleProfileHealth::class)
            ->assertOk()
            ->assertSee('Visible Manager Location')
            ->assertSee('Needs you')
            ->assertSee('Add your phone number and website')
            ->assertDontSee('Hidden Manager Location')
            ->mountAction('locationDetails', ['location' => $location->id])
            ->assertMountedActionModalSee(['Profile summary', 'Most important', 'Verification'])
            ->assertMountedActionModalDontSee(['deepseek', 'GREPLIO_CAN_DO', 'condition_signature']);

        Http::assertNothingSent();
    }

    // ── helpers ──────────────────────────────────────────────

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
            'primary_category' => 'restaurant',
            'phone' => '+15550001111',
            'website' => 'https://example.test/',
            'address' => '1 Elm Street, Springfield, IL 62704',
            'work_hours' => ['timetable' => ['monday' => [['open' => ['hour' => 9]]]]],
            'total_photos' => 12,
            'is_claimed' => true,
            'description' => 'A neighbourhood place customers keep coming back to.',
            'raw_payload' => ['logo' => true, 'services' => [['name' => 'Dinner']]],
            'synced_at' => now()->subHour(),
        ]);
    }

    /**
     * Store a plan whose fingerprint corresponds to the current facts version of
     * the passed profile attributes.
     *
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

        /* Mirror the plan shape the materializer reads: one fix-first action per missing field. */
        $actions = [];

        $phone = array_key_exists('phone', $profileAttributes) ? $profileAttributes['phone'] : '+15550001111';
        $description = array_key_exists('description', $profileAttributes) ? $profileAttributes['description'] : 'A neighbourhood place customers keep coming back to.';

        foreach (['missing_phone' => $phone, 'missing_description' => $description] as $key => $value) {
            $missing = $key === 'missing_phone' ? $value === null : ! is_string($value) || mb_strlen((string) $value) < 40;

            if ($missing) {
                $actions[] = [
                    'issue_code' => $key,
                    'title' => $key === 'missing_phone' ? 'Add your phone number' : 'Improve your business description',
                    'why' => 'Customers cannot tell what they need to know from the profile.',
                    'action' => 'Update this in your Google Business Profile.',
                    'priority' => GoogleProfileManager::PRIORITY_IMPROVE,
                    'action_capability' => GoogleProfileManager::CAPABILITY_OPEN_GOOGLE,
                    'fact_basis' => [],
                ];
            }
        }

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
                'top_action' => $actions[0] ?? null,
                'other_actions' => array_slice($actions, 1),
                'what_is_good' => [],
                'deferred_actions' => [],
                'warnings' => [],
                'capability_audit' => [],
                'analyzed_at' => now(),
            ],
        );
    }

    private function mockRouter(string $description): void
    {
        $this->mock(GreplioAiRouter::class, function (MockInterface $mock) use ($description): void {
            $mock->shouldReceive('run')->atLeast()->once()->andReturn(new GreplioAiResult(
                task: GreplioAiTask::GOOGLE_PROFILE_MANAGER,
                provider: 'deepseek',
                model: 'deepseek-v4-pro',
                protocol: 'responses',
                content: (string) json_encode(['description' => $description]),
                structured: ['description' => $description],
                inputTokens: 800,
                outputTokens: 120,
                latencyMs: 1500.0,
            ));
        });
    }

    private function setDashboardTenant(Tenant $tenant): void
    {
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);
    }
}
