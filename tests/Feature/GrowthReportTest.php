<?php

namespace Tests\Feature;

use App\Jobs\GenerateGrowthReportJob;
use App\Models\AiActivationEvent;
use App\Models\AiBrainFeature;
use App\Models\AiBrainPrompt;
use App\Models\AiExecution;
use App\Models\ProspectReport;
use App\Models\ProspectSearch;
use App\Models\ProviderPurchase;
use App\Models\User;
use App\Services\AiBrain\AiProviderResult;
use App\Services\AiBrain\AiProviderRouter;
use App\Services\AiBrain\PromptRegistryService;
use App\Services\ContinuousIntelligence\ObservationBuilder;
use App\Services\DataForSeo\DataForSeoClient;
use App\Services\GrowthReport\GeographicScope;
use App\Services\GrowthReport\GrowthReportAssessor;
use App\Services\GrowthReport\GrowthReportBuilder;
use App\Services\GrowthReport\GrowthReportCollector;
use App\Services\GrowthReport\GrowthReportStore;
use App\Services\GrowthReport\KeywordDiscovery;
use App\Services\ProfileOptimization\ProfileOptimizationException;
use App\Services\ProfileOptimization\Score\Assessment\GrowthPriorities;
use App\Services\ProfileOptimization\Score\Assessment\ProfileAssessment;
use App\Services\ProfileOptimization\Score\Assessment\ProfileAssessmentAi;
use App\Services\ProfileOptimization\Score\Assessment\RelatedListings;
use App\Services\ProfileOptimization\Score\Assessment\ServiceExtraction;
use App\Services\ProfileOptimization\Score\Assessment\WebsiteIdentity;
use App\Services\Prospects\GeographicRankingScanService;
use App\Services\Prospects\KeywordIntelligenceService;
use App\Services\Prospects\ProspectBudgetService;
use App\Services\Prospects\ProspectReportAccessService;
use Database\Seeders\AiBrainSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use ReflectionMethod;
use RuntimeException;
use Tests\TestCase;

