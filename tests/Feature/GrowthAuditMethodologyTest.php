<?php

namespace Tests\Feature;

use App\Models\ProspectProviderCall;
use App\Models\ProspectReport;
use App\Services\AiBrain\AiProviderRouter;
use App\Services\DataForSeo\DataForSeoClient;
use App\Services\Prospects\GeographicRankingScanService;
use App\Services\Prospects\ProspectBudgetService;
use App\Services\Prospects\ProspectReportAccessService;
use App\Services\Prospects\ProspectReportPresentation;
use App\Services\Prospects\ProspectReportService;
use App\Services\Prospects\QueryTaxonomy;
use App\Services\Prospects\ReviewReplyDraftService;
use App\Services\Prospects\ReviewThemeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Mockery\MockInterface;
use Tests\TestCase;

class GrowthAuditMethodologyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    public function test_coordinate_searches_send_an_explicit_viewport_zoom(): void
    {
        config(['services.dataforseo.login' => 'test', 'services.dataforseo.password' => 'test']);
        Http::fake(['*' => Http::response(['status_code' => 20000, 'tasks' => [['status_code' => 20000, 'result' => [['items' => []]]]]])]);

        app(DataForSeoClient::class)->googleMapsLiveAdvancedBatch([['keyword' => 'bar', 'language' => 'ro', 'coordinates' => [47.16, 27.54]]]);

        Http::assertSent(fn ($request): bool => data_get($request->data(), '0.location_coordinate') === '47.160000,27.540000,10z');
    }

    public function test_paid_placements_are_neither_positions_nor_competitors(): void
    {
        $this->mock(DataForSeoClient::class, function (MockInterface $mock): void {
            $mock->shouldReceive('googleMapsLiveAdvancedBatch')->andReturnUsing(fn (array $searches): array => array_map(fn (): array => [
                'items' => [['items' => [
                    ['type' => 'maps_paid_item', 'title' => 'Advertiser', 'rank_group' => 1],
                    ['type' => 'maps_paid_item', 'title' => 'Demo Bar', 'place_id' => 'demo', 'rank_group' => 2],
                    ['type' => 'maps_search', 'title' => 'Rival', 'place_id' => 'rival', 'rank_group' => 1],
                ]]],
                'cost_usd' => 0.002,
                'error' => null,
            ], $searches));
        });

        $this->mock(ProspectBudgetService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('reserve')->andReturn(0.1);
            $mock->shouldReceive('settle');
        });

        $scan = app(GeographicRankingScanService::class)->scan(
            'bar',
            'Iași',
            [47.16, 27.54],
            ['business_name' => 'Demo Bar', 'place_id' => 'demo', 'country_code' => 'RO'],
            'ro',
            gridColumns: 0,
            gridRows: 0,
        );

        $this->assertNull($scan['points'][0]['position']);
        $this->assertSame(['Rival'], array_column($scan['competitors'], 'name'));
        $this->assertSame(10, $scan['request']['map_zoom']);
        $this->assertSame(GeographicRankingScanService::MEASUREMENT_VERSION, $scan['request']['measurement_version']);
        $this->assertSame(10, $scan['configuration']['map_zoom']);
    }

    public function test_a_shared_category_never_makes_a_direct_competitor(): void
    {
        $report = new ProspectReport(['category' => 'Bar']);
        $presentation = app(ProspectReportPresentation::class);

        $this->assertSame('Same-category business', $presentation->commercialRelevance($report, 'Bar'));
        $this->assertSame('Related category: potential competitor', $presentation->commercialRelevance($report, 'Bar de cocktailuri'));
        $this->assertSame('Search-result competitor', $presentation->commercialRelevance($report, 'Cinema'));
        $this->assertSame('Cocktail bar', $presentation->categoryInEnglish('Bar de cocktailuri'));
        $this->assertSame('Sports bar', $presentation->categoryInEnglish('Bar cu profil sportiv'));
    }

    public function test_the_business_name_search_stays_and_venue_types_are_not_offerings(): void
    {
        $taxonomy = app(QueryTaxonomy::class);
        $demand = $taxonomy->reassess(
            ['acquisition_keywords' => [['keyword' => 'baruri in iasi']]],
            ['business_name' => 'La Umbreluțe', 'category' => 'Bar', 'address' => 'Bulevardul Dacia, Iași'],
            'Iași',
        );

        $this->assertSame('La Umbreluțe Iași', $demand['own_brand_keywords'][0]['keyword']);
        $this->assertNull($demand['own_brand_keywords'][0]['search_volume_national']);
        $this->assertTrue($taxonomy->namesAVenueType('jazz bar iasi'));
        $this->assertTrue($taxonomy->namesAVenueType('secret bar iasi'));
        $this->assertFalse($taxonomy->namesAVenueType('baruri in iasi'));
        $this->assertSame(QueryTaxonomy::PROXIMITY, $taxonomy->type('bar în apropiere', ['category' => 'Bar'], 'Iași'));
        $this->assertSame(QueryTaxonomy::PROXIMITY, $taxonomy->type('dentist near me', ['category' => 'Dental clinic'], 'Chicago'));
        $this->assertSame(QueryTaxonomy::OFFERING, $taxonomy->type('emergency dentist near me', ['category' => 'Dental clinic'], 'Chicago'));
        $this->assertSame(QueryTaxonomy::GEOGRAPHIC, $taxonomy->type('coffee shop chicago downtown', ['category' => 'Coffee shop'], 'Chicago'));
        $this->assertSame('neighbourhood', $taxonomy->scope('coffee shop chicago downtown', ['category' => 'Coffee shop'], 'Chicago'));
        $this->assertSame('Portland', $taxonomy->city('120 Main St, Portland, ME 04101'));
        $this->assertSame('Iași', $taxonomy->city('Bloc SD1, Bulevardul Dacia, Iași'));
    }

    public function test_themes_keep_their_reviews_and_allegations_and_service_model_stay_unverified(): void
    {
        $service = app(ReviewThemeService::class);
        $reviews = [
            'r1' => ['rating' => 1, 'date' => '2024-06-02', 'text' => 'Nobody clears the table. Slot machines inside.'],
            'r2' => ['rating' => 2, 'date' => '2024-07-05', 'text' => 'The table was dirty.'],
        ];
        $verified = $service->verified([
            'themes' => [
                ['sentiment' => 'complaint', 'theme' => 'Tables not cleared', 'review_ids' => ['r1', 'r2', 'r9']],
                ['sentiment' => 'complaint', 'theme' => 'Slot machines inside the bar', 'review_ids' => ['r1']],
            ],
            'recommendations' => [['theme' => 'Tables not cleared', 'action' => 'Clear tables often and make it obvious that orders are taken at the bar, so nobody waits for table service that will not come.']],
        ], $reviews);
        $judged = $service->judge($verified, Carbon::parse('2026-12-13'));

        $this->assertSame(2, $judged['themes'][0]['mentions']);
        $this->assertSame(['r1', 'r2'], array_column($judged['themes'][0]['review_refs'], 'id'));
        $this->assertSame('2024-07-05', $judged['themes'][0]['latest_date']);
        $this->assertStringContainsString('allegation', $judged['themes'][1]['note']);
        $this->assertStringContainsString('confirm whether you serve at the tables', $judged['recommendations'][0]['action']);
        $this->assertStringNotContainsString('orders are taken at the bar', $judged['recommendations'][0]['action']);
        $this->assertStringNotContainsString('will not come', $judged['recommendations'][0]['action']);
    }

    public function test_a_long_review_is_excerpted_between_words(): void
    {
        $excerpt = ReviewReplyDraftService::excerpt(str_repeat('serviciu lent ', 60));

        $this->assertStringEndsWith('…', $excerpt);
        $this->assertMatchesRegularExpression('/(serviciu|lent)…$/u', $excerpt);
        $this->assertSame('Scurt.', ReviewReplyDraftService::excerpt('Scurt.'));
    }

    public function test_a_stored_report_reads_the_same_after_the_cache_is_emptied_without_any_outside_call(): void
    {
        $report = $this->storedReport();
        $first = app(ProspectReportPresentation::class)->forReport($report);

        $this->mock(AiProviderRouter::class, fn (MockInterface $mock) => $mock->shouldNotReceive('run'));
        $this->mock(DataForSeoClient::class, fn (MockInterface $mock) => $mock->shouldNotReceive('googleMapsLiveAdvancedBatch'));
        Cache::flush();
        $again = app(ProspectReportPresentation::class)->forReport(ProspectReport::query()->findOrFail($report->id));

        $this->assertSame($first['revision'], $again['revision']);
    }

    public function test_a_new_revision_copies_the_stored_analysis_without_calls_and_keeps_the_expiry(): void
    {
        $this->mock(AiProviderRouter::class, fn (MockInterface $mock) => $mock->shouldNotReceive('run'));
        $source = $this->storedReport();
        app(ProspectReportPresentation::class)->forReport($source);
        $stored = $source->refresh()->source_metadata;

        $copy = app(ProspectReportService::class)->copyForNewRevision($source);

        $this->assertNotSame($source->uuid, $copy->uuid);
        $this->assertEquals($source->business_snapshot, $copy->business_snapshot);
        $this->assertEquals($source->expires_at, $copy->expires_at);
        $this->assertArrayNotHasKey('presentation_snapshot', $copy->source_metadata);
        $this->assertSame($stored, $source->refresh()->source_metadata);
    }

    public function test_an_expired_report_loses_its_revision_and_provider_responses(): void
    {
        $report = $this->storedReport();
        app(ProspectReportPresentation::class)->forReport($report);
        $call = ProspectProviderCall::query()->create([
            'prospect_report_id' => $report->id, 'operation' => 'maps:test', 'idempotency_key' => (string) Str::uuid(),
            'status' => 'succeeded', 'result' => ['items' => [['title' => 'Demo Bar']]], 'started_at' => now(),
        ]);
        $this->assertArrayHasKey('presentation_snapshot', $report->refresh()->source_metadata);
        $hash = $report->public_token_hash;
        $report->forceFill(['expires_at' => now()->subMinute()])->save();

        app(ProspectReportAccessService::class)->purgeExpired();
        $report->refresh();

        $this->assertNull($report->source_metadata);
        $this->assertNull($report->business_snapshot);
        $this->assertNull($report->public_token_encrypted);
        $this->assertNotSame($hash, $report->public_token_hash);
        $this->assertNull($call->refresh()->result);
        // Kept so that a lawful deletion or opt-out can still be matched.
        $this->assertSame('Demo Bar', $report->business_name);
    }

    private function storedReport(): ProspectReport
    {
        $report = new ProspectReport;
        $report->forceFill([
            'uuid' => (string) Str::uuid(),
            'listing_key' => hash('sha256', Str::random()),
            'anonymous_session_hash' => hash('sha256', 'session'),
            'public_token_hash' => hash('sha256', Str::random(64)),
            'business_name' => 'Demo Bar',
            'address' => 'Bulevardul Dacia, Iași',
            'category' => 'Bar',
            'audit_mode' => 'public',
            'status' => 'completed',
            'observed_at' => now(),
            'expires_at' => now()->addWeek()->startOfSecond(),
            'business_snapshot' => ['business_name' => 'Demo Bar', 'category' => 'Bar', 'address' => 'Bulevardul Dacia, Iași', 'rating' => 4.0, 'review_count' => 10],
            'source_metadata' => ['provider' => 'test'],
        ])->save();

        return $report->refresh();
    }
}
