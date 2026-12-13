<?php

namespace Tests\Feature;

use App\Jobs\BuildProspectReportJob;
use App\Models\ProspectReport;
use App\Models\ProspectSearch;
use App\Services\Prospects\GrowthActionPlanner;
use App\Services\Prospects\IntelligenceVersions;
use App\Services\Prospects\ProfileReadinessScore;
use App\Services\Prospects\ProspectReportPresentation;
use App\Services\Prospects\ProspectReportService;
use App\Services\Prospects\QueryTaxonomy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Which parts of a stored report are produced again, and which stay frozen.
 */
class ProspectReportRevisionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Queue::fake();
        config(['profile_audit.internal_benchmark.runtime_ai_enabled' => true]);
    }

    public function test_a_cached_report_with_outdated_ai_output_is_queued_for_reanalysis_without_new_evidence(): void
    {
        $previous = $this->storedReport();

        $report = app(ProspectReportService::class)->queue($this->search(), 'listing');

        $this->assertSame('queued', $report->status);
        $this->assertSame($previous->uuid, $report->source_metadata['rebuild_of_report_uuid']);
        Queue::assertPushed(BuildProspectReportJob::class);
        Http::assertNothingSent();
    }

    public function test_a_cached_report_with_current_versions_is_reused_and_a_new_score_method_costs_no_ai(): void
    {
        $previous = $this->storedReport(current: true);
        $previous->forceFill(['readiness_score' => 1, 'readiness_score_methodology' => 1])->save();

        $report = app(ProspectReportService::class)->queue($this->search(), 'listing');

        $this->assertSame('completed', $report->status);
        $this->assertSame($previous->summary, $report->summary);
        $this->assertSame(ProfileReadinessScore::METHODOLOGY_VERSION, (int) $report->readiness_score_methodology);
        Queue::assertNothingPushed();
        Http::assertNothingSent();
    }

    public function test_a_changed_planner_version_outdates_only_the_growth_plan(): void
    {
        $report = $this->storedReport(current: true);
        $metadata = $report->source_metadata;
        $metadata['intelligence']['growth_plan']['version'] = 'planner-'.(GrowthActionPlanner::PROMPT_VERSION - 1);
        $report->source_metadata = $metadata;

        $this->assertSame(['growth_plan'], app(IntelligenceVersions::class)->outdatedStages($report));
    }

    public function test_when_reanalysis_cannot_run_the_previous_report_is_shown_and_labelled(): void
    {
        $previous = $this->storedReport();
        $queued = app(ProspectReportService::class)->queue($this->search(), 'listing');

        // No AI Brain prompts are active here, so the new analysis cannot complete.
        $report = app(ProspectReportService::class)->build($queued);

        $this->assertSame($queued->uuid, $report->uuid);
        $this->assertSame('completed', $report->status);
        $this->assertSame($previous->summary, $report->summary);
        $this->assertTrue($report->source_metadata['intelligence_outdated']);
        $this->assertStringContainsString('has not been analysed again', app(ProspectReportPresentation::class)->forReport($report)['freshness']['reuse_note']);
        Http::assertNothingSent();
    }

    public function test_unchanged_stages_keep_their_output_when_a_revision_is_built(): void
    {
        config(['profile_audit.internal_benchmark.runtime_ai_enabled' => false]);
        $service = app(ProspectReportService::class);
        $first = $service->replayIntelligence($this->storedReport());
        $first->forceFill(['analysis_status' => 'completed_with_ai', 'opportunities' => [['title' => 'Kept as written', 'field' => 'website', 'why_it_matters' => 'Kept.', 'observed' => 'Kept.']]])->save();

        $second = $service->replayIntelligence($first);

        $this->assertContains('prioritization', $second->source_metadata['reused_ai_stages']);
        $this->assertContains('growth_plan', $second->source_metadata['reused_ai_stages']);
        $this->assertSame('Kept as written', $second->opportunities[0]['title']);
        $this->assertNotSame($first->uuid, $second->uuid);
        Http::assertNothingSent();
    }

    public function test_a_revision_stays_the_same_when_the_code_changes_and_renews_when_the_evidence_does(): void
    {
        $report = $this->storedReport();
        $presentation = app(ProspectReportPresentation::class);
        $first = $presentation->forReport($report);

        config(['greplio-ai-manager.pricing_per_location_usd' => 150]);
        $later = $presentation->forReport($report->fresh());

        $this->assertSame($first['revision'], $later['revision']);
        $this->assertSame($first['ai_manager_price'], $later['ai_manager_price']);
        $this->assertSame($first['summary'], $later['summary']);

        $changed = $report->fresh();
        $changed->forceFill(['business_snapshot' => [...$changed->business_snapshot, 'review_count' => 42]])->save();
        $renewed = $presentation->forReport($changed);

        $this->assertNotSame($first['revision']['id'], $renewed['revision']['id']);
        $this->assertSame(150, $renewed['ai_manager_price']);
        Http::assertNothingSent();
    }

    public function test_a_kind_of_the_same_business_is_to_be_confirmed_not_unrelated(): void
    {
        $demand = app(QueryTaxonomy::class)->reassess([
            'rejected_candidates' => [
                ['keyword' => 'cocktail bar iasi', 'reason' => 'unrelated'],
                ['keyword' => 'tattoo bar iasi', 'reason' => 'unrelated'],
            ],
        ], ['category' => 'Bar'], 'Iași');

        $this->assertSame(['cocktail bar iasi'], array_column($demand['candidate_services'], 'keyword'));
        $this->assertSame(['tattoo bar iasi'], array_column($demand['rejected_candidates'], 'keyword'));
    }

    private function search(): ProspectSearch
    {
        return ProspectSearch::query()->create([
            'uuid' => (string) Str::uuid(),
            'query' => 'La Umbreluțe',
            'city' => 'Iași',
            'status' => 'completed',
            'anonymous_session_hash' => hash('sha256', (string) Str::uuid()),
            'candidates' => [['key' => 'listing', 'name' => 'La Umbreluțe', 'address' => 'Bulevardul Dacia, Iași', 'category' => 'Bar', 'place_id' => 'place-1']],
            'expires_at' => now()->addDay(),
        ]);
    }

    private function storedReport(bool $current = false): ProspectReport
    {
        $versions = app(IntelligenceVersions::class);
        $report = new ProspectReport;
        $report->forceFill([
            'uuid' => (string) Str::uuid(),
            'prospect_search_id' => $this->search()->getKey(),
            'listing_key' => 'listing',
            'place_id' => 'place-1',
            'business_name' => 'La Umbreluțe',
            'address' => 'Bulevardul Dacia, Iași',
            'category' => 'Bar',
            'audit_mode' => 'public',
            'status' => 'completed',
            'analysis_status' => 'completed_with_ai',
            'public_token_hash' => hash('sha256', Str::random(64)),
            'summary' => 'The stored analysis.',
            'observed_at' => now()->subHour(),
            'expires_at' => now()->addDays(10),
            'business_snapshot' => ['business_name' => 'La Umbreluțe', 'address' => 'Bulevardul Dacia, Iași', 'category' => 'Bar', 'rating' => 4.0, 'review_count' => 41],
            'search_demand' => ['language' => 'ro', 'country' => 'Romania', 'acquisition_keywords' => [['keyword' => 'bar iași', 'relevance' => 'relevant']]],
            'source_metadata' => $current
                ? ['intelligence' => collect(IntelligenceVersions::AI_STAGES)->mapWithKeys(fn (string $stage): array => [$stage => ['version' => $versions->version($stage), 'input' => 'x']])->all()]
                : [],
        ])->save();

        return $report;
    }
}
