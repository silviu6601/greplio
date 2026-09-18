<?php

namespace Tests\Feature;

use App\Constants\GoogleProfileHealthIssueStatus;
use App\Constants\GoogleProfileManager;
use App\Models\BusinessProfileSnapshot;
use App\Models\GoogleProfileHealthIssue;
use App\Models\GoogleProfileManagerAnalysis;
use App\Models\Location;
use App\Models\LocationBusinessPost;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Greplio\ProfileManager\GoogleProfileFactsBuilder;
use App\Services\Greplio\ProfileManager\GoogleProfileHealthIssueMaterializer;
use App\Services\Greplio\ProfileManager\GoogleProfileHealthIssueWorkflowService;
use App\Services\Greplio\ProfileManager\GoogleProfileIssuePredicate;
use App\Services\Greplio\ProfileManager\GoogleProfileManagerIntelligenceEngine;
use App\Services\Greplio\ProfileManager\GoogleProfilePlaybookService;
use Illuminate\Support\Facades\Http;

/**
 * Step 28B.1.1 — deterministic verification truth.
 *
 * The AI plan decides what matters most; the verified profile facts alone
 * decide whether an issue still exists. No provider calls: HTTP is faked and
 * the plans are stored rows.
 */
class GoogleProfileHealthVerificationStep28B11Test extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        Http::fake();
        config()->set('services.greplio.google_profile_manager_canonical_enabled', true);
    }

    public function test_predicates_read_the_verified_facts_for_every_real_issue_type(): void
    {
        [$tenant] = $this->actor();
        $location = $this->location($tenant, 'Predicate Location');

        $this->snapshot($location, [
            'phone' => null,
            'website' => null,
            'work_hours' => null,
            'description' => 'Strada Neculau 2, 700522 Iași',
            'raw_payload' => ['logo' => false],
            'total_photos' => 2,
            'is_claimed' => false,
        ]);

        $predicate = app(GoogleProfileIssuePredicate::class);
        $results = $predicate->evaluateMany($location, [
            'missing_phone',
            'missing_description',
            'missing_logo',
            'weak_photos',
            'missing_special_hours',
            'publish_google_post',
            'unclaimed_profile',
        ]);

        foreach ($results as $key => $evaluation) {
            $this->assertSame(GoogleProfileIssuePredicate::RESULT_PRESENT, $evaluation['result'], $key.' should still be present');
            $this->assertTrue($evaluation['exists'], $key.' exists');
            $this->assertNotNull($evaluation['source'], $key.' has a fact source');
        }

        $this->assertSame('business_profile_snapshots.is_claimed', $results['unclaimed_profile']['source']);
        $this->assertSame('medium', $results['unclaimed_profile']['trust']);
        $this->assertSame('verified_profile.description', $results['missing_description']['source']);
    }

    public function test_fixed_facts_flip_the_same_predicates(): void
    {
        [$tenant] = $this->actor();
        $location = $this->location($tenant, 'Fixed Location');

        $this->snapshot($location, [
            'phone' => '+40711111111',
            'website' => 'https://example.test/',
            'work_hours' => ['timetable' => ['monday' => [['open' => ['hour' => 9]]]]],
            'description' => 'A family dental clinic in Iași offering preventive care, implants and orthodontics.',
            'raw_payload' => ['logo' => true],
            'total_photos' => 24,
            'is_claimed' => true,
        ]);
        $this->postSnapshot($location, now()->subDays(3));

        $results = app(GoogleProfileIssuePredicate::class)->evaluateMany($location, [
            'missing_phone',
            'missing_website',
            'missing_hours',
            'missing_description',
            'missing_logo',
            'weak_photos',
            'publish_google_post',
            'unclaimed_profile',
        ]);

        foreach ($results as $key => $evaluation) {
            $this->assertSame(GoogleProfileIssuePredicate::RESULT_FIXED, $evaluation['result'], $key.' should be fixed');
            $this->assertFalse($evaluation['exists'], $key.' does not exist');
        }
    }

    public function test_an_issue_missing_from_the_ai_plan_but_present_in_facts_stays_open(): void
    {
        [$tenant] = $this->actor();
        $location = $this->location($tenant, 'Rooftop Bars NYC');
        $facts = ['phone' => null, 'website' => null];

        // Case A — the plan surfaces the phone issue.
        $this->plan($tenant, $location, [
            'top_action' => $this->action('missing_phone', 'Add a phone number'),
            'other_actions' => [$this->action('missing_website', 'Add your website')],
        ], $facts);
        app(GoogleProfileHealthIssueMaterializer::class)->materializeTenant((int) $tenant->getKey());

        $this->assertSame(2, GoogleProfileHealthIssue::query()->where('location_id', $location->id)->count());

        // The next plan only surfaces another, more important problem.
        $this->plan($tenant, $location, [
            'top_action' => $this->action('missing_logo', 'Add your logo'),
            'other_actions' => [],
        ], $facts);
        app(GoogleProfileHealthIssueMaterializer::class)->materializeTenant((int) $tenant->getKey());

        $phone = GoogleProfileHealthIssue::query()->where('location_id', $location->id)->where('issue_key', 'missing_phone')->firstOrFail();

        $this->assertSame(GoogleProfileHealthIssueStatus::NEEDS_ACTION, $phone->status);
        $this->assertSame(GoogleProfileIssuePredicate::RESULT_PRESENT, $phone->verificationResult());
        $this->assertSame('verified_profile.phone', $phone->verificationSourceLabel());
        $this->assertSame(3, GoogleProfileHealthIssue::query()->where('location_id', $location->id)->count());
    }

    public function test_an_issue_actually_fixed_in_the_facts_is_verified_fixed(): void
    {
        [$tenant] = $this->actor();
        $location = $this->location($tenant, 'La Umbreluțe');

        // Case B — present first.
        $this->plan($tenant, $location, [
            'top_action' => $this->action('missing_phone', 'Add a phone number'),
            'other_actions' => [],
        ], ['phone' => null]);
        app(GoogleProfileHealthIssueMaterializer::class)->materializeTenant((int) $tenant->getKey());

        $issue = GoogleProfileHealthIssue::query()->where('location_id', $location->id)->firstOrFail();
        $this->assertSame(GoogleProfileHealthIssueStatus::NEEDS_ACTION, $issue->status);

        // The verified profile now actually shows a phone number.
        $this->plan($tenant, $location, [
            'top_action' => $this->action('missing_logo', 'Add your logo'),
            'other_actions' => [],
        ], ['phone' => '+40722222222', 'raw_payload' => ['logo' => false]]);
        $result = app(GoogleProfileHealthIssueMaterializer::class)->materializeTenant((int) $tenant->getKey());

        $issue->refresh();

        $this->assertSame(1, $result['verified']);
        $this->assertSame(GoogleProfileHealthIssueStatus::RESOLVED, $issue->status);
        $this->assertSame(GoogleProfileHealthIssueStatus::RESOLUTION_VERIFIED, $issue->resolution_source);
        $this->assertNotNull($issue->verified_fixed_at);
        $this->assertSame('Verified fixed on Google', $issue->verificationLabel());
    }

    public function test_user_resolved_issue_with_still_present_facts_reopens(): void
    {
        [$tenant, $user] = $this->actor();
        $location = $this->location($tenant, 'Berăria Veche');

        $this->plan($tenant, $location, [
            'top_action' => $this->action('missing_hours', 'Add regular opening hours'),
            'other_actions' => [],
        ], ['work_hours' => null]);
        app(GoogleProfileHealthIssueMaterializer::class)->materializeTenant((int) $tenant->getKey());

        $issue = GoogleProfileHealthIssue::query()->where('location_id', $location->id)->firstOrFail();
        app(GoogleProfileHealthIssueWorkflowService::class)->resolve($issue, $user);

        app(GoogleProfileHealthIssueMaterializer::class)->materializeTenant((int) $tenant->getKey());
        $issue->refresh();

        $this->assertSame(GoogleProfileHealthIssueStatus::NEEDS_ACTION, $issue->status);
        $this->assertSame('still_detected_in_latest_google_profile', $issue->plan_provenance['reopened_reason']);
        $this->assertSame('Still detected on Google', $issue->verificationLabel());
    }

    public function test_user_resolved_issue_confirmed_by_facts_becomes_verified_fixed(): void
    {
        [$tenant, $user] = $this->actor();
        $location = $this->location($tenant, 'Dental Clinic Demo Postify');

        $this->plan($tenant, $location, [
            'top_action' => $this->action('missing_logo', 'Add your logo'),
            'other_actions' => [],
        ], ['raw_payload' => ['logo' => false]]);
        app(GoogleProfileHealthIssueMaterializer::class)->materializeTenant((int) $tenant->getKey());

        $issue = GoogleProfileHealthIssue::query()->where('location_id', $location->id)->firstOrFail();
        app(GoogleProfileHealthIssueWorkflowService::class)->resolve($issue, $user);

        // The next verified profile shows the logo.
        $this->plan($tenant, $location, [
            'top_action' => $this->action('missing_phone', 'Add a phone number'),
            'other_actions' => [],
        ], ['raw_payload' => ['logo' => true]]);
        app(GoogleProfileHealthIssueMaterializer::class)->materializeTenant((int) $tenant->getKey());

        $issue->refresh();

        $this->assertSame(GoogleProfileHealthIssueStatus::RESOLVED, $issue->status);
        $this->assertSame(GoogleProfileHealthIssueStatus::RESOLUTION_VERIFIED, $issue->resolution_source);
        $this->assertNotNull($issue->verified_fixed_at);
    }

    public function test_dismissed_issue_with_unchanged_condition_stays_dismissed(): void
    {
        [$tenant, $user] = $this->actor();
        $location = $this->location($tenant, 'Rooftop Bars NYC');

        $this->plan($tenant, $location, [
            'top_action' => $this->action('weak_photos', 'Add more current photos'),
            'other_actions' => [],
        ], ['total_photos' => 2]);
        app(GoogleProfileHealthIssueMaterializer::class)->materializeTenant((int) $tenant->getKey());

        $issue = GoogleProfileHealthIssue::query()->where('location_id', $location->id)->firstOrFail();
        app(GoogleProfileHealthIssueWorkflowService::class)->dismiss($issue, $user, 'business_choice');

        app(GoogleProfileHealthIssueMaterializer::class)->materializeTenant((int) $tenant->getKey());
        $issue->refresh();

        $this->assertSame(GoogleProfileHealthIssueStatus::DISMISSED, $issue->status);
        $this->assertSame('business_choice', $issue->dismissal_reason);
        $this->assertSame(GoogleProfileIssuePredicate::RESULT_PRESENT, $issue->verificationResult());
    }

    public function test_rerunning_materialization_never_duplicates_issue_rows(): void
    {
        [$tenant] = $this->actor();
        $location = $this->location($tenant, 'La Umbreluțe');

        $this->plan($tenant, $location, [
            'top_action' => $this->action('missing_phone', 'Add a phone number'),
            'other_actions' => [],
        ], ['phone' => null]);

        $materializer = app(GoogleProfileHealthIssueMaterializer::class);
        $materializer->materializeTenant((int) $tenant->getKey());
        $materializer->materializeTenant((int) $tenant->getKey());
        $materializer->materializeTenant((int) $tenant->getKey());

        $this->assertSame(1, GoogleProfileHealthIssue::query()->where('location_id', $location->id)->count());
    }

    public function test_an_unverifiable_issue_is_never_resolved(): void
    {
        [$tenant] = $this->actor();
        $location = $this->location($tenant, 'Unknown Facts Location');

        GoogleProfileHealthIssue::factory()->forLocation($location, 'publish_google_post')->create([
            'title' => 'Publish a current update',
        ]);

        // No verified snapshot at all: the predicate cannot confirm anything.
        app(GoogleProfileHealthIssueMaterializer::class)->materializeTenant((int) $tenant->getKey(), (int) $location->id);

        $issue = GoogleProfileHealthIssue::query()->where('location_id', $location->id)->firstOrFail();

        $this->assertSame(GoogleProfileHealthIssueStatus::NEEDS_ACTION, $issue->status);
    }

    // ── helpers ──────────────────────────────────────────────

    /**
     * @return array{0: Tenant, 1: User}
     */
    private function actor(): array
    {
        $tenant = $this->createTenant();

        return [$tenant, $this->createUser($tenant)];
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
    private function snapshot(Location $location, array $attributes = [], array $observed = [], mixed $syncedAt = null): BusinessProfileSnapshot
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
            'raw_payload' => ['logo' => true, 'services' => [['name' => 'Dinner']]],
            'synced_at' => $syncedAt ?? now()->subHour(),
        ]);
    }

    private function postSnapshot(Location $location, mixed $postDate): void
    {
        LocationBusinessPost::query()->create([
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->id,
            'source' => 'dataforseo',
            'provider_post_hash' => 'hash-'.uniqid(),
            'post_text' => 'A current update.',
            'post_date' => $postDate,
            'source_synced_at' => now(),
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @param  array<string, mixed>  $profileAttributes
     */
    private function plan(Tenant $tenant, Location $location, array $overrides = [], array $profileAttributes = []): GoogleProfileManagerAnalysis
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
            $overrides + [
                'playbook_version' => 'google-profile-playbook:test',
                'playbook_hash' => 'hash',
                'context_fingerprint' => $context['fingerprint'],
                'provider' => 'deepseek',
                'model' => 'deepseek-v4-pro',
                'profile_state' => GoogleProfileManager::STATE_FIX_FIRST,
                'top_action' => $this->action('missing_phone', 'Add a phone number'),
                'other_actions' => [],
                'deferred_actions' => [],
                'context_signals' => [],
                'what_is_good' => [],
                'warnings' => [],
                'facts' => $context['facts'],
                'capability_audit' => ['corrected' => 0, 'deferred_actions' => 0, 'customer_actions' => 1],
                'contract_valid' => true,
                'capability_corrected' => false,
                'analyzed_at' => now(),
            ],
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function action(string $issueCode, string $title, string $capability = GoogleProfileManager::CAPABILITY_OPEN_GOOGLE): array
    {
        return [
            'issue_code' => $issueCode,
            'title' => $title,
            'why' => 'Customers cannot see this information, so they cannot act on it.',
            'action' => 'Update this detail in Google.',
            'action_type' => 'customer_edit_in_google',
            'priority' => GoogleProfileManager::PRIORITY_FIX_FIRST,
            'fact_basis' => ['verified_profile'],
            'action_capability' => $capability,
        ];
    }
}
