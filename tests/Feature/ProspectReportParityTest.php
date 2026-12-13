<?php

namespace Tests\Feature;

use App\Models\ProspectReport;
use App\Services\DataForSeo\DataForSeoClient;
use App\Services\Prospects\ProspectReportPdf;
use App\Services\Prospects\ProspectReportPresentation;
use App\Services\Prospects\QueryTaxonomy;
use App\Services\Prospects\ReviewReplyDraftService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ProspectReportParityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    public function test_an_audit_built_on_older_evidence_keeps_its_dates_when_exported_later(): void
    {
        Carbon::setTestNow('2026-12-13 12:00:00');
        $report = $this->romanianBar();
        $report->cost_basis = 'cached_permitted_reuse';

        $freshness = app(ProspectReportPresentation::class)->forReport($report)['freshness'];
        $html = $this->webText($report);

        $this->assertSame('13 December 2026', $freshness['created_on']);
        $this->assertSame('12 December 2026', $freshness['evidence_range']);
        $this->assertStringContainsString('Evidence collected 12 December 2026', $html);
        $this->assertStringContainsString('reuses evidence collected on the dates above', $html);
        $this->assertStringNotContainsString('snapshot of today', $html);

        Carbon::setTestNow('2026-12-20 12:00:00');
        $later = app(ProspectReportPresentation::class)->forReport($report)['freshness'];

        $this->assertSame('12 December 2026', $later['evidence_range']);
        $this->assertSame('13 December 2026', $later['created_on']);
        $this->assertSame('20 December 2026', $later['shown_on']);
    }

    #[DataProvider('markets')]
    public function test_the_web_page_and_the_pdf_carry_the_same_analysis(string $market): void
    {
        $report = $market === 'rich' ? $this->usDentist() : $this->romanianBar();
        $presentation = app(ProspectReportPresentation::class)->forReport($report);
        $web = $this->webText($report);
        $pdf = $this->pdfText($report);

        $facts = [
            $presentation['freshness']['evidence_range'],
            ...$presentation['methodology'],
            ...array_column($presentation['prepared_inventory']['ready'], 'item'),
            ...array_column($presentation['prepared_inventory']['waiting'], 'item'),
            ...array_column($presentation['keyword_inventory']['rows'], 'keyword'),
            ...array_column($presentation['keyword_inventory']['rows'], 'kind'),
            ...array_column($presentation['owner_questions'], 'question'),
            ...array_column((array) data_get($presentation, 'reviews_activity.insights.reply_drafts', []), 'reply'),
            ...$presentation['content_ideas'],
            $presentation['calculator']['unit'],
            ...array_column($presentation['post_drafts'], 'text'),
            ...array_column($presentation['content_overview'], 'value'),
            ...$presentation['executive_summary']['strengths'],
            $presentation['revision']['id'] ?? '',
        ];

        foreach ($presentation['growth_plan'] as $week) {
            $facts = [...$facts, ...array_column($week['actions'], 'detail')];
        }

        // The web calculator computes in the browser from the same defaults the PDF prints.
        $markup = Blade::render('<x-prospects.report-content :report="$report" :token="null" :inline="false" :pdf-url="null" />', ['report' => $report]);
        $value = (float) $presentation['calculator']['customer_value'];
        $customers = (float) $presentation['calculator']['customers'];
        $this->assertStringContainsString('data-default-value="'.$presentation['calculator']['customer_value'].'"', $markup);
        $this->assertStringContainsString('data-default-customers="'.$presentation['calculator']['customers'].'"', $markup);
        $annual = $presentation['market']['locale'] === 'ro-RO' ? number_format($value * $customers * 12, 2, ',', '.') : number_format($value * $customers * 12, 2);
        $this->assertStringContainsString($this->squash($annual), $this->squash($pdf));

        foreach (array_filter($facts) as $fact) {
            $needle = $this->squash((string) $fact);
            $this->assertStringContainsString($needle, $this->squash($web), "Web page is missing: {$fact}");
            $this->assertStringContainsString($needle, $this->squash($pdf), "PDF is missing: {$fact}");
        }
    }

    /**
     * Every structured field a reader is shown, not a sample of them.
     */
    #[DataProvider('markets')]
    public function test_every_report_field_and_catalogue_entry_is_in_both_formats(string $market): void
    {
        $report = $market === 'rich' ? $this->usDentist() : $this->romanianBar();
        $presentation = app(ProspectReportPresentation::class)->forReport($report);
        $web = $this->squash($this->webText($report));
        $pdf = $this->squash($this->pdfText($report));
        $facts = [];
        $take = function (mixed $rows, array $keys) use (&$facts): void {
            foreach ((array) $rows as $row) {
                foreach ($keys as $key) {
                    $facts[] = data_get($row, $key);
                }
            }
        };

        foreach ($presentation['ai_manager_groups'] as $group) {
            $facts = [...$facts, $group['title'], $group['outcome']];
            $take($group['features'], ['title', 'what', 'why']);
            $take(array_filter($group['features'], fn (array $feature): bool => $feature['status'] !== 'live'), ['limitation']);
        }

        $this->assertSame(count(config('greplio-ai-manager.features')), collect($presentation['ai_manager_groups'])->sum(fn (array $group): int => count($group['features'])));
        $take($presentation['profile_findings']['checklist'], ['field', 'label', 'value', 'owner_action']);
        $take($presentation['profile_findings']['checklist_legend'], ['label', 'meaning']);
        $take($presentation['competitors'], ['name', 'rating', 'review_count', 'relevance']);
        $take($presentation['area_leaders'], ['name', 'category', 'relevance']);
        $take($presentation['profile_readiness']['components'], ['label']);
        $take($presentation['profile_readiness']['methodology']['rows'], ['basis']);
        $take($presentation['opportunities'], ['title', 'observed', 'why_it_matters']);
        $take($presentation['keyword_inventory']['rows'], ['keyword', 'kind', 'meaning', 'status']);
        $take($presentation['tracking_keywords'], ['keyword', 'why']);
        $take($presentation['prepared_inventory']['ready'], ['item', 'state']);
        $take($presentation['prepared_inventory']['waiting'], ['item', 'state']);
        $take($presentation['owner_questions'], ['question', 'unlocks']);
        $take($presentation['post_drafts'], ['text', 'basis', 'confirm']);
        $take(data_get($presentation, 'reviews_activity.insights.positive'), ['theme', 'note']);
        $take(data_get($presentation, 'reviews_activity.insights.complaints'), ['theme', 'note']);
        $take(data_get($presentation, 'reviews_activity.insights.recommendations'), ['action']);
        $take(data_get($presentation, 'reviews_activity.insights.coverage'), ['label']);
        $take(data_get($presentation, 'reviews_activity.insights.reply_drafts'), ['reply', 'review_excerpt']);

        foreach ($presentation['growth_plan'] as $week) {
            $take($week['actions'], ['title', 'detail', 'requires']);
        }

        $facts = [...$facts, ...$presentation['methodology'], ...$presentation['content_ideas'], $presentation['relevance_note'],
            $presentation['keyword_inventory']['selection_note'], $presentation['keyword_inventory']['note']];

        $missing = [];

        foreach (array_unique(array_filter($facts, fn (mixed $fact): bool => is_scalar($fact) && (string) $fact !== '')) as $fact) {
            $needle = $this->squash((string) $fact);
            $missing = [...$missing, ...(str_contains($web, $needle) ? [] : ["web: {$fact}"]), ...(str_contains($pdf, $needle) ? [] : ["pdf: {$fact}"])];
        }

        $this->assertSame([], $missing);
    }

    public function test_every_prepared_draft_has_its_action_in_the_plan(): void
    {
        $presentation = app(ProspectReportPresentation::class)->forReport($this->romanianBar());
        $artifacts = collect($presentation['growth_plan'])->flatMap(fn (array $week): array => $week['actions'])->pluck('artifact')->filter()->all();

        foreach (['review_reply_drafts', 'google_post_drafts', 'review_invitation', 'photo_shot_list'] as $artifact) {
            $this->assertContains($artifact, $artifacts);
        }

        foreach ($presentation['growth_plan'] as $week) {
            $this->assertLessThanOrEqual(3, count($week['actions']));
        }
    }

    /**
     * @return array<string, array{string}>
     */
    public static function markets(): array
    {
        return ['sparse Romanian profile' => ['sparse'], 'well populated US profile' => ['rich']];
    }

    public function test_a_street_wording_of_the_category_is_a_location_search_not_a_rejected_service(): void
    {
        $demand = app(QueryTaxonomy::class)->reassess([
            'acquisition_keywords' => [['keyword' => 'bar iași', 'relevance' => 'relevant']],
            'rejected_candidates' => [
                ['keyword' => 'bar dacia iași', 'reason' => 'location_wording_not_a_service'],
                ['keyword' => 'tren iași', 'reason' => 'unrelated'],
            ],
        ], ['category' => 'Bar', 'address' => 'Bulevardul Dacia, Iași'], 'Iași');

        $street = collect($demand['acquisition_keywords'])->firstWhere('keyword', 'bar dacia iași');

        $this->assertSame('relevant', $street['relevance']);
        $this->assertNull($street['search_volume_national']);
        $this->assertSame(['tren iași'], array_column($demand['rejected_candidates'], 'keyword'));
        $this->assertSame('neighbourhood', app(QueryTaxonomy::class)->scope('bar dacia iași', ['category' => 'Bar', 'address' => 'Bulevardul Dacia, Iași'], 'Iași'));
    }

    public function test_review_drafts_that_defend_the_business_are_replaced_with_a_neutral_reply(): void
    {
        $drafts = app(ProspectReportPresentation::class)->forReport($this->romanianBar())['reviews_activity']['insights']['reply_drafts'];
        $critical = collect($drafts)->firstWhere('rating', 1);

        $this->assertTrue($critical['neutral']);
        $this->assertStringNotContainsString('manager', $critical['reply']);
        $this->assertTrue(app(ReviewReplyDraftService::class)->isSafe($critical['reply'].' '.$critical['reply_english']));
    }

    public function test_a_stored_plan_with_a_wrong_draft_count_is_rebuilt_from_the_artifacts(): void
    {
        $presentation = app(ProspectReportPresentation::class)->forReport($this->romanianBar());

        $this->assertStringNotContainsString('three drafts', json_encode($presentation['growth_plan']));
        $this->assertStringContainsString('the 2 reply drafts', json_encode($presentation['growth_plan']));
        $this->assertSame('2 review reply drafts', $presentation['prepared_inventory']['ready'][0]['item']);
    }

    public function test_a_report_with_an_earlier_plan_format_still_renders_in_both_formats(): void
    {
        $report = $this->romanianBar();
        $report->management_plan = [['week' => 1, 'title' => 'Confirm your details', 'detail' => 'Confirm your hours.', 'owner' => 'You', 'benefit' => 'Accuracy.', 'requires' => 'Your answers.']];

        $this->assertNotSame('', $this->webText($report));
        $this->assertNotSame('', $this->pdfText($report));
    }

    public function test_stored_ai_notes_do_not_expose_data_structures(): void
    {
        $report = $this->usDentist();
        $report->business_understanding = ['dimensions' => ['gaps' => [
            "The provider's public observation returns an explicit empty 'services' array, while the website lists a full range.",
            "No credential data was returned; the 'health_specialization' capability remains unverified.",
            'No opening hours (explicit empty), so the pattern is unknown.',
        ]]];

        $text = implode(' ', app(ProspectReportPresentation::class)->forReport($report)['executive_summary']['uncertainties']);

        $this->assertStringContainsString('The public listing shows no services, while the website lists a full range.', $text);
        $this->assertStringNotContainsString('array', $text);
        $this->assertStringNotContainsString('health_specialization', $text);
        $this->assertStringContainsString('No opening hours, so the pattern is unknown.', $text);
    }

    public function test_the_maps_request_carries_the_business_market_language(): void
    {
        config(['services.dataforseo.login' => 'test', 'services.dataforseo.password' => 'test']);
        Http::fake(['*' => Http::response(['status_code' => 20000, 'tasks' => [['status_code' => 20000, 'result' => [['items' => []]]]]])]);

        app(DataForSeoClient::class)->googleMapsLiveAdvancedBatch([['keyword' => 'bar iași', 'language' => 'ro', 'coordinates' => [47.16, 27.54]]]);

        Http::assertSent(fn ($request): bool => data_get($request->data(), '0.language_code') === 'ro' && data_get($request->data(), '0.keyword') === 'bar iași');
    }

    private function webText(ProspectReport $report): string
    {
        $html = Blade::render('<x-prospects.report-content :report="$report" :token="null" :inline="false" :pdf-url="null" />', ['report' => $report]);
        $html = (string) preg_replace('/<(script|style)\b.*?<\/\1>/s', ' ', $html);

        return html_entity_decode(strip_tags(str_replace('<', ' <', $html)), ENT_QUOTES | ENT_HTML5);
    }

    private function pdfText(ProspectReport $report): string
    {
        $pdf = app(ProspectReportPdf::class)->configure(Pdf::loadView('prospects.report-pdf', ['report' => $report]), $report);
        $path = tempnam(sys_get_temp_dir(), 'greplio-parity-');
        file_put_contents($path, $pdf->output());
        $text = (string) shell_exec('pdftotext -raw '.escapeshellarg($path).' -');
        unlink($path);

        // Running page headers and footers would split sentences across pages.
        // Only the running text is removed; a sentence can share its line.
        return (string) preg_replace('/Page \d+ of \d+|Greplio Growth Audit · '.preg_quote((string) $report->business_name, '/').'/u', '', $text);
    }

    private function squash(string $text): string
    {
        return mb_strtolower((string) preg_replace('/\s+/u', '', $text));
    }

    private function romanianBar(): ProspectReport
    {
        return $this->report('La Umbreluțe', 'Bulevardul Dacia, Iași', 'Bar', 'ro', [
            'reviews_activity' => [
                'sampled_count' => 2,
                'sample' => [['rating' => 5, 'date' => '2026-07-16', 'text' => 'Super'], ['rating' => 1, 'date' => '2024-07-05', 'text' => 'Slab']],
                'themes' => ['status' => 'available', 'reviews_with_text' => 2, 'themes' => [['theme' => 'Pleasant atmosphere', 'sentiment' => 'positive', 'mentions' => 2, 'latest_date' => '2026-07-16', 'excerpt' => 'Super', 'excerpt_english' => 'Great']], 'recommendations' => []],
                'retrieval' => ['retrieved_at' => '2026-12-12T20:39:00Z'],
                'reply_drafts' => ['items' => [
                    ['review_id' => 'a', 'rating' => 5, 'date' => '2026-07-16', 'original' => 'Super', 'review_excerpt' => 'Super', 'reply' => 'Vă mulțumim pentru recenzie.', 'reply_english' => 'Thank you for your review.'],
                    ['review_id' => 'b', 'rating' => 1, 'date' => '2024-07-05', 'original' => 'Slab', 'review_excerpt' => 'Slab', 'reply' => 'Vă invităm să discutați direct cu managerul.', 'reply_english' => 'Please speak directly with the manager.'],
                ]],
            ],
        ], 'bar iași', 'baruri în Iași');
    }

    private function usDentist(): ProspectReport
    {
        return $this->report('Harbor Dental Studio', '120 Main St, Portland, ME 04101', 'Dentist', 'en', [
            'website' => 'https://harbordental.test',
            'phone' => '+1 207 555 0100',
            'description' => 'Family dentistry in the Old Port.',
            'work_hours' => ['monday' => '8-5'],
            'total_photos' => 48,
            'rating' => 4.8,
            'review_count' => 312,
        ], 'dentist portland', 'family dentist portland');
    }

    /**
     * @param  array<string, mixed>  $snapshot
     */
    private function report(string $name, string $address, string $category, string $language, array $snapshot, string $first, string $measured): ProspectReport
    {
        $keyword = fn (string $term): array => ['keyword' => $term, 'relevance' => 'relevant', 'explanation' => "A customer search: {$term}.", 'search_volume_national' => $term === $first ? 320 : 10, 'search_volume_local' => null];

        $report = new ProspectReport;
        $report->forceFill([
            'uuid' => (string) Str::uuid(),
            'business_name' => $name,
            'address' => $address,
            'category' => $category,
            'audit_mode' => 'public',
            'status' => 'completed',
            'analysis_status' => 'completed_with_ai',
            'observed_at' => Carbon::parse('2026-12-12 23:00:00'),
            'created_at' => Carbon::parse('2026-12-13 12:00:00'),
            'business_snapshot' => [
                'business_name' => $name, 'address' => $address, 'category' => $category, 'observed_at' => '2026-12-12T16:31:20Z',
                'rating' => 3.8, 'review_count' => 41, 'total_photos' => 2, 'location' => ['lat' => 47.166946, 'lng' => 27.546586], ...$snapshot,
            ],
            'search_demand' => ['language' => $language, 'acquisition_keywords' => [$keyword($first), $keyword($measured)], 'research' => ['observed_at' => '2026-12-12T16:35:00Z']],
            'search_visibility' => ['queries' => [], 'geographic' => [['keyword' => $measured, 'language_code' => $language, 'radius_meters' => 1000, 'observed_at' => '2026-12-12T20:34:09Z', 'points' => array_map(fn (int $i): array => ['position' => $i === 24 ? 1 : null, 'status' => 'completed', 'lat' => 47.16 + intdiv($i, 7) * 0.003, 'lng' => 27.54 + ($i % 7) * 0.003], range(0, 48))]]],
            'management_plan' => [['week' => 1, 'source' => 'action_plan', 'prompt_version' => 1, 'title' => 'Reply', 'detail' => 'Reply to reviews.', 'owner' => 'You', 'benefit' => 'Replying to the three drafts helps.', 'requires' => 'Edits.']],
            'readiness' => ['score' => 42, 'methodology_version' => 5],
        ]);

        return $report;
    }
}
