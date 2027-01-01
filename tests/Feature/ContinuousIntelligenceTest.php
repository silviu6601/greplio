<?php

namespace Tests\Feature;

use App\Constants\GoogleConnectionStatus;
use App\Filament\Dashboard\Pages\Location\Categories;
use App\Filament\Dashboard\Pages\Location\GrowthOpportunities;
use App\Filament\Dashboard\Pages\WeeklySummary;
use App\Jobs\RunWeeklyManagerCycle;
use App\Livewire\ServiceInventory;
use App\Models\AiBrainFeature;
use App\Models\AiExecution;
use App\Models\AiKnowledgeVersion;
use App\Models\BusinessAssessment;
use App\Models\BusinessGrowthPlan;
use App\Models\GrowthOpportunity;
use App\Models\GrowthOpportunityDecision;
use App\Models\Location;
use App\Models\ProfileSnapshot;
use App\Models\ProspectEvent;
use App\Models\ProspectReport;
use App\Models\ProspectSearch;
use App\Models\User;
use App\Models\WeeklyManagerCycle;
use App\Services\AiBrain\AiProviderResult;
use App\Services\AiBrain\AiProviderRouter;
use App\Services\ContentManager\ContentManagerService;
use App\Services\ContinuousIntelligence\CompetitorProfiles;
use App\Services\ContinuousIntelligence\ContextualAdvisor;
use App\Services\ContinuousIntelligence\ContinuousIntelligenceService;
use App\Services\ContinuousIntelligence\DataForSeoEvidenceProvider;
use App\Services\ContinuousIntelligence\EvidenceProvider;
use App\Services\ContinuousIntelligence\ObservationChanges;
use App\Services\ContinuousIntelligence\OpportunityCandidates;
use App\Services\ContinuousIntelligence\QaLocations;
use App\Services\ContinuousIntelligence\SearchDiscovery;
use App\Services\ContinuousIntelligence\SearchQuality;
use App\Services\DataForSeo\DataForSeoClient;
use App\Services\GrowthReport\GrowthReportStore;
use App\Services\GrowthReport\KeywordDiscovery;
use App\Services\LocationAccessService;
use App\Services\ProfileOptimization\GrowthActionBridge;
use App\Services\ProfileOptimization\ProfileAuthorizationService;
use App\Services\ProfileOptimization\ProfileOptimizationException;
use App\Services\WeeklyManager\WeeklyManagerService;
use Database\Seeders\AiBrainSeeder;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Exceptions\MethodNotFoundException;
use Livewire\Livewire;
use Mockery\MockInterface;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** All changes between checks here are simulated test scenarios, not observed market changes. */
class ContinuousIntelligenceTest extends FeatureTest
{
    private Location $location;

    private User $user;

    private ProspectReport $report;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('growth_reports');
        config(['services.dataforseo.spending_paused' => true]);