/** The whole pipeline on stored, invented evidence: no provider or model is called. */
class GrowthReportTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('growth_reports');
        Http::preventStrayRequests();
        ProviderPurchase::query()->delete();
        config(['growth_report.enabled' => true]);
    }

    public function test_rendering_a_report_again_and_again_buys_nothing(): void
    {
        [$report, $token] = $this->builtReport();
        Http::fake(['api.dataforseo.com/*' => Http::response([], 500)]);

        for ($i = 0; $i < 10; $i++) {
            $this->artisan('growth-report:generate', ['report' => $report->id, '--render' => true])->assertSuccessful();
            $this->get(route('prospect-reports.show', $token))->assertOk();
        }

        Http::assertNothingSent();
        $this->assertSame(0, ProviderPurchase::query()->count());
    }

    public function test_a_report_is_built_from_evidence_and_served_from_its_protected_link(): void
    {
        [$report, $token] = $this->builtReport();
        $page = $this->get(route('prospect-reports.show', $token))->assertOk();
        $html = $page->getContent();

        $this->assertStringNotContainsString('__', preg_replace('/<script.*?<\/script>/s', '', $html));
        $page->assertHeader('Referrer-Policy', 'no-referrer');
        $this->assertStringContainsString('Example Smiles', $html);
        // Growth comes before the score, and the score before the assessment.
        $this->assertLessThan(strpos($html, 'id="profile-score"'), strpos($html, 'Where you could attract more customers'));
        $this->assertLessThan(strpos($html, 'id="ps-table-title"'), strpos($html, 'id="profile-score"'));
        $this->assertSame(19, substr_count($html, 'data-category="'));
        $this->assertSame(7, substr_count($html, '<article class="benefit">'));
        $this->assertStringNotContainsString('<details class="more-benefits">', $html);
        $this->assertStringContainsString(route('prospect-reports.convert', $token), $html);
        $this->assertStringContainsString('1,500', $html);
        $this->assertStringContainsString('How Greplio helps you grow', $html);
        $this->assertStringContainsString('in a square about 1.2 miles across', $html);
        $this->assertSame(2, substr_count($html, 'action="'.route('prospect-reports.convert', $token).'"'));
        $this->assertStringContainsString('not in the first 20 at any of them', $html);
    }

    public function test_evidence_only_observation_never_claims_unmeasured_demand_is_fresh(): void
    {
        $report = new ProspectReport;
        $report->forceFill([
            'uuid' => (string) Str::uuid(),
            'place_id' => 'test-place',
            'business_name' => 'Example Smiles',
            'category' => 'Dental clinic',
            'address' => '1 Main St, Chicago, IL 60601',
            'business_snapshot' => [
                'business_name' => 'Example Smiles',
                'category' => 'Dental clinic',
                'rating' => 4.8,
                'review_count' => 120,
                'address' => '1 Main St, Chicago, IL 60601',
            ],
        ]);
        $evidence = [
            'info' => ['collected_at' => '2026-12-31T05:30:00+00:00', 'items' => [['items' => [['title' => 'Example Smiles']]]]],
            'demand' => [
                'collected_at' => '2026-12-31T15:28:16+00:00',
                'city' => 'Chicago',
                'country' => 'United States',
                'language' => 'en',
                'items' => [],
                'failed' => ['dental implants'],
                'unavailable' => ['reason' => 'provider unavailable'],
            ],
            'discovery' => [['keyword' => 'dental implants', 'confirmed' => false, 'source' => 'autocomplete']],
            'scans' => ['dental implants' => ['points' => [['status' => 'provider_failure', 'position' => null]]]],
        ];

        $observation = app(ObservationBuilder::class)->fromEvidence($report, $evidence);

        $this->assertNull($observation['demand_at']);
        $this->assertSame([], $observation['demand']);
        $this->assertContains('dental clinic', array_map(mb_strtolower(...), $observation['business']['direct_categories']));
    }

    public function test_the_offline_copy_and_the_evidence_and_technical_views(): void
    {
        [, $token] = $this->builtReport();

        $download = $this->get(route('prospect-reports.download', $token))->assertOk();
        $this->assertStringContainsString('attachment', (string) $download->headers->get('Content-Disposition'));
        $this->assertStringNotContainsString($token, $download->getContent());
        $this->assertStringContainsString(route('register'), $download->getContent());

        $this->get(route('prospect-reports.show', [$token, 'view' => 'evidence']))->assertOk()->assertSee('All searches considered');
        $this->get(route('prospect-reports.show', [$token, 'detailed' => 1]))->assertOk()->assertDontSee('id="profile-score"', false);
    }

    public function test_registration_keeps_the_report_association(): void
    {
        [$report, $token] = $this->builtReport();

        $this->post(route('prospect-reports.convert', $token))->assertRedirect(route('plan.start'));
        $this->assertSame($report->uuid, session('prospect_conversion.report_uuid'));
    }

    public function test_a_typed_entry_is_checked_only_for_an_available_report_and_within_the_daily_limit(): void
    {
        [$report, $token] = $this->builtReport();
        config(['growth_report.service_checks_per_day' => 1]);
        $url = route('prospect-reports.service-check', $token);

        // A price is decided by form, so no model is needed.
        $this->postJson($url, ['entry' => 'Cleaning for $5'])->assertOk()->assertJson(['type' => 'promotion']);
        $this->postJson($url, ['entry' => 'Cleaning for $5'])->assertStatus(429);
        app(ProspectReportAccessService::class)->revoke($report);
        $this->postJson($url, ['entry' => 'Teeth whitening'])->assertNotFound();
        $this->get(route('prospect-reports.show', $token))->assertNotFound();
        $this->assertFalse(app(GrowthReportStore::class)->has($report, 'evidence.json'));
    }

    public function test_provider_text_cannot_break_the_page_or_spell_a_placeholder(): void
    {
        [$report, $token] = $this->builtReport('Smiles __CSRF__ extra job \\d');

        $html = $this->get(route('prospect-reports.show', $token))->assertOk()->getContent();
        $this->assertStringContainsString('Smiles &#95;&#95;CSRF&#95;&#95; extra job', $html);
    }

    public function test_search_selection_keeps_one_wording_per_intent_and_reads_the_city(): void
    {
        $rows = array_map(fn (string $k): array => ['keyword' => $k], ['dentist near me', 'dentist', 'emergency dentist', 'nearest emergency dentist to me', 'dental implants']);

        $this->assertSame(['dentist near me', 'emergency dentist', 'dental implants'], GrowthReportCollector::distinctIntents($rows, 'Dental clinic', 8));
        $this->assertSame('Chicago', GrowthReportCollector::city('25 E Washington St, Ste 1921, Chicago, IL 60602'));
        $this->assertNull(GrowthReportCollector::city('Online only'));
        $this->assertSame('confirm', GrowthReportCollector::unconfirmed([['keyword' => 'oral surgery', 'group' => 'customer']], ['discovery' => [['keyword' => 'oral surgery', 'confirmed' => false]]])[0]['group']);
        $this->assertSame([['keyword' => 'teeth whitening', 'confirmed' => false]], app(KeywordDiscovery::class)->clean([['keyword' => 'Teeth Whitening!'], ['keyword' => 'teeth whitening'], ['keyword' => str_repeat('a ', 11)]]));
    }

    public function test_international_addresses_read_the_city_without_a_us_state_suffix(): void
    {
        $this->assertSame('Iași', GrowthReportCollector::city('Strada Neculau 2, 700522 Iași'));
        $this->assertSame('Iasi', GrowthReportCollector::city('Neculau nr 2, Iasi, Romania'));
        $this->assertSame('Paris', GrowthReportCollector::city('12 Rue de Rivoli, 75001 Paris, France'));
        $this->assertNull(GrowthReportCollector::state('Strada Neculau 2, 700522 Iași'));
    }

    public function test_a_report_without_map_coordinates_keeps_demand_and_labels_scans_unavailable(): void
    {
        $evidence = GrowthReportCollector::measuredOnly([
            'demand' => ['items' => [['keyword' => 'dentist', 'search_volume' => 100]]],
            'scans' => [],
            'scans_unavailable' => ['reason' => 'no_map_position'],
        ]);

        $this->assertSame([], $evidence['scans']);
        $this->assertSame('no_map_position', $evidence['scans_unavailable']['reason']);
    }

    public function test_a_map_search_that_failed_to_run_is_not_reported_as_absence(): void
    {
        $point = fn (string $status): array => ['status' => $status, 'position' => null];

        $this->assertTrue(GrowthReportCollector::measured(['points' => [...array_fill(0, 95, $point('observed')), ...array_fill(0, 5, $point('provider_failure'))]]));
        $this->assertFalse(GrowthReportCollector::measured(['points' => [...array_fill(0, 94, $point('observed')), ...array_fill(0, 6, $point('provider_failure'))]]));
        $this->assertFalse(GrowthReportCollector::measured([]));
    }

    public function test_pending_maps_are_labelled_instead_of_blocking_the_build(): void
    {
        $evidence = GrowthReportCollector::measuredOnly([
            'demand' => ['items' => []],
            'scans' => ['cabinet stomatologic Iasi' => ['points' => [['status' => 'provider_failure', 'error' => 'pending_at_provider']]]],
            'scans_unavailable' => ['reason' => 'provider_pending', 'pending' => ['cabinet stomatologic Iasi']],
        ]);

        $this->assertSame([], $evidence['scans']);
        $this->assertSame('provider_pending', $evidence['scans_unavailable']['reason']);
        $this->assertSame(['cabinet stomatologic Iasi'], $evidence['scans_unavailable']['pending']);
    }

    public function test_held_competitor_and_discovery_evidence_reaches_the_observation_without_ranking(): void
    {
        $snapshot = [
            'result' => ['context' => ['city' => 'Iasi', 'website_services' => []], 'assessed_at' => now()->toIso8601String(), 'operating' => ['eligible' => true]],
            'report' => ['name' => 'Dental Clinic Demo Postify', 'listed_name' => 'Dental Clinic Demo Postify', 'place_id' => 'ChIJfx_KMpz7ykARATwionDgu34', 'website' => 'https://dentalpostify.com', 'rating' => null, 'reviews' => null],
            'collected' => ['info' => ['items' => [['items' => []]]], 'posts' => [], 'reviews' => []],
            'web' => [],
            'scans' => [],
            'unavailable' => [],
            'own_categories' => ['Clinică de stomatologie'],
            'direct_categories' => ['Clinică de stomatologie'],
            'demand' => [],
            'demand_meta' => ['city' => 'Iasi', 'country' => 'Romania', 'language' => 'ro', 'collected_at' => null],
            'ai' => [],
        ];
        $evidence = [
            'demand' => ['items' => []],
            'discovery' => [['keyword' => 'cabinet stomatologic Iasi', 'confirmed' => false, 'source' => 'api']],
            'competitor_evidence' => [[
                'name' => 'CMI Ichim Lucian', 'place_id' => 'ChIJWynyHJD7ykARucF4Q2x8LJE', 'category' => 'Stomatolog',
                'categories' => ['Stomatolog'], 'services' => [], 'website' => 'https://facebook.com/stomatolog',
            ]],
        ];

        $observation = app(ObservationBuilder::class)->fromReport($snapshot, $evidence);

        $this->assertSame([], $observation['ranking']);
        $this->assertArrayHasKey('ChIJWynyHJD7ykARucF4Q2x8LJE', $observation['competitors']);
        $this->assertSame(['Stomatolog'], $observation['competitors']['ChIJWynyHJD7ykARucF4Q2x8LJE']['categories']);
        $this->assertSame('provider', $observation['competitors']['ChIJWynyHJD7ykARucF4Q2x8LJE']['sources']['categories']['source']);
        $this->assertSame([['keyword' => 'cabinet stomatologic Iasi', 'volume' => null, 'confirmed' => false, 'source' => 'api']], $observation['search_pool']);
    }

    public function test_a_romanian_business_without_demand_gets_a_romanian_default_search(): void
    {
        $method = new ReflectionMethod(GrowthReportCollector::class, 'localizedFallbackKeywords');
        $keywords = $method->invoke(app(GrowthReportCollector::class), ['category' => 'Dental clinic'], [], 'Iasi', 'Romania', 'ro');

        $this->assertNotContains('dental clinic near me', $keywords);
        $this->assertNotEmpty($keywords);
        $this->assertStringContainsString('Iasi', $keywords[0]);
    }

    public function test_an_expired_or_revoked_report_serves_nothing_and_keeps_no_files(): void
    {
        [$report, $token] = $this->builtReport();

        $report->forceFill(['expires_at' => now()->subMinute()])->save();
        $this->get(route('prospect-reports.show', $token))->assertNotFound();
        $this->get(route('prospect-reports.download', $token))->assertNotFound();

        $report->forceFill(['expires_at' => now()->addDay()])->save();
        app(ProspectReportAccessService::class)->revoke($report);
        $this->get(route('prospect-reports.show', $token))->assertNotFound();
        $this->get(route('prospect-reports.download', $token))->assertNotFound();
        $this->postJson(route('prospect-reports.service-check', $token), ['entry' => 'Cleaning'])->assertNotFound();
        $this->assertFalse(app(GrowthReportStore::class)->has($report));
    }

    public function test_paid_entry_checks_are_capped_across_all_reports(): void
    {
        [, $token] = $this->builtReport();
        config(['growth_report.service_checks_per_day_total' => 0]);

        $this->postJson(route('prospect-reports.service-check', $token), ['entry' => 'Cleaning for $5'])->assertStatus(429);
    }

    public function test_registration_saves_the_report_to_that_account_and_no_other(): void
    {
        Notification::fake();
        $this->seed(RolesAndPermissionsSeeder::class);
        [$report, $token] = $this->builtReport();
        $this->post(route('prospect-reports.convert', $token));

        $this->post(route('register'), ['name' => 'Test Owner', 'email' => 'owner@example.com', 'password' => 'Long-Test-Passw0rd!', 'password_confirmation' => 'Long-Test-Passw0rd!'])
            ->assertRedirect(route('prospect-connect.show'));
        $owner = User::query()->where('email', 'owner@example.com')->firstOrFail();
        $this->assertSame([$report->getKey()], app(ProspectReportAccessService::class)->claimed($owner)->all());
        $this->get(route('prospect-reports.mine', ['uuid' => $report->uuid]))->assertRedirect(route('prospect-reports.show', $token));

        $this->actingAs(User::factory()->create())->get(route('prospect-reports.mine', ['uuid' => $report->uuid]))->assertNotFound();
        $this->actingAs(User::factory()->create())->get(route('prospect-reports.mine'))->assertNotFound();
        auth()->logout();
        $this->get(route('prospect-reports.mine'))->assertRedirect();
    }

    public function test_demand_is_priced_for_the_town_in_the_business_state(): void
    {
        config(['services.dataforseo.login' => 'test', 'services.dataforseo.password' => 'test']);
        Http::fake(['*' => Http::response(['status_code' => 20000, 'tasks' => [['status_code' => 20000, 'result' => [
            ['location_code' => 1, 'location_name' => 'Portland,Maine,United States', 'location_type' => 'City'],
            ['location_code' => 2, 'location_name' => 'Portland,Oregon,United States', 'location_type' => 'City'],
        ]]]])]);

        $this->assertSame('Oregon', GrowthReportCollector::state('1 Main St, Portland, OR 97201, United States'));
        $this->assertSame(2, app(DataForSeoClient::class)->resolveAdsLocationCode('Portland', 'United States', 'Oregon'));
    }

    public function test_job_seekers_are_not_customers(): void
    {
        $this->assertTrue(GrowthReportCollector::notCustomer('dental hygienist'));
        $this->assertFalse(GrowthReportCollector::notCustomer('dental implants'));
    }

    public function test_the_offline_copy_has_no_dead_links(): void
    {
        $store = app(GrowthReportStore::class);
        $report = new ProspectReport;
        $report->uuid = '00000000-0000-0000-0000-00000000dead';
        $store->put($report, 'report.html', '<p>Found. <a href="__EVIDENCE__#services">See the service evidence</a></p><p class="technical-audit-note"><a href="__TECHNICAL__">Detailed technical report</a></p>');

        $offline = $store->page($report, 'report.html', null);
        $store->forget($report);

        $this->assertStringNotContainsString('href="#', $offline);
        $this->assertStringContainsString('<p>Found.</p>', $offline);
    }

    public function test_signing_in_to_an_existing_account_returns_to_the_report(): void
    {
        $user = User::factory()->create(['password' => bcrypt('secret-pass-123')]);
        $this->withSession(['prospect_conversion' => ['report_uuid' => 'abc']])
            ->post(route('login'), ['email' => $user->email, 'password' => 'secret-pass-123'])
            ->assertRedirect(route('prospect-connect.show'));
        $this->get(route('plan.start'))->assertRedirect(route('prospect-connect.show'));
    }

    public function test_resuming_buys_only_what_is_missing(): void
    {
        [$report] = $this->builtReport();
        $this->mock(ProspectBudgetService::class, fn ($mock) => $mock->shouldIgnoreMissing());
        $this->mock(KeywordDiscovery::class, function ($mock): void {
            $mock->shouldReceive('propose')->once()->andReturn([['keyword' => 'teeth whitening', 'confirmed' => true]]);
            $mock->shouldReceive('clean')->andReturnUsing(fn (array $rows): array => $rows);
        });
        $this->mock(DataForSeoClient::class, function ($mock): void {
            $mock->shouldReceive('keywordSearchVolumeLive')->once()->withArgs(fn (array $keywords): bool => in_array('teeth whitening', $keywords, true))
                ->andThrow(new RuntimeException('Payment Required'));
        });
        $this->mock(GeographicRankingScanService::class, fn ($mock) => $mock->shouldNotReceive('scan'));
        $store = app(GrowthReportStore::class);
        // Already measured over a dentist's area, main and wider: nothing on the map is missing.
        $held = $store->json($report, 'evidence.json');
        $held['scans']['dental implants']['radius_meters'] = 3000;
        $held['scans_wider'] = ['dental implants' => [...$held['scans']['dental implants'], 'radius_meters' => 5000]];
        $store->put($report, 'evidence.json', [...$held, 'web' => ['pages' => []]]);

        app(GrowthReportBuilder::class)->build($report, resume: true);

        $evidence = $store->json($report, 'evidence.json');
        $this->assertSame(['teeth whitening'], array_column($evidence['discovery'], 'keyword'));
        $this->assertSame(['dental implants'], array_column($evidence['demand']['items'], 'keyword'));
    }

    public function test_a_new_map_area_starts_a_new_baseline_and_keeps_the_old_one(): void
    {
        [$report] = $this->builtReport();
        $this->mock(ProspectBudgetService::class, fn ($mock) => $mock->shouldIgnoreMissing());
        $this->mock(KeywordDiscovery::class, function ($mock): void {
            $mock->shouldReceive('propose')->andReturn([]);
            $mock->shouldReceive('clean')->andReturnUsing(fn (array $rows): array => $rows);
        });
        $store = app(GrowthReportStore::class);
        $held = $store->json($report, 'evidence.json');
        $this->mock(DataForSeoClient::class, fn ($mock) => $mock->shouldIgnoreMissing()->shouldReceive('keywordSearchVolumeLive')->andThrow(new RuntimeException('Payment Required')));
        $asked = [];
        $scanner = $this->mock(GeographicRankingScanService::class);
        $scanner->shouldReceive('scan')->andReturnUsing(function (...$given) use (&$asked, $held): array {
            $meters = collect($given)->first(fn ($value): bool => is_int($value));
            $asked[] = $meters;

            return [...$held['scans']['dental implants'], 'radius_meters' => $meters];
        });
        $store->put($report, 'evidence.json', [...$held, 'web' => ['pages' => []]]);

        app(GrowthReportBuilder::class)->build($report, resume: true);

        $evidence = $store->json($report, 'evidence.json');
        $this->assertSame([3000, 5000], $asked);
        $this->assertSame(3000, $evidence['scans']['dental implants']['radius_meters']);
        $this->assertSame(1000, $evidence['baselines'][0]['scans']['dental implants']['radius_meters']);
        $this->assertSame(5000, $evidence['scans_wider']['dental implants']['radius_meters']);
    }

    public function test_a_smaller_grid_is_part_of_the_larger_one_and_includes_the_centre(): void
    {
        $grid = new ReflectionMethod(GeographicRankingScanService::class, 'rectangularGrid');
        $points = fn (int $n): array => array_map(fn (array $p): string => $p['lat'].','.$p['lng'], $grid->invoke(app(GeographicRankingScanService::class), [41.881832, -87.623177], 3000, $n, $n));

        $this->assertContains('41.881832,-87.623177', $points(3));
        $this->assertCount(9, array_intersect($points(5), $points(3)));
        $this->assertCount(16, array_diff($points(5), $points(3)));
        $this->assertCount(25, array_intersect($points(9), $points(5)));
    }

    public function test_only_a_screen_that_disagrees_with_itself_is_looked_at_more_closely(): void
    {
        $scan = fn (array $positions): array => ['points' => array_map(fn (?int $p): array => ['position' => $p, 'status' => 'observed'], $positions)];

        $this->assertFalse(GrowthReportCollector::mixed($scan(array_fill(0, 9, 1))));
        $this->assertFalse(GrowthReportCollector::mixed($scan(array_fill(0, 9, null))));
        $this->assertTrue(GrowthReportCollector::mixed($scan([1, 1, 1, 1, 9, 9, 9, 9, null])));
        $this->assertTrue(GrowthReportCollector::mixed($scan([8, 12, null, null, null, null, null, null, null])));
    }

    public function test_a_report_measured_on_nine_points_says_so_and_draws_them(): void
    {
        [$report, $token] = $this->builtReport();
        $store = app(GrowthReportStore::class);
        $evidence = $store->json($report, 'evidence.json');
        $points = [];
        foreach (range(0, 8) as $i) {
            $points[] = ['row' => intdiv($i, 3), 'column' => $i % 3, 'lat' => 41.87 + intdiv($i, 3) / 100, 'lng' => -87.63 + ($i % 3) / 100, 'position' => $i < 2 ? 2 : null, 'status' => 'observed'];
        }
        $evidence['scans']['dental implants']['points'] = $points;
        $store->put($report, 'evidence.json', $evidence);

        app(GrowthReportBuilder::class)->reassess($report);
        $html = $this->get(route('prospect-reports.show', $token))->assertOk()->getContent();

        $this->assertStringContainsString('We checked nine locations across your local area', $html);
        $this->assertStringContainsString('3×3 sample of places', $html);
        $this->assertDoesNotMatchRegularExpression('/(of 100 (places|sampled|locations)|100 places per search)/', $html);
        $this->assertStringNotContainsString('10×10', $html);
        foreach (['report.html', 'evidence.html'] as $file) {
            $page = (string) $store->disk()->get($store->path($report, $file));
            $this->assertDoesNotMatchRegularExpression('/(of 100 (places|sampled|locations)|100 places per search|across 100 sampled)/', $page, $file);
        }
    }

    public function test_a_wholly_failed_dense_grid_is_screened_again_not_bought_again_at_full_size(): void
    {
        [$report] = $this->builtReport();
        $this->mock(ProspectBudgetService::class, fn ($mock) => $mock->shouldIgnoreMissing());
        $this->mock(KeywordDiscovery::class, function ($mock): void {
            $mock->shouldReceive('propose')->andReturn([]);
            $mock->shouldReceive('clean')->andReturnUsing(fn (array $rows): array => $rows);
        });
        $this->mock(DataForSeoClient::class, fn ($mock) => $mock->shouldIgnoreMissing()->shouldReceive('keywordSearchVolumeLive')->andThrow(new RuntimeException('Payment Required')));
        $store = app(GrowthReportStore::class);
        $held = $store->json($report, 'evidence.json');
        $good = $held['scans']['dental implants'];
        $held['scans']['dental implants'] = ['radius_meters' => 3000, 'points' => array_map(fn (array $p): array => ['status' => 'provider_failure'] + $p, $good['points'])] + $good;
        $sizes = [];
        $this->mock(GeographicRankingScanService::class)->shouldReceive('scan')->andReturnUsing(function (...$given) use (&$sizes, $good): array {
            $sizes[] = $given[11];

            return ['radius_meters' => $given[5]] + $good;
        });
        $store->put($report, 'evidence.json', [...$held, 'web' => ['pages' => []]]);

        app(GrowthReportBuilder::class)->build($report, resume: true);

        $this->assertSame(3, $sizes[0]);
    }

    public function test_a_search_of_another_trade_is_neither_chosen_nor_reported(): void
    {
        $this->assertTrue(GrowthReportCollector::offTrade('gum disease treatment near me', 'Veterinarian'));
        $this->assertFalse(GrowthReportCollector::offTrade('pet dental care', 'Veterinarian'));
        $this->assertTrue(GrowthReportCollector::offTrade('ac installation', 'Auto repair shop'));
        $this->assertTrue(GrowthReportCollector::offTrade('air conditioning repair', 'Auto repair shop'));
        $this->assertFalse(GrowthReportCollector::offTrade('car ac repair near me', 'Auto repair shop'));
        $this->assertFalse(GrowthReportCollector::offTrade('ac installation', 'HVAC contractor'));
        $this->assertFalse(GrowthReportCollector::offTrade('gum disease treatment near me', 'Dentist'));
        $this->assertTrue(GrowthReportCollector::offTrade('online ordering near me', 'Barbecue restaurant'));

        $used = GrowthReportCollector::inTrade(['info' => ['items' => [['items' => [['category' => 'Auto repair shop']]]]],
            'scans' => ['ac installation' => [], 'brake repair' => []], 'demand' => ['items' => [['keyword' => 'ac installation'], ['keyword' => 'brake repair']]],
            'intent' => ['acquisition_keywords' => [['keyword' => 'ac installation']]]]);
        $this->assertSame(['brake repair'], array_keys($used['scans']));
        $this->assertSame([['keyword' => 'brake repair']], $used['demand']['items']);
        $this->assertSame([], $used['intent']['acquisition_keywords']);
    }

    public function test_a_handyman_listing_does_not_claim_a_licensed_trade(): void
    {
        $rows = GrowthReportCollector::unconfirmed([['keyword' => 'plumber', 'group' => 'customer'], ['keyword' => 'tv mounting', 'group' => 'customer']],
            ['info' => ['items' => [['items' => [['category' => 'Handyman']]]]], 'demand' => ['city' => 'New York']]);
        $this->assertSame(['confirm', 'customer'], array_column($rows, 'group'));
    }

    public function test_a_listing_at_the_same_address_stays_an_address_match_when_it_shares_the_website(): void
    {
        $split = (new RelatedListings)->split(['name' => 'Island Veterinary Clinic: Allison DVM', 'address' => '416 Mercer Blvd, Savannah', 'website' => 'https://ivc.test'],
            [['name' => 'Island Veterinary Clinic', 'address' => '416 Mercer Blvd, Savannah', 'website' => 'https://ivc.test']]);
        $this->assertSame('address', $split['related'][0]['shares']);
        $this->assertTrue($split['related'][0]['same_website']);
    }

    public function test_queued_provider_work_puts_the_job_back_instead_of_publishing_without_it(): void
    {
        [$report] = $this->builtReport();
        $this->mock(GrowthReportBuilder::class, fn ($mock) => $mock->shouldReceive('build')->andThrow(new ProfileOptimizationException('provider_pending', 'Still queued.')));
        config(['growth_report.enabled' => true]);

        $job = (new GenerateGrowthReportJob($report->getKey()))->withFakeQueueInteractions();
        $job->handle(app(GrowthReportBuilder::class), app(GrowthReportStore::class));

        $job->assertReleased(300);
        $this->assertTrue(GrowthReportCollector::pending(['points' => [['error' => 'pending_at_provider']]]));
    }

    public function test_the_map_area_follows_what_the_business_is(): void
    {
        $this->assertSame(3000, GeographicScope::for('Dental clinic')['radius']);
        $this->assertSame(5000, GeographicScope::for('Orthodontist')['radius']);
        $this->assertSame(1500, GeographicScope::for('Cafe', ['Bakery'], 'City Bakery')['radius']);
        $this->assertSame(1000, GeographicScope::for('Cafe', ['Bakery'], 'Corner Cup')['radius']);
        $this->assertSame(5000, GeographicScope::for('Musical instrument store')['radius']);
        $this->assertSame(5000, GeographicScope::forSearch(GeographicScope::for('Barbecue restaurant'), 'barbecue catering')['radius']);
        $this->assertSame(3000, GeographicScope::for('Hotel', ['Spa'], 'The Godfrey Hotel')['radius']);
    }

    public function test_a_saved_report_outlives_its_public_link_for_its_owner_only(): void
    {
        [$report, $token] = $this->builtReport();
        $report->forceFill(['retention_expires_at' => now()->addDays(30)])->save();
        $owner = User::factory()->create();
        app(ProspectReportAccessService::class)->claim($owner, $report->uuid);
        $this->travel(10)->days();

        app(ProspectReportAccessService::class)->purgeExpired();

        $this->assertTrue(app(GrowthReportStore::class)->has($report));
        $this->get(route('prospect-reports.show', $token))->assertNotFound();
        $this->actingAs(User::factory()->create())->get(route('prospect-reports.show', $token))->assertNotFound();
        $this->actingAs($owner)->get(route('prospect-reports.show', $token))->assertOk();

        $this->travel(25)->days();
        app(ProspectReportAccessService::class)->purgeExpired();

        $this->assertFalse(app(GrowthReportStore::class)->has($report));
    }

    public function test_a_report_revoked_while_being_built_keeps_no_files(): void
    {
        [$report] = $this->builtReport();
        $report->forceFill(['revoked_at' => now()])->save();

        app(GrowthReportBuilder::class)->reassess($report);

        $this->assertFalse(app(GrowthReportStore::class)->has($report));
        $this->assertFalse(app(GrowthReportStore::class)->has($report, 'evidence.json'));
    }

    public function test_a_category_the_name_adds_and_the_listing_has_is_not_marked_down(): void
    {
        $this->assertTrue(GrowthReportAssessor::namedCategoryListed('City Bakery', 'Cafe', ['Bakery', 'Coffee shop']));
        $this->assertFalse(GrowthReportAssessor::namedCategoryListed('Downtown Dental', 'Dental clinic', ['Dentist']));
        $this->assertFalse(GrowthReportAssessor::namedCategoryListed('City Bakery', 'Cafe', ['Coffee shop']));
    }

    public function test_an_approved_prompt_version_is_the_one_that_runs(): void
    {
        $this->seed(AiBrainSeeder::class);
        $this->mock(AiProviderRouter::class, fn ($mock) => $mock->shouldReceive('run')->andReturn(new AiProviderResult(provider: 'deepseek', model: 'deepseek-flash', protocol: 'responses',
            content: '{}', structured: ['searches' => []], inputTokens: 10, outputTokens: 10, durationMs: 1, estimatedCost: 0.000001)));
        $feature = AiBrainFeature::query()->where('key', 'profile_optimisation')->firstOrFail();
        app(KeywordDiscovery::class)->propose(['category' => 'Dentist'], 'first');
        $approved = $feature->prompts()->where('key', KeywordDiscovery::KEY)->sole();
        $approved->forceFill(['status' => 'active', 'is_active' => true])->save();
        app(PromptRegistryService::class)->createDraft($feature, KeywordDiscovery::KEY, ['title' => 'later draft', 'system_template' => 'other', 'user_template' => '{{evidence}}', 'variables' => ['evidence']]);

        app(KeywordDiscovery::class)->propose(['category' => 'Dentist'], 'second');

        $this->assertSame($approved->getKey(), AiExecution::query()->where('operation', KeywordDiscovery::KEY)->latest('id')->value('ai_brain_prompt_id'));
    }

    public function test_report_prompts_are_activated_and_rolled_back_by_an_admin_with_an_audit_trail(): void
    {
        $this->seed(AiBrainSeeder::class);
        $feature = AiBrainFeature::query()->where('key', 'profile_optimisation')->firstOrFail();
        $registry = app(PromptRegistryService::class);
        $draft = fn (): AiBrainPrompt => $registry->createDraft($feature, KeywordDiscovery::KEY, ['system_template' => 'x', 'user_template' => '{{evidence}}', 'variables' => ['evidence']]);
        [$first, $second] = [$draft(), $draft()];
        $admin = User::factory()->create(['is_admin' => true]);
        $run = fn (string $action, int $id, User $actor) => $this->artisan('ai:report-prompts', ['action' => $action, 'ids' => [$id], '--actor' => $actor->getKey(), '--notes' => 'test']);

        $run('activate', $first->getKey(), User::factory()->create(['is_admin' => false]))->assertFailed();
        $run('activate', $feature->prompts()->where('key', '!=', KeywordDiscovery::KEY)->firstOrFail()->getKey(), $admin)->assertFailed();
        $run('activate', $first->getKey(), $admin)->assertSuccessful();
        $run('activate', $second->getKey(), $admin)->assertSuccessful();
        $this->assertSame($second->getKey(), $registry->activeFor($feature, KeywordDiscovery::KEY)->getKey());
        $this->assertSame('superseded', $first->fresh()->status);

        $run('rollback', $second->getKey(), $admin)->assertSuccessful();

        $this->assertSame($first->getKey(), $registry->activeFor($feature, KeywordDiscovery::KEY)->getKey());
        $this->assertSame('draft', $second->fresh()->status);
        $this->assertSame(3, AiActivationEvent::query()->where('actor_id', $admin->getKey())->count());
    }

    public function test_a_guarded_task_gets_a_new_draft_and_the_website_task_needs_website_text(): void
    {
        $this->seed(AiBrainSeeder::class);
        $this->mock(AiProviderRouter::class, fn ($mock) => $mock->shouldReceive('run')->once()->andReturn(new AiProviderResult(provider: 'deepseek', model: 'deepseek-flash', protocol: 'responses',
            content: '{}', structured: ['findings' => [], 'items' => []], inputTokens: 10, outputTokens: 10, durationMs: 1, estimatedCost: 0.000001)));
        $feature = AiBrainFeature::query()->where('key', 'profile_optimisation')->firstOrFail();
        $key = 'profile_assessment_hours_v'.config('profile_assessment_ai.version');
        app(PromptRegistryService::class)->createDraft($feature, $key, ['system_template' => 'earlier', 'user_template' => '{{task}}', 'variables' => ['task']]);
        $ai = app(ProfileAssessmentAi::class);

        $hours = $ai->run('hours', ['listing.name' => 'A', 'listing.hours' => '{}']);
        $website = $ai->run('website', ['listing.name' => 'A']);

        $this->assertSame(2, $hours['prompt_version']);
        $this->assertStringContainsString(config('profile_assessment_ai.tasks.hours.guard'), $feature->prompts()->where('key', $key)->latest('version')->first()->system_template);
        $this->assertSame('not_run', $website['status']);
    }

    public function test_shown_contact_details_are_not_reported_missing_and_no_headline_is_drafted(): void
    {
        $ai = app(ProfileAssessmentAi::class);
        $result = $ai->validate(['findings' => [['check_id' => 'website.enquiry_path', 'state' => 'PARTIAL', 'confidence' => 'high', 'evidence_refs' => ['website.p1'],
            'explanation' => 'The page text does not show a phone number or contact form.']]], ['website.p1' => 'Phone: 312-555-0100'], ['website.enquiry_path']);

        $this->assertSame('UNKNOWN', $result['findings']['website.enquiry_path']['state']);
        $this->assertSame('not_run', $ai->run('headline', ['listing.name' => 'A'])['status']);
    }

    public function test_brand_names_keep_their_initials_and_generic_searches_stay_generic(): void
    {
        $brand = new ReflectionMethod(KeywordIntelligenceService::class, 'isOwnBrand');
        $service = app(KeywordIntelligenceService::class);

        $this->assertFalse($brand->invoke($service, 'plumbing emergency', 'S & D Plumbing'));
        $this->assertFalse($brand->invoke($service, 'plumbing pipe repair', 'S & D Plumbing'));
        $this->assertTrue($brand->invoke($service, 's&d plumbing giddings', 'S & D Plumbing'));
        $this->assertTrue($brand->invoke($service, 'jerrys auto repair', "Jerry's Auto Repair"));
    }

    public function test_wordings_of_one_search_are_judged_alike_and_discovered_searches_are_not_dropped(): void
    {
        $evidence = [
            'discovery' => [['keyword' => 'wedding flowers', 'confirmed' => false], ['keyword' => 'bouquet', 'confirmed' => true]],
            'info' => ['items' => [['items' => [['category' => 'Florist', 'additional_categories' => ['Teeth whitening service']]]]]],
        ];
        $row = fn (string $keyword, string $group): array => ['keyword' => $keyword, 'group' => $group, 'need' => 'general'];
        $groups = array_column(GrowthReportCollector::unconfirmed([
            $row('wedding flowers', 'excluded'), $row('bouquet', 'excluded'), $row('teeth whitening', 'confirm'),
            $row('flower shop near me', 'customer'), $row('flower shops', 'excluded'), $row('orthodontist', 'customer'), $row('guitar tuner', 'excluded'),
        ], $evidence), 'group', 'keyword');

        $this->assertSame('confirm', $groups['wedding flowers']);
        $this->assertSame('confirm', $groups['bouquet']);
        $this->assertSame('customer', $groups['teeth whitening']);
        // A specialist title the listing does not carry waits for the owner.
        $this->assertSame('confirm', $groups['orthodontist']);
        $this->assertSame('excluded', $groups['guitar tuner']);
    }

    public function test_work_the_business_names_itself_after_is_measured_before_other_wordings(): void
    {
        $rows = array_map(fn (string $k): array => ['keyword' => $k], [
            'auto repair near me', 'car repair near me', 'auto repair shop in tucson az', 'brake replacement near me', 'car ac repair near me', 'transmission repair near me',
        ]);

        $this->assertSame(
            ['auto repair near me', 'transmission repair near me', 'brake replacement near me'],
            GrowthReportCollector::distinctIntents($rows, 'Auto repair shop', 3, 'Tucson', "Jerry's Transmission & Auto Repair"),
        );
    }

    public function test_the_friendly_name_is_used_only_when_the_website_uses_it(): void
    {
        $names = new WebsiteIdentity;
        $listed = 'Handyman Service & Painter | Vlad Can Fix Anything';

        $this->assertSame('Vlad Can Fix Anything', $names->friendlyName($listed, [['title' => 'Home - Vlad Can Fix Anything']]));
        $this->assertSame($listed, $names->friendlyName($listed, []));
    }

    public function test_a_reused_report_keeps_the_growth_page_and_a_missing_one_is_built(): void
    {
        [$report] = $this->builtReport();
        Queue::fake();
        $copy = $report->replicate()->forceFill(['uuid' => (string) Str::uuid(), 'listing_key' => 'copy', 'public_token_hash' => hash('sha256', Str::random(64))]);
        $copy->save();

        GenerateGrowthReportJob::ensure($copy, $report);
        Queue::assertNothingPushed();
        $this->assertTrue(app(GrowthReportStore::class)->has($copy));

        app(GrowthReportStore::class)->forget($copy);
        GenerateGrowthReportJob::ensure($copy);
        Queue::assertPushed(GenerateGrowthReportJob::class, 1);
        $this->assertSame('preparing', app(GrowthReportStore::class)->state($copy));
    }

    public function test_a_second_visitor_waits_for_the_build_in_progress(): void
    {
        [$report] = $this->builtReport();
        Queue::fake();
        $store = app(GrowthReportStore::class);
        $copy = $report->replicate()->forceFill(['uuid' => (string) Str::uuid(), 'listing_key' => 'copy', 'public_token_hash' => hash('sha256', Str::random(64))]);
        $copy->save();
        $store->forget($report);
        $store->mark($report, 'preparing');

        GenerateGrowthReportJob::ensure($copy, $report);

        Queue::assertNothingPushed();
        $third = $report->replicate()->forceFill(['uuid' => (string) Str::uuid(), 'listing_key' => 'third', 'public_token_hash' => hash('sha256', Str::random(64))]);
        $third->save();
        GenerateGrowthReportJob::ensure($third, $copy);
        Queue::assertNothingPushed();
        $this->assertSame([$copy->getKey(), $third->getKey()], $store->json($report, 'waiting.json'));
        (new GenerateGrowthReportJob($report->getKey()))->failed(new RuntimeException('x'));
        $this->assertSame('failed', $store->state($copy));
        $this->assertSame('failed', $store->state($third));
    }

    public function test_waiting_visitors_receive_the_finished_report(): void
    {
        [$report] = $this->builtReport();
        Queue::fake();
        $store = app(GrowthReportStore::class);
        $copy = $report->replicate()->forceFill(['uuid' => (string) Str::uuid(), 'listing_key' => 'copy', 'public_token_hash' => hash('sha256', Str::random(64))]);
        $copy->save();
        $store->mark($copy, 'preparing');
        $store->put($report, 'waiting.json', [$copy->getKey()]);

        (new GenerateGrowthReportJob($report->getKey()))->handle($this->mock(GrowthReportBuilder::class, fn ($mock) => $mock->shouldReceive('build')->once()), $store);

        $this->assertTrue($store->has($copy));
        $this->assertNull($store->state($copy));
    }

    public function test_a_waiting_visitor_gets_their_own_build_when_the_first_is_revoked(): void
    {
        [$report] = $this->builtReport();
        Queue::fake();
        $store = app(GrowthReportStore::class);
        $copy = $report->replicate()->forceFill(['uuid' => (string) Str::uuid(), 'listing_key' => 'copy', 'public_token_hash' => hash('sha256', Str::random(64))]);
        $copy->save();
        $store->put($report, 'waiting.json', [$copy->getKey()]);
        $store->forget($report);

        (new GenerateGrowthReportJob($report->getKey()))->handle($this->mock(GrowthReportBuilder::class, fn ($mock) => $mock->shouldReceive('build')->once()), $store);

        Queue::assertPushed(GenerateGrowthReportJob::class, 1);
        $this->assertSame('preparing', $store->state($copy));
    }

    public function test_a_failed_build_is_explained_and_the_earlier_findings_stay_available(): void
    {
        [$report, $token] = $this->builtReport();
        app(GrowthReportStore::class)->forget($report);

        (new GenerateGrowthReportJob($report->getKey()))->failed(new RuntimeException('provider unavailable'));

        $this->get(route('prospect-reports.show', $token))->assertOk()
            ->assertSee('I could not finish your Business Growth Report')
            ->assertDontSee('provider unavailable');
        $this->assertGreaterThan(1, (new GenerateGrowthReportJob($report->getKey()))->tries);
    }

    public function test_held_evidence_is_reassessed_without_buying_anything(): void
    {
        [$report] = $this->builtReport();
        $store = app(GrowthReportStore::class);
        $before = $store->json($report, 'evidence.json');

        app(GrowthReportBuilder::class)->reassess($report);

        Http::assertNothingSent();
        $this->assertSame($before['demand'], $store->json($report, 'evidence.json')['demand']);
        $this->assertTrue($store->has($report));
    }

    public function test_an_animal_practice_is_not_read_as_a_dental_one(): void
    {
        $pages = [['url' => 'https://vet.test', 'text' => 'Wellness exams, vaccinations and dental care for dogs and cats. We treat gum disease.']];
        $vertical = app(ProfileAssessment::class)->vertical('Veterinarian');

        $this->assertSame('veterinary', $vertical);
        $this->assertSame('veterinary', app(ProfileAssessment::class)->vertical('Animal hospital'));
        $this->assertSame('dental_health', app(ProfileAssessment::class)->vertical('Dental clinic'));
        $this->assertSame(['Wellness exams', 'Vaccinations', 'Pet dental care'], array_column(app(ServiceExtraction::class)->fromWebsite($pages, $vertical), 'name'));
        $this->assertSame('pet owners', (new GrowthPriorities)->terms($vertical)['customers']);
    }

    public function test_the_business_core_search_opens_the_report_and_neighbouring_sentences_name_it(): void
    {
        $page = $this->rebuiltAs('Handyman', 'A local handyman.', ['handyman' => 9900, 'property maintenance' => 480, 'tv mounting' => 320]);
        $opening = Str::between($page, 'id="opportunity-snapshot"', '</ul>');

        $this->assertStringContainsString('<h3>Handyman</h3>', $opening);
        $this->assertLessThan(strpos($opening, 'Property maintenance'), strpos($opening, '<h3>Handyman</h3>'));
        $this->assertStringContainsString('People search “handyman” about 9,900 times a month', $page);
        $this->assertStringContainsString('For “handyman”, your listing was in the first three at 0 of 100', $page);
    }

    public function test_a_hotel_spa_named_by_the_profile_is_not_called_unmentioned(): void
    {
        $page = $this->rebuiltAs('Hotel', 'A refined hotel featuring a spa.', ['hotel with spa' => 390, 'hotel rooms' => 320]);

        $this->assertStringContainsString('Your profile mentions “spa”', $page);
        $this->assertStringNotContainsString('no mention of “hotel with spa”', $page);
        $this->assertStringContainsString('value="Spa"', $page);
    }

    public function test_a_missing_google_product_list_is_never_reported_as_no_products(): void
    {
        $page = $this->rebuiltAs('Florist', 'A local florist.', ['flower delivery' => 900]);

        $this->assertStringContainsString('Google’s product list is not available from public data', $page);
        $this->assertStringContainsString('Your business category suggests bouquets, flower arrangements', $page);
        $this->assertStringNotContainsString('0 distinct products', $page);
    }

    /**
     * @param  array<string, int>  $demand  monthly searches by keyword, each measured and not found
     */
    private function rebuiltAs(string $category, string $description, array $demand): string
    {
        [$report] = $this->builtReport('Example Business');
        $store = app(GrowthReportStore::class);
        $evidence = $store->json($report, 'evidence.json');
        $scan = $evidence['scans']['dental implants'];
        $evidence['info']['items'][0]['items'][0] = ['category' => $category, 'description' => $description] + $evidence['info']['items'][0]['items'][0];
        $evidence['scans'] = array_map(fn (): array => $scan, $demand);
        $evidence['demand']['items'] = array_map(fn (string $keyword, int $volume): array => ['keyword' => $keyword, 'search_volume' => $volume, 'monthly_searches' => []], array_keys($demand), $demand);
        $evidence['intent'] = ['acquisition_keywords' => array_map(fn (string $keyword): array => ['keyword' => $keyword], array_keys($demand))];
        $store->put($report, 'evidence.json', $evidence);
        $report->update(['category' => $category, 'business_snapshot' => ['category' => $category] + $report->business_snapshot]);
        app(GrowthReportBuilder::class)->reassess($report);

        return html_entity_decode((string) $store->get($report, 'report.html'), ENT_QUOTES);
    }

    /** @return array{0: ProspectReport, 1: string} */
    private function builtReport(string $name = 'Example Smiles'): array
    {
        $search = ProspectSearch::query()->create(['uuid' => (string) Str::uuid(), 'anonymous_session_hash' => hash('sha256', 'x'), 'query' => 'Example Smiles',
            'query_hash' => hash('sha256', 'Example Smiles'), 'status' => 'completed', 'expires_at' => now()->addDay()]);
        $report = ProspectReport::query()->create([
            'uuid' => (string) Str::uuid(), 'prospect_search_id' => $search->getKey(), 'listing_key' => 'one', 'place_id' => 'test-place', 'business_name' => $name,
            'address' => '1 Main St, Chicago, IL 60601', 'category' => 'Dental clinic', 'status' => 'completed', 'public_token_hash' => hash('sha256', Str::random(64)),
            'expires_at' => now()->addDays(7), 'observed_at' => now(),
            'business_snapshot' => ['business_name' => $name, 'address' => '1 Main St, Chicago, IL 60601', 'category' => 'Dental clinic', 'phone' => '+1 312-555-0100',
                'rating' => 4.8, 'review_count' => 120, 'country_code' => 'US', 'location' => ['latitude' => 41.88, 'longitude' => -87.62]],
        ]);
        $points = [];
        foreach (range(0, 99) as $i) {
            $points[] = ['row' => intdiv($i, 10), 'column' => $i % 10, 'lat' => 41.87 + intdiv($i, 10) / 1000, 'lng' => -87.63 + ($i % 10) / 1000, 'position' => null, 'status' => 'observed'];
        }
        app(GrowthReportStore::class)->put($report, 'evidence.json', [
            'info' => ['collected_at' => now()->toIso8601String(), 'items' => [['items' => [['title' => $name, 'category' => 'Dental clinic', 'rating' => ['value' => 4.8, 'votes_count' => 120]]]]]],
            'reviews' => ['collected_at' => now()->toIso8601String(), 'items' => []],
            'posts' => ['collected_at' => now()->toIso8601String(), 'items' => []],
            'web' => [],
            'discovery' => [],
            'demand' => ['city' => 'Chicago', 'collected_at' => now()->toIso8601String(), 'items' => [['keyword' => 'dental implants', 'search_volume' => 1500, 'monthly_searches' => []]]],
            'intent' => ['acquisition_keywords' => [['keyword' => 'dental implants', 'classification' => 'acquisition', 'relevance' => 'relevant', 'intent' => 'commercial']]],
            'scans' => ['dental implants' => ['points' => $points, 'competitors' => [], 'radius_meters' => 1000, 'observed_at' => now()->toIso8601String()]],
            'ai' => array_map(fn (): array => ['status' => 'not_run'], config('profile_assessment_ai.tasks')),
        ]);
        app(GrowthReportBuilder::class)->build($report);

        return [$report, app(ProspectReportAccessService::class)->issueToken($report)];
    }
}
