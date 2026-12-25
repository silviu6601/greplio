<?php

namespace Tests\Feature;

use App\Models\ProspectReport;
use App\Models\ProspectSearch;
use App\Services\GrowthReport\GrowthReportBuilder;
use App\Services\GrowthReport\GrowthReportCollector;
use App\Services\GrowthReport\GrowthReportStore;
use App\Services\GrowthReport\KeywordDiscovery;
use App\Services\Prospects\ProspectReportAccessService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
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
        config(['growth_report.enabled' => true]);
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
        $this->assertStringContainsString('not in the first 20 at any of them', $html);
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

    public function test_a_map_search_that_failed_to_run_is_not_reported_as_absence(): void
    {
        $point = fn (string $status): array => ['status' => $status, 'position' => null];

        $this->assertTrue(GrowthReportCollector::measured(['points' => [...array_fill(0, 95, $point('observed')), ...array_fill(0, 5, $point('provider_failure'))]]));
        $this->assertFalse(GrowthReportCollector::measured(['points' => [...array_fill(0, 94, $point('observed')), ...array_fill(0, 6, $point('provider_failure'))]]));
        $this->assertFalse(GrowthReportCollector::measured([]));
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
