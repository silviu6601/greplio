<?php

namespace Tests\Feature;

use App\Filament\Dashboard\Pages\WeeklySummary;
use App\Models\GrowthOpportunity;
use App\Models\Location;
use App\Models\ProspectReport;
use App\Models\ProspectSearch;
use App\Models\User;
use App\Models\WeeklyManagerCycle;
use App\Services\ContentManager\ContentManagerService;
use App\Services\ContinuousIntelligence\ContinuousIntelligenceService;
use App\Services\ContinuousIntelligence\EvidenceProvider;
use App\Services\GrowthReport\GrowthReportStore;
use App\Services\WeeklyManager\WeeklyManagerService;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;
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
        $this->assertSame([], $section['plan']['items']);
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

    private function service(): ContinuousIntelligenceService
    {
        return app(ContinuousIntelligenceService::class);
    }

    private function check(): WeeklyManagerCycle
    {
        return app(WeeklyManagerService::class)->run($this->location->fresh(), 'manual');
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

    private function store(ProspectReport $report, array $override = []): void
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
            'own_categories' => ['Plumber'], 'direct_categories' => ['Plumber'], 'demand_meta' => ['city' => 'Chicago', 'collected_at' => $at],
            'demand' => [$row('emergency plumber', 5000), $row('drain cleaning', 900), $row('water heater repair', 700)],
            'unavailable' => ['sewer repair'],
            'scans' => ['emergency plumber' => $scan('emergency plumber', null), 'drain cleaning' => $scan('drain cleaning', 2)],
            'collected' => ['info' => ['collected_at' => $at]], 'ai' => [], 'terms' => ['customers' => 'customers'],
        ], $override));
    }
}
