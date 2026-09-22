<?php

namespace Tests\Feature;

use App\Constants\GoogleProfileHealthDismissalReason;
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
use App\Services\Greplio\ProfileManager\GoogleProfileFactsBuilder;
use App\Services\Greplio\ProfileManager\GoogleProfileHealthIssueMaterializer;
use App\Services\Greplio\ProfileManager\GoogleProfileHealthIssueWorkflowService;
use App\Services\Greplio\ProfileManager\GoogleProfileManagerIntelligenceEngine;
use App\Services\Greplio\ProfileManager\GoogleProfilePlaybookService;
use App\Services\Greplio\ProfileManager\ProfileHealthCustomerContract;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

/**
 * Step 28B.1 — persistent Profile Health issue workflow.
 *
 * No external provider calls: HTTP is faked and the plans are stored rows.
 */
class GoogleProfileHealthIssueStep28B1Test extends FeatureTest
{
    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        Http::fake();
        config()->set('services.greplio.google_profile_manager_canonical_enabled', true);
    }

    public function test_materializing_a_plan_creates_one_issue_per_action_once(): void
    {
        [$tenant, $user] = $this->actor();
        $location = $this->location($tenant, 'La Umbreluțe');

        $this->plan($tenant, $location, [
            'top_action' => $this->action('unclaimed_profile', 'Check owner access to this profile'),
            'other_actions' => [
                $this->action('missing_hours', 'Add regular opening hours'),
                $this->action('missing_phone', 'Add a phone number'),
            ],
        ], [
            'is_claimed' => false,
            'phone' => null,
            'work_hours' => null,
        ]);

        $materializer = app(GoogleProfileHealthIssueMaterializer::class);
        $first = $materializer->materializeTenant((int) $tenant->getKey());
        $second = $materializer->materializeTenant((int) $tenant->getKey());

        $this->assertSame(3, $first['created']);
        $this->assertSame(0, $second['created']);
        $this->assertSame(3, $second['updated']);
        $this->assertSame(3, GoogleProfileHealthIssue::query()->where('location_id', $location->id)->count());

        $issue = GoogleProfileHealthIssue::query()->where('location_id', $location->id)->where('issue_key', 'missing_phone')->firstOrFail();
        $this->assertSame('needs_action', $issue->status);
        $this->assertNotNull($issue->first_detected_at);
        $this->assertNotNull($issue->last_verified_at);
        $this->assertNotEmpty($issue->how_to_fix_steps);
        $this->assertStringContainsString('playbook-fix-path:', (string) $issue->how_to_fix_source);
    }

    public function test_alias_issue_codes_update_the_same_issue_instead_of_duplicating(): void
    {
        [$tenant] = $this->actor();
        $location = $this->location($tenant, 'Dental Clinic Demo Postify');

        $this->plan($tenant, $location, [
            'top_action' => $this->action('poor_description', 'Improve your business description'),
            'other_actions' => [],
        ]);
        app(GoogleProfileHealthIssueMaterializer::class)->materializeTenant((int) $tenant->getKey());

        $this->plan($tenant, $location, [
            'top_action' => $this->action('missing_description', 'Improve your business description'),
            'other_actions' => [],
        ]);
        app(GoogleProfileHealthIssueMaterializer::class)->materializeTenant((int) $tenant->getKey());

        $this->assertSame(1, GoogleProfileHealthIssue::query()->where('location_id', $location->id)->count());
        $this->assertSame('missing_description', GoogleProfileHealthIssue::query()->where('location_id', $location->id)->value('issue_key'));
    }

    public function test_a_fixed_open_issue_is_verified_resolved_from_the_current_facts(): void
    {
        [$tenant] = $this->actor();
        $location = $this->location($tenant, 'Rooftop Bars NYC');

        $this->plan($tenant, $location, [
            'top_action' => $this->action('missing_phone', 'Add a phone number'),
            'other_actions' => [$this->action('missing_logo', 'Add your logo')],
        ], [
            'phone' => null,
            'raw_payload' => ['logo' => false],
            'synced_at' => now()->subHours(2),
        ]);
        app(GoogleProfileHealthIssueMaterializer::class)->materializeTenant((int) $tenant->getKey());

        // The next verified profile actually shows the logo: the fact is fixed.
        $this->plan($tenant, $location, [
            'top_action' => $this->action('missing_phone', 'Add a phone number'),
            'other_actions' => [],
        ], [
            'phone' => null,
            'raw_payload' => ['logo' => true],
            'synced_at' => now()->subMinutes(30),
        ]);
        $result = app(GoogleProfileHealthIssueMaterializer::class)->materializeTenant((int) $tenant->getKey());

        $logo = GoogleProfileHealthIssue::query()->where('location_id', $location->id)->where('issue_key', 'missing_logo')->firstOrFail();

        $this->assertSame(1, $result['verified']);
        $this->assertSame('resolved', $logo->status);
        $this->assertSame(GoogleProfileHealthIssueStatus::RESOLUTION_VERIFIED, $logo->resolution_source);
        $this->assertNotNull($logo->verified_fixed_at);
        $this->assertTrue($logo->isVerifiedFixed());
    }

    public function test_a_user_resolved_issue_is_reopened_when_google_still_shows_the_problem(): void
    {
        [$tenant, $user] = $this->actor();
        $location = $this->location($tenant, 'La Umbreluțe');

        $this->plan($tenant, $location, ['top_action' => $this->action('missing_hours', 'Add regular opening hours')], [
            'work_hours' => null,
        ]);
        app(GoogleProfileHealthIssueMaterializer::class)->materializeTenant((int) $tenant->getKey());

        $issue = GoogleProfileHealthIssue::query()->where('location_id', $location->id)->firstOrFail();
        app(GoogleProfileHealthIssueWorkflowService::class)->resolve($issue, $user);

        $this->assertSame('resolved', $issue->refresh()->status);
        $this->assertSame($user->id, $issue->resolved_by);

        $result = app(GoogleProfileHealthIssueMaterializer::class)->materializeTenant((int) $tenant->getKey());
        $issue->refresh();

        $this->assertSame(1, $result['reopened']);
        $this->assertSame('needs_action', $issue->status);
        $this->assertSame('still_detected_in_latest_google_profile', $issue->plan_provenance['reopened_reason']);
        $this->assertNull($issue->resolved_at);
    }

    public function test_a_dismissed_issue_stays_dismissed_unless_the_condition_changes(): void
    {
        [$tenant, $user] = $this->actor();
        $location = $this->location($tenant, 'Berăria Veche');

        $this->plan($tenant, $location, ['top_action' => $this->action('missing_logo', 'Add your logo')], [
            'raw_payload' => ['logo' => false],
        ]);
        app(GoogleProfileHealthIssueMaterializer::class)->materializeTenant((int) $tenant->getKey());

        $issue = GoogleProfileHealthIssue::query()->where('location_id', $location->id)->firstOrFail();
        app(GoogleProfileHealthIssueWorkflowService::class)->dismiss($issue, $user, GoogleProfileHealthDismissalReason::BUSINESS_CHOICE, 'We use the logo elsewhere.');

        $issue->refresh();
        $this->assertSame('dismissed', $issue->status);
        $this->assertSame(GoogleProfileHealthDismissalReason::BUSINESS_CHOICE, $issue->dismissal_reason);

        app(GoogleProfileHealthIssueMaterializer::class)->materializeTenant((int) $tenant->getKey());
        $this->assertSame('dismissed', $issue->refresh()->status);

        // Removing the logo again is a materially different condition.
        $issue->update(['condition_signature' => hash('sha256', 'older-condition')]);
        app(GoogleProfileHealthIssueMaterializer::class)->materializeTenant((int) $tenant->getKey());

        $issue->refresh();
        $this->assertSame('needs_action', $issue->status);
        $this->assertSame('condition_changed_after_dismissal', $issue->plan_provenance['reopened_reason']);
    }

    public function test_reopen_restores_an_issue_to_the_queue(): void
    {
        [$tenant, $user] = $this->actor();
        $location = $this->location($tenant, 'Rooftop Bars NYC');

        $this->plan($tenant, $location, ['top_action' => $this->action('missing_phone', 'Add a phone number')], [
            'phone' => null,
        ]);
        app(GoogleProfileHealthIssueMaterializer::class)->materializeTenant((int) $tenant->getKey());

        $issue = GoogleProfileHealthIssue::query()->where('location_id', $location->id)->firstOrFail();
        $workflow = app(GoogleProfileHealthIssueWorkflowService::class);

        $workflow->dismiss($issue, $user, GoogleProfileHealthDismissalReason::NOT_APPLICABLE);
        $this->assertSame('dismissed', $issue->refresh()->status);

        $workflow->reopen($issue, $user);
        $issue->refresh();

        $this->assertSame('needs_action', $issue->status);
        $this->assertNull($issue->dismissed_at);
        $this->assertNull($issue->dismissal_reason);
        $this->assertSame('reopened_by_user', $issue->plan_provenance['reopened_reason']);
    }

    public function test_internal_conflicts_are_never_materialized_as_google_tasks(): void
    {
        [$tenant] = $this->actor();
        $location = $this->location($tenant, 'RoofTop at Exchange Place', [
            'formatted_address' => '1st St #1, Jersey City, NJ 07302, USA',
            'address_components' => [
                ['types' => ['route'], 'long_name' => '1st Street'],
                ['types' => ['locality'], 'long_name' => 'Jersey City'],
            ],
        ]);

        $this->plan($tenant, $location, [
            'top_action' => $this->action('profile_data_conflict', 'Confirm the correct business details'),
            'other_actions' => [$this->action('missing_special_hours', 'Add holiday and special hours')],
        ], ['address' => '1 Exchange Pl, Jersey City, NJ 07302']);

        $result = app(GoogleProfileHealthIssueMaterializer::class)->materializeTenant((int) $tenant->getKey());

        $this->assertSame(1, $result['skipped_conflicts']);
        $this->assertSame(1, GoogleProfileHealthIssue::query()->where('location_id', $location->id)->count());
        $this->assertSame(
            'missing_special_hours',
            GoogleProfileHealthIssue::query()->where('location_id', $location->id)->value('issue_key'),
        );
        $this->assertSame(0, GoogleProfileHealthIssue::query()->where('issue_key', 'profile_data_conflict')->count());
    }

    public function test_page_lists_issues_with_tabs_filters_search_and_no_provider_calls(): void
    {
        [$tenant, $user] = $this->actor();
        $location = $this->location($tenant, 'Rooftop Bars NYC');

        GoogleProfileHealthIssue::factory()->forLocation($location, 'missing_phone')->create([
            'title' => 'Add a phone number',
            'why_it_matters' => 'Your profile has no phone number, so customers cannot call directly from Google.',
        ]);
        GoogleProfileHealthIssue::factory()->forLocation($location, 'missing_logo')->create([
            'title' => 'Add your logo',
            'status' => GoogleProfileHealthIssueStatus::RESOLVED,
            'resolution_source' => GoogleProfileHealthIssueStatus::RESOLUTION_VERIFIED,
            'resolved_at' => now(),
            'verified_fixed_at' => now(),
        ]);
        GoogleProfileHealthIssue::factory()->forLocation($location, 'weak_photos')->create([
            'title' => 'Add more current photos',
            'status' => GoogleProfileHealthIssueStatus::DISMISSED,
            'dismissed_at' => now(),
            'dismissal_reason' => GoogleProfileHealthDismissalReason::BUSINESS_CHOICE,
        ]);

        [$otherTenant] = $this->actor();
        GoogleProfileHealthIssue::factory()->forLocation($this->location($otherTenant, 'Hidden Location'), 'missing_hours')
            ->create(['title' => 'Add regular opening hours']);

        $this->actingAs($user);
        $this->setDashboardTenant($tenant);

        /*
         * Step 35B — the page is a location manager now: one row per location,
         * one primary customer task, with the grouped secondary work and the
         * history inside the drawer.
         */
        $board = app(GoogleProfileHealth::class)->board();
        $contract = app(ProfileHealthCustomerContract::class);
        $detail = $contract->detail($location);

        $this->assertSame(1, $board['summary']['locations']);
        $this->assertSame(1, $board['summary']['need_attention']);
        $this->assertSame('Rooftop Bars NYC', $board['locations'][0]['location']);
        $this->assertSame('Contact details', $detail['primary']['label']);
        $this->assertSame('needs_you', $detail['primary']['state']);
        $this->assertSame('CUSTOMER_ACTION_REQUIRED', $detail['primary']['capability']);
        $this->assertSame(2, $detail['history']->count(), 'resolved and dismissed rows stay as history');

        Livewire::test(GoogleProfileHealth::class)
            ->assertOk()
            ->assertSee('Rooftop Bars NYC')
            ->assertSee('Needs you')
            ->assertSee('Add your phone number and website')
            ->assertSee('Fix in Google')
            ->assertSee('Details')
            ->assertDontSee('Hidden Location');
    }

    public function test_a_location_data_conflict_is_never_a_customer_task_or_warning_block(): void
    {
        [$tenant, $user] = $this->actor();
        $location = $this->location($tenant, 'RoofTop at Exchange Place', [
            'formatted_address' => '1st St #1, Jersey City, NJ 07302, USA',
            'address_components' => [
                ['types' => ['route'], 'long_name' => '1st Street'],
                ['types' => ['locality'], 'long_name' => 'Jersey City'],
            ],
        ]);

        $this->plan($tenant, $location, [
            'top_action' => $this->action('missing_special_hours', 'Add holiday and special hours'),
            'other_actions' => [],
            'warnings' => [[
                'code' => 'stored_vs_verified_address',
                'message' => 'Internal record differs.',
                'tone' => 'context',
                'class' => 'greplio_record_needs_review',
                'customer_action_safe' => false,
            ]],
        ], ['address' => '1 Exchange Pl, Jersey City, NJ 07302']);

        $materializer = app(GoogleProfileHealthIssueMaterializer::class);
        $result = $materializer->materializeTenant((int) $tenant->getKey());
        $issue = GoogleProfileHealthIssue::query()->where('location_id', $location->id)->firstOrFail();

        $this->assertSame(1, $result['created']);
        $this->assertSame(0, GoogleProfileHealthIssue::query()->where('issue_key', 'like', '%conflict%')->count());

        $this->actingAs($user);
        $this->setDashboardTenant($tenant);

        /*
         * Step 35B — an internal conflict is never a task and never a customer
         * warning block on the manager.
         */
        $contract = app(ProfileHealthCustomerContract::class);
        $detail = $contract->detail($location);

        $this->assertNull($detail['primary'], 'an internal conflict never becomes a customer task');
        $this->assertSame(
            ['Business hours'],
            array_column($detail['secondary'], 'label'),
            'only the real special-hours condition is watched, never the internal conflict',
        );
        $this->assertSame(0, GoogleProfileHealthIssue::query()->where('issue_key', 'like', '%conflict%')->count());

        Livewire::test(GoogleProfileHealth::class)
            ->assertOk()
            ->assertDontSee('Data warning')
            ->assertDontSee('Fix your Google address');
    }

    public function test_drawer_shows_steps_action_and_verification_and_never_leaks_internals(): void
    {
        [$tenant, $user] = $this->actor();
        $location = $this->location($tenant, 'La Umbreluțe');

        $issue = GoogleProfileHealthIssue::factory()->forLocation($location, 'unclaimed_profile')->create([
            'title' => 'Check owner access to this profile',
            'why_it_matters' => 'Greplio cannot safely recommend profile edits until access is confirmed.',
            'how_to_fix_summary' => 'Open the profile, check whether you manage it and claim it if you do not.',
            'how_to_fix_steps' => [
                'Open the business on Google Maps and check whether you already manage this profile.',
                'If you do not manage it yet, choose Claim this business.',
                'Complete Google verification.',
            ],
            'action_capability' => GoogleProfileManager::CAPABILITY_OPEN_GOOGLE,
            'priority' => GoogleProfileManager::PRIORITY_FIX_FIRST,
        ]);

        $this->actingAs($user);
        $this->setDashboardTenant($tenant);

        Livewire::test(GoogleProfileHealth::class)
            ->mountAction('locationDetails', ['location' => $location->id])
            ->assertMountedActionModalSee([
                'Profile summary',
                'Most important',
                'Check that you have owner access',
                'If you already manage this profile, no action is needed.',
                'How to fix',
                'Open the business on Google Maps and check whether you already manage this profile.',
                'Verification',
                'Review and update',
            ])
            ->assertMountedActionModalDontSee([
                'deepseek',
                'google-profile-manager:v2',
                'GREPLIO_CAN_DO',
                'condition_signature',
            ]);
    }

    // ── helpers ──────────────────────────────────────────────

    /**
     * @return array{0: Tenant, 1: User}
     */
    private function actor(): array
    {
        $tenant = $this->createTenant();
        $user = $this->createUser($tenant, [
            TenancyPermissionConstants::PERMISSION_VIEW_LOCATIONS,
            TenancyPermissionConstants::PERMISSION_VIEW_REVIEWS,
            TenancyPermissionConstants::PERMISSION_VIEW_ALL_LOCATIONS,
        ]);

        return [$tenant, $user];
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function location(Tenant $tenant, string $name, array $attributes = []): Location
    {
        return Location::factory()->create($attributes + [
            'tenant_id' => $tenant->id,
            'name' => $name,
            'city' => 'Iași',
            'state' => 'IS',
        ]);
    }

    /**
     * A stored, fresh Profile Manager plan for the location.
     *
     * @param  array<string, mixed>  $overrides
     * @param  array<string, mixed>  $profileAttributes
     */
    private function plan(Tenant $tenant, Location $location, array $overrides = [], array $profileAttributes = []): GoogleProfileManagerAnalysis
    {
        BusinessProfileSnapshot::factory()->create($profileAttributes + [
            'tenant_id' => $tenant->id,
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
            'description' => 'A neighbourhood place.',
            'raw_payload' => ['logo' => true],
            'synced_at' => now()->subHour(),
        ]);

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
            'fact_basis' => ['verified_profile.phone'],
            'capability' => $capability,
            'action_capability' => $capability,
            'url' => null,
            'button_label' => 'Open Google',
            'needs_customer_info' => false,
        ];
    }

    private function setDashboardTenant(Tenant $tenant): void
    {
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($tenant);
    }
}