        $tenant = $this->createTenant();
        $this->user = $this->createUser($tenant);
        $this->giveTenantRole($tenant, $this->user, 'admin');
        $this->location = Location::factory()->create(['tenant_id' => $tenant->id, 'name' => 'Loop Plumbing']);
        $this->report = $this->report();
        $this->service()->link($this->location, $this->report);
    }

    public function test_a_check_prioritizes_evidence_backed_opportunities_and_buys_nothing(): void
    {
        $this->app->bind(EvidenceProvider::class, fn () => throw new RuntimeException('Nothing may be bought.'));
        $section = $this->check()->summary['intelligence'];
        $rows = $this->service()->opportunities($this->location);
        $titles = $rows->pluck('title');

        $this->assertTrue($section['changes']['baseline']);
        // Only competitor details never observed are still to be collected.
        $this->assertSame(['competitor_listing', 'competitor_posts'], array_column($section['plan']['items'], 'kind'));
        $this->assertSame([], $section['collected']);
        $this->assertContains('Get found for “emergency plumber”', $titles);
        $this->assertContains('Protect your position for “drain cleaning”', $titles);
        $this->assertContains('Do you offer Water heater installation?', $titles);
        $this->assertContains('Measure “sewer repair”', $titles);
        // A repair search is not demand for an installation.
        $this->assertNull($rows->firstWhere('title', 'Do you offer Water heater installation?')->keyword_cluster);
        // A nearby business of another trade is not a competitor.
        $this->assertStringContainsString('Rapid Plumbing', $rows->firstWhere('title', 'Get found for “emergency plumber”')->summary);
        $this->assertStringNotContainsString('Corner Cafe', $rows->toJson());
        $this->assertSame([(int) $this->location->tenant_id], $rows->pluck('tenant_id')->unique()->all());
    }

    public function test_competitor_intelligence_exposes_the_same_findings_the_engine_prioritizes(): void
    {
        $section = $this->check()->summary['intelligence'];
        $gaps = $section['observation']['competitor_gaps'];
        $titles = $this->service()->opportunities($this->location)->pluck('title');

        $this->assertNotEmpty($gaps);
        foreach ($gaps as $gap) {
            $this->assertContains($gap['title'], $titles);
        }
    }

    public function test_reconcile_recomputes_ranking_freshness_from_retained_observations(): void
    {
        $cycle = $this->check();
        $intel = $cycle->summary['intelligence'];
        $intel['observation']['ranking'] = [
            'emergency plumber' => $this->rankingScan('emergency plumber', '2027-01-01T10:00:00+00:00'),
            'drain cleaning' => $this->rankingScan('drain cleaning', '2026-12-31T20:00:00+00:00'),
        ];
        // Simulate a plan that was written before the later successful grid completed.
        $intel['plan']['freshness']['ranking'] = [
            'observed_at' => '2026-12-31T20:00:00+00:00',
            'oldest_observed_at' => '2026-12-31T20:00:00+00:00',
            'stale' => false,
            'due_at' => '2027-01-30T20:00:00+00:00',
            'days' => 30,
        ];
        $cycle->summary = [...$cycle->summary, 'intelligence' => $intel];
        $cycle->save();

        $result = $this->service()->reconcile($this->location);

        $this->assertSame('2027-01-01T10:00:00+00:00', data_get($result, 'freshness.ranking.observed_at'));
        $this->assertSame('2026-12-31T20:00:00+00:00', data_get($result, 'freshness.ranking.oldest_observed_at'));
        $this->assertSame(
            data_get($result, 'freshness.ranking.observed_at'),
            data_get($this->service()->latest($this->location), 'plan.freshness.ranking.observed_at'),
        );
    }

    public function test_reconcile_is_idempotent_and_preserves_owner_decisions(): void
    {
        $this->check();
        GrowthOpportunityDecision::query()->create([
            'tenant_id' => $this->location->tenant_id,
            'location_id' => $this->location->id,
            'scope_key' => 'location:'.$this->location->id,
            'business_key' => 'location:'.$this->location->id,
            'subject_type' => 'service',
            'subject_key' => 'water heater installation',
            'decision' => GrowthOpportunityDecision::NO,
            'decided_at' => now(),
        ]);
        $before = GrowthOpportunity::query()->where('location_id', $this->location->id)->whereNull('superseded_at')->get(['id', 'opportunity_key', 'lifecycle_state'])->toArray();

        $first = $this->service()->reconcile($this->location);
        $second = $this->service()->reconcile($this->location);

        $this->assertSame($first['opportunities'], $second['opportunities']);
        $this->assertSame(
            $before,
            GrowthOpportunity::query()->where('location_id', $this->location->id)->whereNull('superseded_at')->get(['id', 'opportunity_key', 'lifecycle_state'])->toArray(),
        );
        $this->assertDatabaseHas('growth_opportunity_decisions', [
            'location_id' => $this->location->id,
            'subject_type' => 'service',
            'subject_key' => 'water heater installation',
            'decision' => GrowthOpportunityDecision::NO,
        ]);
    }

    public function test_reconcile_command_reports_the_corrected_freshness(): void
    {
        $this->check();

        $this->artisan('intelligence:reconcile', ['location' => $this->location->id])
            ->expectsOutputToContain('Reconciled')
            ->assertSuccessful();
    }

    public function test_isolated_service_confirm_decline_and_not_sure_interactions_persist(): void
    {
        $this->actingAs($this->user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($this->location->tenant);
        app(LocationAccessService::class)->assign($this->user, $this->location);

        Livewire::test(ServiceInventory::class, ['locationId' => $this->location->id])
            ->call('confirm', 'Water heater repair')
            ->call('decline', 'Water heater installation')
            ->call('unsure', 'Drain replacement')
            ->assertNotified('Saved. I will ask you again later.')
            ->call('$refresh');

        $decisions = GrowthOpportunityDecision::query()
            ->where('location_id', $this->location->id)
            ->where('subject_type', 'service')
            ->get()
            ->keyBy('subject_key');
        $this->assertSame(GrowthOpportunityDecision::YES, $decisions['water heater repair']->decision);
        $this->assertSame(GrowthOpportunityDecision::NO, $decisions['water heater installation']->decision);
        $this->assertSame(GrowthOpportunityDecision::ASK_LATER, $decisions['drain replacement']->decision);
    }

    public function test_isolated_category_confirm_and_decline_interactions_persist(): void
    {
        $this->actingAs($this->user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($this->location->tenant);
        app(LocationAccessService::class)->assign($this->user, $this->location);
        $this->check();
        $confirmed = $this->row('Do you offer Water heater installation?');
        $confirmed->forceFill(['evidence' => [...$confirmed->evidence, 'source' => 'category']])->save();
        $declined = $confirmed->replicate();
        $declined->forceFill([
            'uuid' => (string) Str::uuid(),
            'opportunity_key' => 'category-decline-'.Str::uuid(),
            'offering' => 'Water heater replacement',
            'title' => 'Is Water heater replacement a category for your business?',
            'evidence' => [...$confirmed->evidence, 'source' => 'category'],
        ])->save();
        $cycle = WeeklyManagerCycle::query()->create([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => $this->location->tenant_id,
            'location_id' => $this->location->id,
            'status' => 'completed',
            'trigger' => 'manual',
            'period_key' => now()->format('o-\WW'),
            'summary' => [],
            'activity' => [],
            'started_at' => now(),
            'finished_at' => now(),
        ]);
        $this->mock(WeeklyManagerService::class, fn (MockInterface $mock) => $mock
            ->shouldReceive('run')->twice()->andReturn($cycle));

        Livewire::test(Categories::class, ['location' => $this->location->id])
            ->call('confirmCategory', $confirmed->id)
            ->call('declineCategory', $declined->id)
            ->assertNotified('Understood. I will not suggest this category again.');

        $this->assertDatabaseHas('growth_opportunity_decisions', [
            'location_id' => $this->location->id,
            'subject_type' => 'service',
            'subject_key' => 'Water heater installation',
            'decision' => GrowthOpportunityDecision::YES,
        ]);
        $this->assertDatabaseHas('growth_opportunity_decisions', [
            'location_id' => $this->location->id,
            'subject_type' => 'service',
            'subject_key' => 'Water heater replacement',
            'decision' => GrowthOpportunityDecision::NO,
        ]);
    }

    public function test_provider_observed_competitors_survive_when_no_map_scan_completed(): void
    {
        $held = [
            'rival' => [
                'place_id' => 'rival', 'name' => 'Rapid Plumbing', 'categories' => ['Plumber'],
                'services' => [], 'products' => null, 'hours' => null, 'posts' => null, 'website_info' => null,
                'category_ids' => null, 'rating' => null, 'reviews' => null, 'visibility' => [],
                'sources' => ['categories' => ['at' => null, 'source' => 'provider']],
            ],
        ];

        $result = app(CompetitorProfiles::class)->refresh(['competitors' => $held, 'ranking' => []]);

        $this->assertArrayHasKey('rival', $result);
        $this->assertSame(['Plumber'], $result['rival']['categories']);
    }

    public function test_map_businesses_are_kept_but_only_the_comparable_ones_rank_as_competitors(): void
    {
        $held = [
            'cid:123' => [
                'place_id' => null, 'name' => 'Rival Plumbers', 'cid' => 123, 'categories' => ['Plumber'],
                'services' => null, 'products' => null, 'hours' => null, 'posts' => null, 'website_info' => null,
                'category_ids' => null, 'rating' => null, 'reviews' => null, 'visibility' => [],
                'sources' => ['categories' => ['at' => null, 'source' => 'provider']],
            ],
        ];
        $observation = [
            'competitors' => $held,
            'business' => ['categories' => ['Plumber'], 'direct_categories' => ['Plumber']],
            'ranking' => ['emergency plumber' => [
                'observed_at' => '2026-12-31T00:00:00+00:00',
                'competitors' => [
                    ['place_id' => 'pid-123', 'name' => 'Rival Plumbers', 'cid' => 123, 'category' => 'Plumber', 'rating' => 4.8, 'review_count' => 120, 'top3' => 2, 'direct' => true, 'comparable' => true],
                    ['place_id' => 'cafe', 'name' => 'Corner Cafe', 'cid' => 456, 'category' => 'Cafe', 'rating' => 4.9, 'review_count' => 500, 'top3' => 9, 'direct' => false, 'comparable' => false],
                ],
            ]],
        ];

        $result = app(CompetitorProfiles::class)->refresh($observation);

        $this->assertArrayHasKey('cid:123', $result);
        $this->assertSame('pid-123', $result['cid:123']['place_id']);
        $this->assertSame('Rival Plumbers', $result['cid:123']['name']);
        $this->assertSame(4.8, $result['cid:123']['rating']);
        $this->assertTrue($result['cid:123']['comparable']);
        $this->assertArrayHasKey('cafe', $result);
        $this->assertFalse($result['cafe']['comparable']);
        // Comparable businesses come first, whatever their visibility.
        $this->assertSame('cid:123', array_key_first($result));
    }

    public function test_a_newer_listing_without_a_rating_keeps_the_last_valid_rating(): void
    {
        $held = [
            'pid-1' => [
                'place_id' => 'pid-1', 'name' => 'Rapid Plumbing', 'cid' => 1, 'categories' => ['Plumber'],
                'services' => null, 'products' => null, 'hours' => null, 'posts' => null, 'website_info' => null,
                'category_ids' => null, 'rating' => 4.7, 'reviews' => 120, 'visibility' => [],
                'sources' => ['rating' => ['at' => '2026-12-20T00:00:00+00:00', 'source' => 'maps'], 'reviews' => ['at' => '2026-12-20T00:00:00+00:00', 'source' => 'maps']],
            ],
        ];
        $observation = [
            'competitors' => $held,
            'business' => ['categories' => ['Plumber'], 'direct_categories' => ['Plumber']],
            'ranking' => ['emergency plumber' => [
                'observed_at' => '2026-12-31T00:00:00+00:00',
                'competitors' => [
                    ['place_id' => 'pid-1', 'name' => 'Rapid Plumbing', 'cid' => 1, 'category' => 'Plumber', 'rating' => null, 'review_count' => null, 'top3' => 3, 'comparable' => true],
                ],
            ]],
        ];

        $result = app(CompetitorProfiles::class)->refresh($observation);

        $this->assertSame(4.7, $result['pid-1']['rating']);
        $this->assertSame(120, $result['pid-1']['reviews']);
    }

    public function test_same_name_different_place_ids_stay_distinct_businesses(): void
    {
        $observation = [
            'competitors' => [],
            'business' => ['categories' => ['Plumber'], 'direct_categories' => ['Plumber']],
            'ranking' => ['emergency plumber' => [
                'observed_at' => '2026-12-31T00:00:00+00:00',
                'competitors' => [
                    ['place_id' => 'pid-a', 'name' => 'Same Name Plumbing', 'cid' => 11, 'category' => 'Plumber', 'rating' => 4.5, 'review_count' => 10, 'top3' => 2, 'comparable' => true],
                    ['place_id' => 'pid-b', 'name' => 'Same Name Plumbing', 'cid' => 22, 'category' => 'Plumber', 'rating' => 4.9, 'review_count' => 500, 'top3' => 1, 'comparable' => true],
                ],
            ]],
        ];

        $result = app(CompetitorProfiles::class)->refresh($observation);

        $this->assertCount(2, $result);
        $this->assertArrayHasKey('pid-a', $result);
        $this->assertArrayHasKey('pid-b', $result);
    }

    public function test_retained_evidence_is_usable_when_the_report_snapshot_never_finished(): void
    {
        $report = $this->report();
        $store = app(GrowthReportStore::class);
        $store->disk()->delete("{$report->uuid}/snapshot.json");
        $at = now()->toIso8601String();
        $store->put($report, 'evidence.json', [
            'info' => ['collected_at' => $at, 'items' => [['items' => [['category' => 'Plumber', 'services' => [], 'url' => 'https://loop.example']]]]],
            'demand' => ['collected_at' => $at, 'city' => 'Chicago', 'country' => 'United States', 'language' => 'en', 'items' => [], 'requested' => [], 'failed' => ['sewer repair']],
            'discovery' => [['keyword' => 'emergency plumber', 'confirmed' => true, 'source' => 'evidence']],
            'competitor_evidence' => [[
                'place_id' => 'rival', 'name' => 'Rapid Plumbing', 'category' => 'Plumber', 'website' => null,
                'categories' => ['Plumber'], 'services' => ['Drain cleaning'], 'rating' => 4.9, 'reviews' => 300,
            ]],
            'scans' => [],
        ]);
        $this->service()->link($this->location, $report);

        $section = $this->check()->summary['intelligence'];
        $observation = $section['observation'];

        $this->assertArrayHasKey('rival', $observation['competitors']);
        $this->assertSame(['Plumber'], $observation['competitors']['rival']['categories']);
        $this->assertContains('emergency plumber', array_column($observation['discovered'], 'keyword'));
    }

    public function test_competitor_gap_detection_is_market_and_language_agnostic(): void
    {
        $cases = [
            ['language' => 'ro', 'city' => 'Iași', 'category' => 'Dental clinic', 'service' => 'Implant dentar'],
            ['language' => 'en', 'city' => 'Austin', 'category' => 'Plumber', 'service' => 'Leak detection'],
            ['language' => 'de', 'city' => 'Berlin', 'category' => 'Restaurant', 'service' => 'Catering'],
            ['language' => 'es', 'city' => 'Madrid', 'category' => 'Hotel', 'service' => 'Room service'],
        ];

        foreach ($cases as $case) {
            $gaps = app(OpportunityCandidates::class)->gaps($this->competitorObservation($case));
            $this->assertContains('Do you offer “'.$case['service'].'”?', array_column($gaps, 'title'));
        }
    }

    public function test_running_again_does_not_duplicate_cycles_or_opportunities(): void
    {
        $first = $this->check();
        $count = GrowthOpportunity::query()->where('location_id', $this->location->id)->count();
        $second = $this->check();

        $this->assertSame($first->id, $second->id);
        $this->assertSame($count, GrowthOpportunity::query()->where('location_id', $this->location->id)->count());
    }

    public function test_the_scheduled_cycle_runs_the_check_and_compares_with_the_previous_one(): void
    {
        $this->check();
        $this->travel(7)->days();

        $scheduled = app(WeeklyManagerService::class)->run($this->location->fresh(), 'scheduled');

        $this->assertSame('scheduled', $scheduled->trigger);
        $this->assertFalse($scheduled->summary['intelligence']['changes']['baseline']);
        $this->assertSame([], $scheduled->summary['intelligence']['changes']['items']);
    }

    public function test_a_service_is_prepared_only_after_the_owner_confirms_and_approval_publishes_nothing(): void
    {
        $this->check();
        $row = $this->row('Do you offer Water heater installation?');
        $this->assertNull($this->service()->prepared($this->location, $row));

        $this->service()->answer($this->location, $this->user, $row->id, 'yes');
        $this->check();
        $row = $this->row('Add Water heater installation to your profile');

        $this->assertSame('prepared', $this->service()->status($this->location, $row)['state']);
        $this->assertStringContainsString('water heater installation in Chicago', $this->service()->prepared($this->location, $row)['text']);

        $this->service()->decide($this->location, $this->user, $row->id, true);
        $status = $this->service()->status($this->location, $row);

        $this->assertSame('approved', $status['state']);
        $this->assertNotNull($status['follow_up']);
        $this->assertSame(0, $this->location->businessActions()->count());

        // Different wording needs a new approval.
        $this->location->update(['name' => 'Loop Plumbing Co']);
        $this->assertSame('prepared', $this->service()->status($this->location, $row)['state']);
    }

    public function test_a_declined_service_is_not_asked_again(): void
    {
        $this->check();
        $this->service()->answer($this->location, $this->user, $this->row('Do you offer Water heater installation?')->id, 'no');
        $this->check();

        $this->assertStringNotContainsString('Water heater installation', $this->service()->opportunities($this->location)->toJson());
    }

    public function test_stale_evidence_is_reported_but_not_bought_while_spending_is_paused(): void
    {
        $this->app->bind(EvidenceProvider::class, fn () => throw new RuntimeException('Nothing may be bought.'));
        config(['continuous_intelligence.paid_refresh_enabled' => true]);
        $this->travel(45)->days();

        $section = $this->check()->summary['intelligence'];

        $this->assertSame('spending_paused', $section['plan']['blocked']);
        $this->assertTrue($section['plan']['freshness']['ranking']['stale']);
        $this->assertGreaterThan(0, $section['plan']['estimated_usd']);
        $this->assertSame([], $section['collected']);
    }

    public function test_a_later_check_keeps_partial_results_retries_and_reports_only_real_changes(): void
    {
        $this->check();
        config(['services.dataforseo.spending_paused' => false, 'continuous_intelligence.paid_refresh_enabled' => true]);
        $provider = new class implements EvidenceProvider
        {
            public bool $fail = true;

            public array $bought = [];

            public function collect(ProspectReport $report, array $item, array $observation): array
            {
                $label = $item['kind'].':'.($item['keyword'] ?? '');
                if ($this->fail && $label === 'ranking:drain cleaning') {
                    throw new RuntimeException('Simulated provider failure.');
                }
                $this->bought[] = $label;
                if ($item['kind'] === 'ranking') {
                    foreach ($observation['ranking'][$item['keyword']]['points'] as $i => $point) {
                        $observation['ranking'][$item['keyword']]['points'][$i]['position'] = 1;
                    }
                    $observation['ranking'][$item['keyword']]['observed_at'] = now()->toIso8601String();
                } elseif (str_starts_with($item['kind'], 'competitor_')) {
                    $field = $item['kind'] === 'competitor_posts' ? 'posts' : 'hours';
                    $observation['competitors'][$item['place_id']]['sources'][$field] = ['at' => now()->toIso8601String(), 'source' => 'provider'];
                } else {
                    $observation['profile_at'] = now()->toIso8601String();
                }

                return $observation;
            }
        };
        $this->app->instance(EvidenceProvider::class, $provider);
        $this->travel(45)->days();

        $section = $this->check()->summary['intelligence'];

        $this->assertSame('partial', $section['status']);
        $this->assertSame(['ranking: drain cleaning'], $section['failures']);
        $this->assertContains('“emergency plumber”: top three at 9 of 9 points, previously 0 of 9.', array_column($section['changes']['items'], 'text'));

        $provider->fail = false;
        $provider->bought = [];
        $retried = $this->check()->summary['intelligence'];

        // Only the item that failed is bought again.
        $this->assertSame(['ranking:drain cleaning'], $provider->bought);
        $this->assertSame('completed', $retried['status']);
    }

    public function test_a_business_that_may_not_be_operating_gets_no_growth_actions(): void
    {
        $this->store($this->report, ['result' => ['operating' => ['eligible' => false, 'note' => 'Reports suggest it may have closed.']]]);

        $this->check();

        $rows = $this->service()->opportunities($this->location);
        $this->assertSame(['Confirm the business is still operating'], $rows->pluck('title')->all());
        $this->assertSame('needs_confirmation', $this->service()->status($this->location, $rows[0])['state']);

        $this->service()->answer($this->location, $this->user, $rows[0]->id, 'yes');
        $this->check();

        $this->assertContains('Get found for “emergency plumber”', $this->service()->opportunities($this->location)->pluck('title'));
    }

    public function test_own_twin_listings_replies_and_unfound_complaints_are_never_presented(): void
    {
        $this->store($this->report, ['result' => ['priorities' => [['area' => 'reviews', 'improvement' => 'Resolve recurring problems customers describe.', 'needs' => 'owner']]],
            'report' => ['listed_name' => 'Rapid Plumbing'],
            'ai' => ['deliverables' => ['items' => [['title' => 'Reply: Thank you', 'text' => 'Thank you, emergency plumber fans.'], ['title' => 'Post: Plumber', 'text' => 'Call your plumber.']]]]]);

        $this->check();
        $rows = $this->service()->opportunities($this->location);

        $this->assertStringNotContainsString('Rapid Plumbing', $rows->toJson());
        $this->assertStringNotContainsString('recurring problems', $rows->toJson());
        $this->assertNull($this->service()->prepared($this->location, $this->row('Get found for “emergency plumber”')));
        $this->assertTrue(app(ContentManagerService::class)->topics($this->location)->isEmpty());
    }

    public function test_an_unrelated_answer_leaves_other_rows_versions_unchanged(): void
    {
        $this->check();
        $before = $this->row('Get found for “emergency plumber”')->snapshot_id;
        $this->service()->answer($this->location, $this->user, $this->row('Do you offer Water heater installation?')->id, 'no');
        $this->check();

        $this->assertSame($before, $this->row('Get found for “emergency plumber”')->snapshot_id);
    }

    public function test_paused_monitoring_does_not_run(): void
    {
        $this->service()->setPaused($this->location, $this->user, true);

        $this->assertArrayNotHasKey('intelligence', $this->check()->summary);
    }

    public function test_the_ai_manager_page_is_tenant_scoped_and_handles_an_answer(): void
    {
        $this->check();
        $row = $this->row('Do you offer Water heater installation?');
        $other = $this->createTenant();
        $intruder = $this->createUser($other);
        $this->giveTenantRole($other, $intruder, 'admin');

        try {
            $this->service()->answer($this->location, $intruder, $row->id, 'yes');
            $this->fail('Another workspace answered.');
        } catch (AuthorizationException|HttpException) {
            $this->assertDatabaseMissing('growth_opportunity_decisions', ['location_id' => $this->location->id]);
        }

        $this->actingAs($this->user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($this->location->tenant);

        Livewire::test(WeeklySummary::class, ['location' => $this->location->id])
            ->assertSee('Your AI Manager')
            ->assertSee('Your next actions')
            ->assertSee('What changed since the previous check')
            ->assertSee('Do you offer Water heater installation?')
            ->call('answer', $row->id, 'yes')
            ->assertSee('Add Water heater installation to your profile')
            // The weekly list below renders stored cycles.
            ->assertSee('Completed actions');
    }

    public function test_new_searches_are_discovered_between_report_builds_without_buying(): void
    {
        $this->check();
        $this->assertSame(['plumber'], array_column($this->check()->summary['intelligence']['observation']['discovered'], 'keyword'));
        $this->travel(7)->days();
        // Simulated: newer retained evidence names two searches the report did not show.
        $this->store($this->report, ['result' => ['assessed_at' => now()->toIso8601String()]], ['intent' => ['acquisition_keywords' => [
            ['keyword' => 'burst pipe repair', 'requires_confirmation' => false],
            ['keyword' => 'rapid plumbing coupons', 'requires_confirmation' => false],
            ['keyword' => 'drain cleaning near me', 'requires_confirmation' => false],
        ]]]);

        $section = $this->check(trigger: 'scheduled')->summary['intelligence'];

        // The primary category is a confirmed search target; a rival's name and a rewording of a
        // tracked search are not new searches.
        $this->assertSame(['plumber', 'burst pipe repair'], array_column($section['observation']['discovered'], 'keyword'));
        $this->assertContains('new_search', array_column($section['changes']['items'], 'kind'));
        $this->assertContains('Do you offer “burst pipe repair”?', $this->service()->opportunities($this->location)->pluck('title'));
    }

    public function test_google_search_terms_join_discovery_with_their_source_and_are_quality_checked(): void
    {
        config(['continuous_intelligence.ai_enabled' => false]);
        $observation = $this->observation('Plumber', 'drain cleaning', []) + [
            'search_pool' => [],
            'review_topics' => [],
            'owner' => ['offered_services' => ['Drain cleaning'], 'declined_services' => []],
            'google_terms' => ['burst pipe repair', 'gear advice by phone near me'],
        ];

        $updated = app(SearchDiscovery::class)->update($this->report, $observation);
        $keywords = array_column($updated['discovered'], 'keyword');

        $this->assertContains('burst pipe repair', $keywords);
        $this->assertSame('google_terms', $updated['discovered'][array_search('burst pipe repair', $keywords, true)]['source']);
        $this->assertNotContains('gear advice by phone near me', $keywords);
    }

    public function test_structured_google_search_terms_are_read_without_array_to_string_warnings(): void
    {
        config(['continuous_intelligence.ai_enabled' => false]);
        $observation = $this->observation('Dental clinic', 'dentist', []) + [
            'search_pool' => [],
            'review_topics' => [],
            'owner' => ['offered_services' => [], 'declined_services' => []],
            'google_terms' => [
                ['searchKeyword' => 'demo', 'value' => null, 'threshold' => 15],
                ['searchKeyword' => 'dental clinic', 'value' => null, 'threshold' => 15],
            ],
        ];

        $updated = app(SearchDiscovery::class)->update($this->report, $observation);
        $keywords = array_column($updated['discovered'], 'keyword');

        $this->assertContains('dental clinic', $keywords);
        $this->assertSame('google_terms', $updated['discovered'][array_search('dental clinic', $keywords, true)]['source']);
    }

    public function test_unchanged_business_context_does_not_pay_for_a_second_discovery_run(): void
    {
        config(['continuous_intelligence.ai_enabled' => true, 'services.prospect_intelligence.ai_enabled' => true]);
        $keywords = \Mockery::mock(KeywordDiscovery::class);
        $keywords->shouldReceive('propose')->never();
        $this->app->instance(KeywordDiscovery::class, $keywords);

        $observation = $this->observation('Plumber', 'drain cleaning', []) + [
            'search_pool' => [],
            'review_topics' => [],
            'owner' => ['offered_services' => ['Drain cleaning'], 'declined_services' => []],
            'google_terms' => [],
            'context_fingerprint' => 'fp-1',
            'discovery_fingerprint' => 'fp-1',
            'ai_discovery_at' => now()->subDays(5)->toIso8601String(),
        ];

        app(SearchDiscovery::class)->update($this->report, $observation);
    }

    public function test_advice_approval_wording_is_allowed_for_an_approval_step_without_the_word_in_the_source(): void
    {
        $items = [[
            'key' => 'add-drain-cleaning', 'title' => 'Add drain cleaning to your profile', 'priority' => 'high',
            'summary' => 'You confirmed this service. It is not yet on the Google profile.', 'why_it_matters' => 'Customers decide from what they can see.',
            'next_step' => 'Add the service to your profile.', 'type' => 'unconfirmed_service', 'owner_involvement' => 'approval',
        ]];
        $rows = [['key' => 'add-drain-cleaning', 'rank' => 1, 'note' => 'Approve the prepared description, then the service goes to your approvals.', 'principle_ids' => []]];
        $rejected = [];

        $notes = app(ContextualAdvisor::class)->validated($rows, $items, [], $rejected, []);

        $this->assertArrayHasKey('add-drain-cleaning', $notes);
        $this->assertSame([], $rejected);
    }

    public function test_competitor_changes_are_compared_field_by_field_and_marked_when_simulated(): void
    {
        config(['continuous_intelligence.qa.location_ids' => (string) $this->location->id, 'continuous_intelligence.qa.simulated' => true,
            'profile_audit.development_tier' => 'development']);
        $this->app->bind(EvidenceProvider::class, fn () => throw new RuntimeException('Nothing may be bought.'));

        $first = $this->check()->summary['intelligence'];
        $this->travel(31)->days();
        $second = $this->check(trigger: 'scheduled')->summary['intelligence'];

        $this->assertTrue($second['simulated']);
        $this->assertSame(['Sample plumber consultation', 'Sample same-day visits'], $first['observation']['competitors']['rival']['services']);
        $texts = implode("\n", array_column($second['changes']['items'], 'text'));
        $this->assertStringContainsString('Rapid Plumbing: now lists the service “Sample weekend appointments”. (simulated test data)', $texts);
        $this->assertStringContainsString('Saturday hours changed from 10:00-14:00 to 10:00-16:00.', $texts);
        $this->assertStringContainsString('published a new post.', $texts);
        $this->assertStringNotContainsString('Corner Cafe', $texts);
    }

    public function test_simulation_and_the_unconnected_schedule_exist_only_on_development(): void
    {
        Queue::fake();
        config(['continuous_intelligence.qa.location_ids' => (string) $this->location->id, 'continuous_intelligence.qa.simulated' => true]);
        $this->app['env'] = 'production';
        config(['profile_audit.development_tier' => 'production']);

        $this->assertFalse(app(QaLocations::class)->simulated($this->location->id));
        $this->artisan('greplio:dispatch-weekly-cycles --qa')->assertSuccessful();
        Queue::assertNothingPushed();

        config(['profile_audit.development_tier' => 'development']);
        $this->artisan('greplio:dispatch-weekly-cycles --qa')->assertSuccessful();
        Queue::assertPushed(RunWeeklyManagerCycle::class, 1);
    }

    public function test_the_paid_competitor_collector_reads_categories_services_hours_and_posts(): void
    {
        $this->check();
        $observation = WeeklyManagerCycle::query()->where('location_id', $this->location->id)->latest('id')->first()->summary['intelligence']['observation'];
        $this->mock(DataForSeoClient::class, function (MockInterface $client): void {
            $client->shouldReceive('businessInfoByIdentityLive')->once()->andReturn(['items' => [['items' => [[
                'category' => 'Plumber', 'additional_categories' => ['Drainage service'], 'services' => [['title' => 'Leak detection']],
                'work_time' => ['work_hours' => ['timetable' => ['monday' => [['open' => ['hour' => 8, 'minute' => 0], 'close' => ['hour' => 18, 'minute' => 30]]]]]],
                'rating' => ['value' => 4.7, 'votes_count' => 320]]]]]]);
            $client->shouldReceive('googleMyBusinessUpdatesLive')->once()->andReturn(['items' => [['items' => [['timestamp' => '2026-12-01 10:00:00 +00:00']]]]]);
        });
        $provider = app(DataForSeoEvidenceProvider::class);

        $observation = $provider->collect($this->report, ['kind' => 'competitor_listing', 'place_id' => 'rival'], $observation);
        $rival = $provider->collect($this->report, ['kind' => 'competitor_posts', 'place_id' => 'rival'], $observation)['competitors']['rival'];

        $this->assertSame(['Plumber', 'Drainage service'], $rival['categories']);
        $this->assertSame(['Leak detection'], $rival['services']);
        $this->assertSame('08:00-18:30', $rival['hours']['monday']);
        $this->assertSame('closed', $rival['hours']['sunday']);
        $this->assertSame(1, $rival['posts']['count']);
        $this->assertNull($rival['products']);
        $this->assertSame('provider', $rival['sources']['services']['source']);
    }

    public function test_approved_knowledge_reaches_the_advice_and_rolling_back_restores_it(): void
    {
        config(['continuous_intelligence.ai_enabled' => true, 'profile_audit.development_tier' => 'development', 'profile_audit.internal_benchmark.runtime_ai_enabled' => true]);
        $this->seed(AiBrainSeeder::class);
        $this->mock(KeywordDiscovery::class, fn (MockInterface $m) => $m->shouldReceive('propose')->andReturn([['keyword' => 'sump pump service', 'confirmed' => false]]));
        $seen = [];
        $this->mock(AiProviderRouter::class, function (MockInterface $router) use (&$seen): void {
            $router->shouldReceive('run')->andReturnUsing(function (string $provider, ?string $model, array $input) use (&$seen) {
                $seen[] = $input['prompt'];
                preg_match('/"key":"([^"]+)"/', $input['prompt'], $first);
                preg_match('/APPROVED-MARKER-(\w+)/', $input['prompt'], $marker);

                return new AiProviderResult('deepseek', 'deepseek-flash', 'chat', '', structured: ['advice' => [
                    ['key' => $first[1], 'rank' => 1, 'note' => 'I suggest this first, following principle '.($marker[1] ?? 'none').'.', 'principle_ids' => []],
                    ['key' => 'invented', 'rank' => 2, 'note' => 'Not a real item.', 'principle_ids' => []],
                ]], inputTokens: 10, outputTokens: 10, estimatedCost: 0.001, durationMs: 1);
            });
        });
        $feature = AiBrainFeature::query()->where('key', 'action_planning')->firstOrFail();
        $version = fn (int $number, string $marker) => AiKnowledgeVersion::query()->create(['ai_brain_feature_id' => $feature->id, 'version' => $number,
            'title' => 'Test knowledge', 'status' => 'active', 'content' => ['principles' => ["APPROVED-MARKER-{$marker}"]], 'checksum' => hash('sha256', $marker), 'activated_at' => now()]);
        $note = fn (): string => collect($this->check()->summary['intelligence']['advice']['notes'])->first()['note'];
        AiKnowledgeVersion::query()->where('ai_brain_feature_id', $feature->id)->update(['status' => 'superseded']);
        $first = $version(901, 'alpha');

        $this->assertSame('I suggest this first, following principle alpha.', $note());
        $calls = count($seen);
        $note();
        // Unchanged input keeps the stored answer.
        $this->assertCount($calls, $seen);

        $first->update(['status' => 'superseded']);
        $second = $version(902, 'beta');
        $this->assertSame('I suggest this first, following principle beta.', $note());

        $second->update(['status' => 'rolled_back']);
        $first->update(['status' => 'active']);
        $this->assertSame('I suggest this first, following principle alpha.', $note());

        $execution = AiExecution::query()->where('operation', 'weekly_action_advice')->latest('id')->first();
        $this->assertSame(901, $execution->input_summary['knowledge_versions']['action_planning']);
        $this->assertNotNull($this->service()->opportunities($this->location)->first()->evidence['advice']);
    }

    public function test_a_later_no_replaces_an_earlier_yes_in_the_next_advice_and_survives_a_new_sync(): void
    {
        config(['continuous_intelligence.ai_enabled' => true, 'profile_audit.development_tier' => 'development', 'profile_audit.internal_benchmark.runtime_ai_enabled' => true]);
        $this->seed(AiBrainSeeder::class);
        $this->mock(KeywordDiscovery::class, fn (MockInterface $m) => $m->shouldReceive('propose')->andReturn([]));
        $seen = [];
        $this->mock(AiProviderRouter::class, function (MockInterface $router) use (&$seen): void {
            $router->shouldReceive('run')->andReturnUsing(function (string $provider, ?string $model, array $input) use (&$seen) {
                $seen[] = $input['prompt'];
                preg_match('/"key":"([^"]+)"/', $input['prompt'], $first);

                return new AiProviderResult('deepseek', 'deepseek-flash', 'chat', '', structured: ['advice' => [
                    ['key' => $first[1], 'rank' => 1, 'note' => 'Start by promoting water heater installation.', 'principle_ids' => []],
                ]], inputTokens: 10, outputTokens: 10, estimatedCost: 0.001, durationMs: 1);
            });
        });
        $business = function () use (&$seen): array {
            preg_match('/Business:\s*(\{.*?\})\s*Opportunities:/s', end($seen), $match);

            return json_decode($match[1], true);
        };
        $this->check();
        $this->service()->answer($this->location, $this->user, $this->row('Do you offer Water heater installation?')->id, 'yes');
        $this->check();
        $this->assertContains('water heater installation', $business()['offered_services']);

        GrowthOpportunityDecision::query()->where('location_id', $this->location->id)->update(['decision' => GrowthOpportunityDecision::NO]);
        // A new connected reading still lists the service; the owner's later answer wins.
        $this->location->forceFill(['google_location_id' => 'g-1', 'google_connection_status' => GoogleConnectionStatus::CONNECTED->value, 'bundle_team_id' => 'team-advice'])->save();
        ProfileSnapshot::factory()->create(['location_id' => $this->location->id, 'capability_matrix' => [], 'normalized' => [
            'business_name' => 'Loop Plumbing', 'service_items' => [['freeFormServiceItem' => ['label' => ['displayName' => 'Water heater installation']]]],
        ]]);
        $section = $this->check()->summary['intelligence'];

        $this->assertSame(['water heater installation'], $business()['declined_services']);
        $this->assertArrayNotHasKey('offered_services', $business());
        // Advice that names it anyway is dropped.
        $this->assertSame('rules', $section['advice']['mode']);
    }

    public function test_open_opportunities_drop_what_the_owner_declined_or_put_off(): void
    {
        $this->check();
        $title = 'Do you offer Water heater installation?';
        $row = fn () => $this->service()->open($this->location)->firstWhere('title', $title);
        $this->assertNotNull($row());

        $this->service()->answer($this->location, $this->user, $row()->id, 'later');
        // The page runs a check after every answer.
        $this->check();
        $this->assertNull($row());

        $this->service()->answer($this->location, $this->user, $this->service()->opportunities($this->location)->firstWhere('title', $title)->id, 'no');
        $this->check();
        $this->assertNull($row());
        $this->assertNotEmpty($this->service()->open($this->location));
    }

    public function test_competitors_are_listed_most_visible_first_after_storage_reorders_them(): void
    {
        $profile = fn (string $name, int $top): array => ['name' => $name, 'reviews' => 1, 'visibility' => ['plumber' => $top]];

        $ranked = app(CompetitorProfiles::class)->ranked(['a' => $profile('Few', 1), 'b' => $profile('Most', 9)]);

        $this->assertSame(['Most', 'Few'], array_column($ranked, 'name'));
    }

    public function test_the_next_demand_measurement_includes_discovered_searches(): void
    {
        $this->mock(DataForSeoClient::class, fn (MockInterface $client) => $client->shouldReceive('keywordSearchVolumeLive')->once()
            ->withArgs(fn (array $keywords): bool => in_array('burst pipe repair', $keywords, true))
            ->andReturn(['items' => [['keyword' => 'burst pipe repair', 'search_volume' => 90, 'monthly_searches' => []]]]));
        $observation = ['city' => 'Chicago', 'demand' => [], 'history' => [], 'discovered' => [['keyword' => 'burst pipe repair', 'volume' => null]]];

        $result = app(DataForSeoEvidenceProvider::class)->collect($this->report, ['kind' => 'demand'], [...$observation, 'business' => ['place_id' => 'own'], 'country' => 'United States', 'language' => 'en']);

        $this->assertSame(90, $result['discovered'][0]['volume']);
    }

    public function test_unconfirmed_or_declined_services_are_never_claimed_in_searches_or_wording(): void
    {
        $this->store($this->report, ['ai' => ['deliverables' => ['items' => [['title' => 'Post: Plumbing', 'text' => 'Emergency plumber for water heater installation.']]]]]);
        $this->check();
        $search = $this->row('Get found for “emergency plumber”');
        $this->assertNull($this->service()->prepared($this->location, $search));
        // The wording is held, but a search never asks about a service it does not name.
        $this->assertArrayNotHasKey('ask_first', $search->evidence);
        $this->assertStringNotContainsString('First tell me', $search->recommended_improvement);

        $this->service()->answer($this->location, $this->user, $this->row('Do you offer Water heater installation?')->id, 'yes');
        $this->check();
        $this->assertNotNull($this->service()->prepared($this->location, $this->row('Get found for “emergency plumber”')));

        GrowthOpportunityDecision::query()->where('location_id', $this->location->id)->update(['decision' => GrowthOpportunityDecision::NO]);
        $this->check();
        $this->assertNull($this->service()->prepared($this->location, $this->row('Get found for “emergency plumber”')));
    }

    public function test_demand_is_not_borrowed_from_a_different_kind_of_work(): void
    {
        $this->store($this->report, ['result' => ['context' => ['website_services' => [['name' => 'Drain repairs', 'url' => null, 'quote' => null]]]]]);
        $this->check();

        $this->assertNull($this->row('Do you offer Drain repairs?')->keyword_cluster);
    }

    public function test_discovery_keeps_finding_searches_once_full(): void
    {
        $held = array_map(fn (int $i): array => ['keyword' => "old search {$i}", 'volume' => null, 'confirmed' => true, 'source' => 'ai', 'first_seen' => now()->subDays(60)->toIso8601String()], range(1, 40));
        $merged = app(SearchDiscovery::class)->merge(['city' => 'Chicago', 'demand' => [], 'discovered' => $held, 'ranking' => [], 'business' => ['categories' => []]],
            [['keyword' => 'sump pump service', 'source' => 'ai', 'confirmed' => false]]);

        $this->assertCount(40, $merged);
        $this->assertSame('sump pump service', end($merged)['keyword']);
    }

    public function test_hours_read_in_a_holiday_week_raise_nothing_and_a_category_is_not_a_service(): void
    {
        $open = ['hours' => ['friday' => '09:00-17:00'], 'sources' => [], 'visibility' => ['q' => 1], 'categories' => ['Drainage service'], 'services' => null, 'posts' => null, 'name' => 'A'];
        $observation = fn (string $at): array => ['city' => 'Chicago', 'profile_at' => $at, 'demand_at' => $at, 'observed_at' => $at, 'listed_services' => [], 'website_services' => [], 'demand' => [], 'ranking' => [], 'history' => [],
            'unavailable' => [], 'priorities' => [], 'prepared' => ['description' => [], 'posts' => []], 'own_hours' => ['monday' => [['open' => ['hour' => 9], 'close' => ['hour' => 17]]]],
            'business' => ['name' => 'B', 'categories' => ['Plumber'], 'reviews' => null, 'customers' => 'customers'], 'competitors' => [$open, [...$open, 'name' => 'C']]];
        $titles = fn (string $at): array => array_column(app(OpportunityCandidates::class)->from($observation($at)), 'title');

        $this->assertContains('Check your Friday hours', $titles('2026-10-06T10:00:00+00:00'));
        $this->assertNotContains('Check your Friday hours', $titles('2026-12-25T10:00:00+00:00'));

        $this->check();
        $row = $this->row('Do you offer Water heater installation?');
        $row->forceFill(['evidence' => [...$row->evidence, 'source' => 'category'], 'lifecycle_state' => 'confirmed'])->save();
        $this->expectException(ProfileOptimizationException::class);
        app(GrowthActionBridge::class)->prepareService($this->location->fresh(), $this->user, $row->fresh());
    }

    public function test_a_connected_business_takes_a_confirmed_service_to_the_approvals_workflow(): void
    {
        Http::preventStrayRequests();
        $this->location->forceFill(['bundle_team_id' => 'team-'.Str::uuid(), 'google_account_id' => 'account-1', 'google_location_id' => 'accounts/1/locations/2',
            'google_connection_status' => 'connected', 'google_connected_at' => now()])->save();
        app(LocationAccessService::class)->assign($this->user, $this->location);
        $assessment = BusinessAssessment::factory()->create(['tenant_id' => $this->location->tenant_id, 'location_id' => $this->location->id, 'status' => 'completed']);
        BusinessGrowthPlan::factory()->create(['business_assessment_id' => $assessment->id, 'tenant_id' => $this->location->tenant_id,
            'location_id' => $this->location->id, 'status' => 'active', 'version' => 1]);
        ProfileSnapshot::factory()->create(['tenant_id' => $this->location->tenant_id, 'location_id' => $this->location->id, 'provider' => 'bundle_social',
            'status' => 'completed', 'capability_matrix' => ['service_list_editable' => 'available'], 'expires_at' => now()->addDay(),
            'normalized' => ['business_name' => 'Loop Plumbing', 'primary_category' => ['name' => 'categories/gcid:plumber', 'displayName' => 'Plumber'],
                'address' => ['regionCode' => 'US'], 'service_items' => []]]);
        $this->actingAs($this->user);
        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        Filament::setTenant($this->location->tenant);
        $this->check();
        $title = 'Do you offer Water heater installation?';
        $page = Livewire::test(WeeklySummary::class, ['location' => $this->location->id]);

        $page->call('prepareChange', $this->row($title)->id);
        $this->assertSame(0, $this->location->businessActions()->count(), 'Nothing is prepared before the owner confirms.');

        $page->call('answer', $this->row($title)->id, 'yes');
        $row = GrowthOpportunity::query()->where('location_id', $this->location->id)->whereNull('superseded_at')->where('offering', 'Water heater installation')->firstOrFail();
        $this->assertSame('prepared', $this->service()->status($this->location->fresh(), $row)['state']);
        $page->call('prepareChange', $row->id);

        $action = $this->location->businessActions()->sole();
        $this->assertSame('awaiting_approval', $action->status);
        $this->assertSame('Prepared and awaiting approval (in your approvals)', $this->service()->status($this->location->fresh(), $row)['label']);

        app(ProfileAuthorizationService::class)->authorizeAction($action, $this->user, 'approve');
        $this->assertSame('Approved, not yet on Google', $this->service()->status($this->location->fresh(), $row)['label']);
    }

    public function test_only_a_measured_gain_is_called_resolved(): void
    {
        $changes = fn (array $now): array => app(ObservationChanges::class)->between(
            ['opportunities' => ['a' => 'Get found for “drain cleaning”', 'b' => 'Check your Friday hours'], 'observation' => ['ranking' => [], 'demand' => [], 'business' => [], 'unavailable' => []]],
            ['ranking' => [], 'demand' => [], 'business' => [], 'unavailable' => []], $now)['items'];

        $this->assertSame([], array_filter($changes([]), fn (array $i): bool => $i['kind'] === 'resolved'));
        $this->assertContains('You are now showing well for “drain cleaning”.', array_column($changes(['c' => 'Protect your position for “drain cleaning”']), 'text'));
    }

    public function test_simulated_observations_never_reach_a_genuine_check(): void
    {
        config(['continuous_intelligence.qa.location_ids' => (string) $this->location->id, 'continuous_intelligence.qa.simulated' => true,
            'profile_audit.development_tier' => 'development']);
        $this->app->bind(EvidenceProvider::class, fn () => throw new RuntimeException('Nothing may be bought.'));
        $this->check();
        $this->travel(31)->days();
        $this->assertStringContainsString('Sample', json_encode($this->check(trigger: 'scheduled')->summary['intelligence']['observation']['competitors']));

        config(['continuous_intelligence.qa.simulated' => false]);
        $this->travel(7)->days();
        $genuine = $this->check(trigger: 'scheduled')->summary['intelligence'];

        $this->assertFalse($genuine['simulated']);
        foreach ([$genuine['observation'], $genuine['changes'], $genuine['opportunities'], $this->service()->opportunities($this->location)->toArray()] as $part) {
            $this->assertStringNotContainsString('Sample ', json_encode($part));
            $this->assertStringNotContainsStringIgnoringCase('simulated', str_replace('"simulated":false', '', json_encode($part)));
        }
        $this->assertNull($genuine['observation']['competitors']['rival']['posts']);
        // Dates advanced by simulated collection go too: the evidence is the report's.
        $this->assertSame(app(GrowthReportStore::class)->json($this->report, 'snapshot.json')['result']['assessed_at'], $genuine['observation']['observed_at']);
    }

    public function test_each_kind_of_work_stays_separate_across_trades(): void
    {
        foreach ([['Transmission shop', 'transmission repair', ['alternator repair', 'radiator repair', 'engine replacement']],
            ['Auto repair shop', 'engine repair shop', ['engine replacement']],
            ['Plumber', 'water heater repair', ['water heater installation']],
            ['HVAC contractor', 'furnace replacement', ['furnace installation', 'furnace repair']],
            ['Dentist', 'dental crowns', ['dental implants']],
        ] as [$category, $search, $services]) {
            $rows = app(OpportunityCandidates::class)->from($this->observation($category, $search, $services));
            $card = collect($rows)->firstWhere('title', "Get found for \u{201C}{$search}\u{201D}");

            $this->assertSame([], $card['evidence']['ask_first'] ?? [], "{$search} asked about other work");
        }
        $same = app(OpportunityCandidates::class)->from($this->observation('Auto repair shop', 'alternator repair near me', ['alternator repair', 'radiator repair']));
        $this->assertSame(['alternator repair'], collect($same)->firstWhere('title', 'Get found for “alternator repair near me”')['evidence']['ask_first']);
    }

    public function test_unnatural_ideas_are_dropped_and_uncertain_ones_never_become_recommendations(): void
    {
        $observation = ['city' => 'Chicago', 'business' => ['categories' => ['Musical instrument store']], 'demand' => [['keyword' => 'electric guitar']], 'listed_services' => []];
        $of = fn (string $k): string => app(SearchQuality::class)->of($k, $observation);

        $this->assertSame('rejected', $of('gear advice by phone near me'));
        $this->assertSame('rejected', $of('online ordering near me'));
        $this->assertSame('uncertain', $of('buying and trade-ins near me'));
        $this->assertSame('uncertain', $of('pit-smoked meats'));
        $this->assertSame('credible', $of('guitar repair'));

        $rows = app(SearchDiscovery::class)->merge($observation + ['ranking' => []], [
            ['keyword' => 'gear advice by phone near me', 'source' => 'evidence', 'confirmed' => false],
            ['keyword' => 'buying and trade-ins near me', 'source' => 'evidence', 'confirmed' => false],
        ]);
        $this->assertSame(['buying and trade-ins near me'], array_column($rows, 'keyword'));
        $this->assertNull($rows[0]['volume']);
        $cards = app(OpportunityCandidates::class)->from([...$this->observation('Musical instrument store', 'electric guitar', []), 'discovered' => $rows]);
        $this->assertStringNotContainsString('trade-ins', json_encode($cards));
    }

    public function test_nothing_asks_for_approval_without_a_prepared_artifact(): void
    {
        $this->check();
        $this->store($this->report, ['result' => ['assessed_at' => now()->addMinute()->toIso8601String(), 'priorities' => [['area' => 'posts', 'improvement' => 'Approve a short, factual post.']]]]);
        $this->travel(2)->minutes();
        $this->check(trigger: 'scheduled');

        foreach ($this->service()->opportunities($this->location) as $row) {
            if ($this->service()->prepared($this->location, $row) === null) {
                $this->assertDoesNotMatchRegularExpression('/\bapprove\b/i', $row->title.' '.$row->recommended_improvement);
                $this->assertContains($this->service()->status($this->location, $row)['state'], ['suggested', 'watching', 'needs_confirmation', 'confirm_first']);
            }
        }
    }

    /** @param  array<int, string>  $pending */
    private function observation(string $category, string $search, array $pending): array
    {
        $point = ['position' => null, 'status' => 'observed'];

        return ['city' => 'Chicago', 'observed_at' => now()->toIso8601String(), 'demand_at' => null, 'listed_services' => [], 'history' => [], 'unavailable' => [], 'priorities' => [],
            'business' => ['name' => 'Example', 'categories' => [$category], 'reviews' => null, 'customers' => 'customers', 'operating' => ['eligible' => true]],
            'website_services' => array_map(fn (string $s): array => ['name' => $s], $pending),
            'demand' => [['keyword' => $search, 'volume' => 100, 'group' => 'customer']],
            'ranking' => [$search => ['points' => [$point], 'competitors' => []]],
            'prepared' => ['description' => [], 'posts' => [['title' => "Post: {$search}", 'text' => $search.'. We also do '.implode(', ', $pending).'.']]]];
    }

    /** @param  array{language: string, city: string, category: string, service: string}  $case */
    private function competitorObservation(array $case): array
    {
        $keyword = mb_strtolower($case['category'].' '.$case['city']);
        $rivals = [];
        foreach (['Rival One', 'Rival Two'] as $name) {
            $rivals[] = [
                'place_id' => strtolower(str_replace(' ', '-', $name)),
                'name' => $name,
                'visibility' => [$keyword => 2],
                'categories' => [$case['category']],
                'services' => [$case['service']],
                'sources' => ['services' => ['source' => 'provider']],
                'rating' => 4.5,
                'reviews' => 120,
            ];
        }

        return [
            'city' => $case['city'],
            'language' => $case['language'],
            'observed_at' => now()->toIso8601String(),
            'demand_at' => now()->toIso8601String(),
            'listed_services' => [],
            'website_services' => [],
            'history' => [],
            'unavailable' => [],
            'confirmed' => [],
            'declined' => [],
            'owner' => ['offered_services' => [], 'declined_services' => []],
            'business' => ['name' => 'Example Business', 'categories' => [$case['category']], 'reviews' => null, 'customers' => 'customers', 'operating' => ['eligible' => true]],
            'demand' => [],
            'ranking' => [$keyword => ['points' => [], 'competitors' => array_map(fn (array $r): array => ['place_id' => $r['place_id'], 'name' => $r['name'], 'top3' => 2, 'review_count' => 120], $rivals)]],
            'competitors' => array_column($rivals, null, 'place_id'),
            'prepared' => ['description' => [], 'posts' => []],
            'own_hours' => null,
            'profile_at' => null,
            'posts_observed' => false,
            'own_posts' => 0,
        ];
    }

    private function service(): ContinuousIntelligenceService
    {
        return app(ContinuousIntelligenceService::class);
    }

    private function check(string $trigger = 'manual'): WeeklyManagerCycle
    {
        return app(WeeklyManagerService::class)->run($this->location->fresh(), $trigger);
    }

    public function test_an_owner_can_use_only_their_own_report_for_the_same_business(): void
    {
        $other = Location::factory()->create(['tenant_id' => $this->location->tenant_id, 'name' => 'Loop Plumbing']);
        app(LocationAccessService::class)->assign($this->user, $other);

        // A report nobody saved to this account is never offered.
        $this->assertCount(0, $this->service()->linkable($other, $this->user));

        ProspectEvent::query()->create(['prospect_report_id' => $this->report->id, 'event' => 'report_claimed', 'metadata' => ['user_id' => $this->user->id]]);
        $this->assertSame([$this->report->id], $this->service()->linkable($other, $this->user)->pluck('id')->all());

        $unrelated = Location::factory()->create(['tenant_id' => $other->tenant_id, 'name' => 'Corner Cafe']);
        $this->assertCount(0, $this->service()->linkable($unrelated, $this->user));

        Filament::setCurrentPanel(Filament::getPanel('dashboard'));
        $this->actingAs($this->user);
        Filament::setTenant($other->tenant);
        Livewire::test(GrowthOpportunities::class, ['location' => $other->id])
            ->assertSee('Yes, this is my business')
            ->tap(fn ($page) => $this->assertThrows(fn () => $page->call('reports'), MethodNotFoundException::class))
            ->call('useReport', $this->report->id);

        $this->assertSame($this->report->id, $this->service()->sourceReport($other)?->id);
        $this->assertNotEmpty($this->service()->opportunities($other));
    }

    private function row(string $title): GrowthOpportunity
    {
        return $this->service()->opportunities($this->location)->firstWhere('title', $title);
    }

    private function report(): ProspectReport
    {
        $search = ProspectSearch::query()->create(['uuid' => (string) Str::uuid(), 'query_hash' => hash('sha256', 'q'), 'business_name' => 'Loop Plumbing',
            'location_hint' => 'Chicago', 'status' => 'completed', 'expires_at' => now()->addDay()]);
        $report = ProspectReport::query()->create(['uuid' => (string) Str::uuid(), 'prospect_search_id' => $search->id, 'listing_key' => 'one', 'place_id' => 'own',
            'business_name' => 'Loop Plumbing', 'address' => '1 Main St, Chicago, IL 60601', 'category' => 'Plumber', 'status' => 'completed',
            'public_token_hash' => hash('sha256', Str::random(64)), 'expires_at' => now()->addDays(7), 'observed_at' => now()]);
        $this->store($report);

        return $report;
    }

    /** @return array<string, mixed> */
    private function rankingScan(string $keyword, string $observedAt): array
    {
        $points = [];
        foreach (range(0, 8) as $i) {
            $points[] = ['row' => intdiv($i, 3), 'column' => $i % 3, 'lat' => 41.87 + intdiv($i, 3) / 100, 'lng' => -87.63 + ($i % 3) / 100, 'position' => 2, 'status' => 'observed', 'query' => $keyword];
        }

        return ['keyword' => $keyword, 'observed_at' => $observedAt, 'radius_meters' => 5000, 'grid' => ['rows' => 3, 'columns' => 3], 'configuration' => ['fingerprint' => md5($keyword)], 'points' => $points,
            'competitors' => [
                ['place_id' => 'rival', 'name' => 'Rapid Plumbing', 'category' => 'Plumber', 'rating' => 4.9, 'review_count' => 300, 'top3' => 8],
            ]];
    }

    private function store(ProspectReport $report, array $override = [], array $evidence = []): void
    {
        $at = now()->toIso8601String();
        $scan = function (string $keyword, ?int $position) use ($at): array {
            $points = [];
            foreach (range(0, 8) as $i) {
                $points[] = ['row' => intdiv($i, 3), 'column' => $i % 3, 'lat' => 41.87 + intdiv($i, 3) / 100, 'lng' => -87.63 + ($i % 3) / 100, 'position' => $position, 'status' => 'observed', 'query' => $keyword];
            }

            return ['keyword' => $keyword, 'observed_at' => $at, 'radius_meters' => 5000, 'grid' => ['rows' => 3, 'columns' => 3], 'configuration' => ['fingerprint' => md5($keyword)], 'points' => $points,
                'competitors' => [
                    ['place_id' => 'rival', 'name' => 'Rapid Plumbing', 'category' => 'Plumber', 'rating' => 4.9, 'review_count' => 300, 'top_three_cells' => 8],
                    ['place_id' => 'cafe', 'name' => 'Corner Cafe', 'category' => 'Cafe', 'rating' => 4.9, 'review_count' => 900, 'top_three_cells' => 9],
                ]];
        };
        $row = fn (string $keyword, int $volume, string $group = 'customer'): array => ['keyword' => $keyword, 'volume' => $volume, 'group' => $group, 'found' => 0, 'top3' => 0, 'total' => 9, 'trend' => null, 'need' => 'general'];
        app(GrowthReportStore::class)->put($report, 'snapshot.json', array_replace_recursive([
            'result' => ['assessed_at' => $at, 'operating' => ['eligible' => true, 'state' => 'not_in_question', 'note' => null], 'business' => ['vertical' => 'home_services'],
                'context' => ['website_services' => [['name' => 'Water heater installation', 'url' => 'https://example.test', 'quote' => 'We install water heaters']]], 'priorities' => []],
            'report' => ['name' => 'Loop Plumbing', 'place_id' => 'own', 'rating' => 4.8, 'reviews' => 12],
            'own_categories' => ['Plumber'], 'direct_categories' => ['Plumber'], 'demand_meta' => ['city' => 'Chicago', 'country' => 'United States', 'language' => 'en', 'collected_at' => $at],
            'demand' => [$row('emergency plumber', 5000), $row('drain cleaning', 900), $row('water heater repair', 700)],
            'unavailable' => ['sewer repair'],
            'scans' => ['emergency plumber' => $scan('emergency plumber', null), 'drain cleaning' => $scan('drain cleaning', 2)],
            'collected' => ['info' => ['collected_at' => $at]], 'ai' => [], 'terms' => ['customers' => 'customers'],
        ], $override));
        app(GrowthReportStore::class)->put($report, 'evidence.json', $evidence);
    }

    public function test_a_search_for_other_work_on_the_same_thing_is_not_the_service(): void
    {
        $same = fn (string $service, string $search): bool => (new \ReflectionMethod(OpportunityCandidates::class, 'sameWork'))
            ->invoke(app(OpportunityCandidates::class), $service, $search);

        foreach ([['Transmission replacement', 'transmission rebuild near me'], ['Transmission repair', 'transmission flush near me'],
            ['Water heater repair', 'water heater flush'], ['Windshield replacement', 'windshield tinting near me'],
            ['Gutter installation', 'gutter guards near me'], ['Light fixture installation', 'light fixture repair near me'], ['Windshield replacement', 'windshield repaired near me'], ['Window installation', 'window replacement']] as [$service, $search]) {
            $this->assertFalse($same($service, $search), "{$service} / {$search}");
        }
        foreach ([['Transmission repair', 'transmission repair near me'], ['Window repair', 'window repair and replacement'],
            ['Catering', 'bbq catering near me'], ['Brake repair', 'affordable brake repair shop']] as [$service, $search]) {
            $this->assertTrue($same($service, $search), "{$service} / {$search}");
        }
    }

    public function test_ordinary_professional_searches_are_not_rejected(): void
    {
        $observation = ['city' => 'Tucson', 'demand' => [], 'listed_services' => [], 'business' => ['categories' => ['Heating contractor', 'Air conditioning contractor']]];
        $quality = fn (string $keyword): string => app(SearchQuality::class)->of($keyword, $observation);

        foreach (['retirement advice near me', 'free legal advice near me', 'life insurance policy near me', 'information technology support near me', 'tax refund help near me', 'privacy policy lawyer near me'] as $keyword) {
            $this->assertNotSame(SearchQuality::REJECTED, $quality($keyword), $keyword);
        }
        $this->assertSame(SearchQuality::CREDIBLE, $quality('heating and air conditioning repair near me'));
        foreach (['gear advice by phone near me', 'refund policy', 'how to fix a furnace', 'florist shipping policy', 'florist refund policy near me', 'bakery allergen information', 'florist phone number'] as $keyword) {
            $this->assertSame(SearchQuality::REJECTED, $quality($keyword), $keyword);
        }
    }

    public function test_discovery_never_brings_back_a_search_for_declined_work(): void
    {
        $observation = ['city' => 'Springfield', 'business' => ['name' => 'Demo', 'categories' => ['Plumber']], 'demand' => [], 'ranking' => [],
            'listed_services' => ['Drain cleaning'], 'owner' => ['declined_services' => ['water heater installation']],
            'discovered' => [['keyword' => 'water heater installation near me', 'volume' => 90, 'confirmed' => false, 'source' => 'ai']]];

        $merged = app(SearchDiscovery::class)->merge($observation, [
            ['keyword' => 'Water Heater Installation cost', 'volume' => 40, 'source' => 'ai'],
            ['keyword' => 'drain cleaning', 'volume' => 70, 'source' => 'ai'],
        ]);

        $this->assertSame(['drain cleaning'], array_column($merged, 'keyword'));
    }
}
