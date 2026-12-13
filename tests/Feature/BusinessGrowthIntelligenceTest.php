<?php

namespace Tests\Feature;

use App\Models\AiBrainFeature;
use App\Models\ProspectReport;
use App\Models\ProspectSearch;
use App\Services\Prospects\GrowthIntelligence;
use App\Services\Prospects\GrowthSignals;
use App\Services\Prospects\IntelligenceVersions;
use App\Services\Prospects\ProspectReportPdf;
use App\Services\Prospects\ProspectReportPresentation;
use App\Services\Prospects\ProspectReportService;
use App\Services\Prospects\RecurringManagementPlan;
use Barryvdh\DomPDF\Facade\Pdf;
use Database\Seeders\AiBrainSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class BusinessGrowthIntelligenceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    public function test_an_unclaimed_sparse_bar_is_prioritised_by_what_blocks_a_customer(): void
    {
        $signals = app(GrowthSignals::class)->collect($this->bar());
        $ids = array_column($signals['findings'], 'id');

        $this->assertSame(['unclaimed', 'hours', 'contact', 'unanswered_reviews', 'rating_gap'], array_slice($ids, 0, 5));
        $this->assertNotContains('recent_complaint_1', $ids);
        $this->assertSame('Curt attitude from staff', $signals['older_complaints'][0]['theme']);
        $this->assertStringContainsString('same-category businesses', collect($signals['findings'])->firstWhere('id', 'rating_gap')['fact']);
    }

    public function test_data_that_was_not_returned_is_never_reported_as_missing_on_google(): void
    {
        $hours = collect(app(GrowthSignals::class)->collect($this->bar())['findings'])->firstWhere('id', 'hours');

        $this->assertSame('not_shown', $hours['certainty']);
        $this->assertStringContainsString('The public data I collected shows no', $hours['fact']);
    }

    public function test_stored_review_counters_without_reviews_prove_nothing(): void
    {
        $report = $this->bar(['reviews_activity' => ['observed' => true, 'sampled_count' => 1, 'unanswered_count' => 1, 'reviews_last_90_days' => 0, 'sample' => []]]);
        $ids = array_column(app(GrowthSignals::class)->collect($report)['findings'], 'id');

        $this->assertNotContains('unanswered_reviews', $ids);
        $this->assertNotContains('review_momentum', $ids);
    }

    public function test_a_recent_complaint_is_raised_and_an_old_one_is_history(): void
    {
        $report = $this->bar(['reviews_activity' => ['themes' => ['themes' => [['theme' => 'Long waits', 'sentiment' => 'complaint', 'latest_date' => '2026-10-02']]]]]);
        $finding = collect(app(GrowthSignals::class)->collect($report)['findings'])->firstWhere('id', 'recent_complaint_1');

        $this->assertStringContainsString('October 2026', $finding['fact']);
    }

    public function test_a_listing_number_absent_from_the_website_is_a_conflict_to_confirm(): void
    {
        $report = $this->shop();
        $report->website_evidence = ['pages' => [['text' => 'Call (312) 555-0188 today. Offer ends 12-2026.']]];
        $finding = app(GrowthSignals::class)->collect($report)['findings'][0];

        $this->assertSame('contact_conflict', $finding['id']);
        $this->assertSame('conflicting', $finding['certainty']);
        $this->assertStringContainsString('tracking number', $finding['fact']);

        $report->website_evidence = ['pages' => [['text' => 'Call (312) 555-0100 or (312) 555-0188.']]];
        $this->assertSame([], app(GrowthSignals::class)->collect($report)['findings']);
    }

    public function test_a_business_with_nothing_to_fix_is_told_so(): void
    {
        $summary = app(GrowthIntelligence::class)->summary($this->shop(), []);

        $this->assertSame('I found no change worth making right now.', $summary['headline']);
        $this->assertSame([], $summary['priorities']);
        $this->assertStringContainsString('rather than invent work', $summary['next']);
        $this->assertNotEmpty($summary['working']);
    }

    public function test_the_model_orders_and_explains_but_cannot_add_findings_numbers_or_promises(): void
    {
        $signals = app(GrowthSignals::class)->collect($this->bar());
        $rejected = [];
        $judgement = app(GrowthIntelligence::class)->validated([
            'business' => ['kind' => 'A neighbourhood bar.', 'how_customers_choose' => 'This will bring you more customers.', 'unknown' => ['What you serve']],
            'journey' => [['question' => 'Is it open now?', 'relies_on' => ['hours', 'invented']]],
            'priorities' => [
                ['id' => 'hours', 'why' => 'Someone nearby may want to know if you are open before walking over.'],
                ['id' => 'invented', 'why' => 'Add a cocktail menu.'],
                ['id' => 'contact', 'why' => 'Your bar has no phone number.'],
                ['id' => 'rating_gap', 'why' => 'You are losing 40% of customers.'],
            ],
            'not_now' => [['id' => 'unclaimed', 'reason' => 'Not important.'], ['id' => 'description', 'reason' => 'Regulars know you.']],
        ], $signals, $rejected);

        $this->assertSame(['unclaimed', 'hours', 'contact', 'rating_gap'], array_slice($judgement['order'], 0, 4));
        $this->assertNotContains('invented', $judgement['order']);
        $this->assertArrayNotHasKey('unclaimed', $judgement['not_now']);
        $this->assertSame(['hours'], array_keys($judgement['why']));
        $this->assertNull($judgement['business']['how_customers_choose']);
        $this->assertSame(['hours'], $judgement['journey'][0]['relies_on']);
        $this->assertCount(3, $rejected);
    }

    public function test_the_next_step_and_its_owner_come_from_capabilities_not_from_the_model(): void
    {
        $report = $this->bar();
        $report->business_understanding = ['growth' => ['mode' => 'ai', 'order' => ['unanswered_reviews', 'rating_gap', 'photos'], 'why' => [], 'not_now' => [], 'journey' => [], 'business' => null]];
        $summary = app(GrowthIntelligence::class)->summary($report, ['reply_drafts' => 2, 'states' => ['review_invitation' => ['state' => 'awaiting_review_link']]]);

        $this->assertSame(['unanswered_reviews', 'rating_gap', 'photos'], array_column($summary['priorities'], 'id'));
        $this->assertStringContainsString('I cannot publish them for you yet', $summary['priorities'][0]['action']);
        $this->assertSame('Prepared by Greplio, you send', $summary['priorities'][1]['owner']);
        $this->assertSame('You', $summary['priorities'][2]['owner']);
        $this->assertStringContainsString('not running yet', $summary['priorities'][0]['later']);
    }

    public function test_the_web_page_and_the_pdf_open_with_the_same_summary(): void
    {
        $report = $this->bar();
        $presentation = app(ProspectReportPresentation::class)->forReport($report);
        $summary = $presentation['growth_summary'];
        $html = Blade::render('<x-prospects.report-content :report="$report" :token="null" :inline="false" :pdf-url="null" />', ['report' => $report]);
        $pdf = app(ProspectReportPdf::class)->configure(Pdf::loadView('prospects.report-pdf', ['report' => $report]), $report);
        $path = tempnam(sys_get_temp_dir(), 'greplio-growth-');
        file_put_contents($path, $pdf->output());
        $squash = fn (string $text): string => mb_strtolower((string) preg_replace('/\s+/u', '', $text));
        $web = $squash(html_entity_decode(strip_tags(str_replace('<', ' <', $html)), ENT_QUOTES | ENT_HTML5));
        $printed = $squash((string) preg_replace('/Page \d+ of \d+|Greplio Growth Audit · Corner Bar/u', '', (string) shell_exec('pdftotext -raw '.escapeshellarg($path).' -')));
        unlink($path);

        $recurring = $presentation['recurring'];
        $facts = [
            $summary['headline'], $summary['next'], ...$summary['working'], ...$summary['history'],
            $recurring['plan']['why'], $recurring['plan']['groups'][0]['title'], $recurring['plan']['availability'],
            $recurring['measurement']['intro'], $recurring['measurement']['groups'][0]['title'],
        ];

        foreach ($summary['priorities'] as $priority) {
            $facts = [...$facts, $priority['title'], $priority['fact'], $priority['why'], $priority['action'], $priority['measure']];
        }

        foreach ($facts as $fact) {
            $this->assertStringContainsString($squash($fact), $web, $fact);
            $this->assertStringContainsString($squash($fact), $printed, $fact);
        }

        $this->assertStringNotContainsString('your audit in 30 seconds', mb_strtolower($html));
    }

    public function test_the_recurring_plan_is_personalized_and_claims_only_what_is_available(): void
    {
        $plan = app(RecurringManagementPlan::class)->build($this->bar(), [])['plan'];
        $ids = array_column($plan['groups'], 'id');

        $this->assertContains('profile_accuracy', $ids);
        $this->assertContains('reputation', $ids);
        $this->assertContains('reporting', $ids);
        $this->assertStringContainsString('not running yet', $plan['availability']);
        $this->assertStringContainsString('Authorize Google access', implode(' ', $plan['owner_does']));
        $this->assertStringContainsString('Keep opening hours visible', collect($plan['groups'])->firstWhere('id', 'profile_accuracy')['items'][0]['text']);
    }

    public function test_without_ai_the_findings_keep_a_default_order_and_claim_no_reading(): void
    {
        $this->seed(AiBrainSeeder::class);
        config(['services.prospect_intelligence.ai_enabled' => false]);
        $growth = app(GrowthIntelligence::class)->analyze($this->bar());

        $this->assertSame('deterministic', $growth['mode']);
        $this->assertNull($growth['business']);
        $this->assertSame('unclaimed', $growth['order'][0]);
    }

    public function test_the_module_is_visible_versioned_and_does_not_schedule_paid_research(): void
    {
        $this->seed(AiBrainSeeder::class);
        $feature = AiBrainFeature::query()->where('key', GrowthIntelligence::FEATURE)->firstOrFail();

        $this->assertFalse($feature->research_enabled);
        $this->assertNotNull($feature->activeKnowledgeVersion());
        $this->assertSame(1, $feature->prompts()->where('key', GrowthIntelligence::PROMPT)->count());
        $this->assertContains('growth_intelligence', IntelligenceVersions::AI_STAGES);
    }

    public function test_a_new_revision_adds_the_judgement_without_touching_its_source_or_any_provider(): void
    {
        $this->seed(AiBrainSeeder::class);
        config(['services.prospect_intelligence.ai_enabled' => false]);
        $source = $this->bar();
        $source->forceFill(['prospect_search_id' => ProspectSearch::query()->create([
            'uuid' => (string) Str::uuid(), 'query' => 'Corner Bar', 'location' => 'Iași', 'status' => 'completed', 'public_token_hash' => hash('sha256', 'x'), 'expires_at' => now()->addDay(),
        ])->getKey(), 'listing_key' => 'corner', 'public_token_hash' => hash('sha256', 'y'), 'expires_at' => now()->addDay(), 'cost_basis' => 'estimated'])->save();
        $before = $source->fresh()->getAttributes();

        $copy = app(ProspectReportService::class)->refreshGrowthIntelligence($source->fresh());

        $this->assertSame($before, $source->fresh()->getAttributes());
        $this->assertSame('deterministic', data_get($copy->business_understanding, 'growth.mode'));
        $this->assertNotNull(data_get($copy->source_metadata, 'intelligence.growth_intelligence.version'));
    }

    /**
     * @param  array<string, mixed>  $snapshot
     */
    private function bar(array $snapshot = []): ProspectReport
    {
        $review = fn (int $rating, string $date): array => ['rating' => $rating, 'date' => $date, 'text' => '', 'has_owner_reply' => false];

        return $this->report('Corner Bar', 'Bar', [
            'rating' => 3.8, 'review_count' => 41, 'total_photos' => 2, 'is_claimed' => false,
            'reviews_activity' => [
                'observed' => true,
                'sample' => [$review(5, '2026-09-15'), $review(5, '2026-05-01'), $review(1, '2026-02-17'), $review(4, '2025-10-10'), $review(2, '2024-06-02')],
                'themes' => ['themes' => [['theme' => 'Curt attitude from staff', 'sentiment' => 'complaint', 'latest_date' => '2024-07-05']]],
            ],
            ...$snapshot,
        ]);
    }

    private function shop(): ProspectReport
    {
        return $this->report('North Auto', 'Auto repair shop', [
            'rating' => 4.8, 'review_count' => 314, 'total_photos' => 40, 'is_claimed' => true,
            'phone' => '+1 312-555-0100', 'website' => 'https://north.test', 'work_hours' => ['monday' => '8-5'], 'description' => 'Brakes and tyres.',
        ]);
    }

    /**
     * @param  array<string, mixed>  $snapshot
     */
    private function report(string $name, string $category, array $snapshot): ProspectReport
    {
        $peer = fn (string $peer, float $rating): array => ['name' => $peer, 'rating' => $rating, 'review_count' => 90, 'category' => $category, 'address' => '1 Main St', 'sampled_best_position' => 1, 'selection_reason' => 'same category'];
        $report = new ProspectReport;
        $report->forceFill([
            'uuid' => (string) Str::uuid(), 'business_name' => $name, 'category' => $category, 'address' => '2 Main St',
            'audit_mode' => 'public', 'status' => 'completed', 'analysis_status' => 'completed_with_ai',
            'observed_at' => Carbon::parse('2026-12-12 12:00:00'), 'created_at' => Carbon::parse('2026-12-12 12:00:00'),
            'business_snapshot' => ['business_name' => $name, 'category' => $category, ...$snapshot],
            'competitor_comparison' => ['competitors' => [$peer('A', 4.7), $peer('B', 4.6), $peer('C', 4.9)]],
        ]);

        return $report;
    }
}
