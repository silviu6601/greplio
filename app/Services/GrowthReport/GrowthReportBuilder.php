<?php

namespace App\Services\GrowthReport;

use App\Models\ProspectReport;
use App\Services\AiBrain\AiProviderRouter;
use App\Services\AiBrain\BudgetGuard;
use App\Services\AiBrain\PromptRegistryService;
use App\Services\ProfileOptimization\Score\Assessment\GrowthPriorities;
use App\Services\ProfileOptimization\Score\Assessment\ProfileAssessment;
use App\Services\ProfileOptimization\Score\Assessment\ProfileAssessmentAi;
use App\Services\ProfileOptimization\Score\Assessment\RelatedListings;
use App\Services\ProfileOptimization\Score\Assessment\ReportConsistency;
use App\Services\ProfileOptimization\Score\Assessment\ReviewIntelligence;
use App\Services\ProfileOptimization\Score\Assessment\SearchDemand;
use App\Services\ProfileOptimization\Score\ProfileScoreEvidence;
use Illuminate\Support\Facades\Process;
use RuntimeException;

/**
 * Builds the Business Growth Report of one prospect report: collect, assess, take one snapshot and
 * render the online page and the offline copy from that snapshot.
 */
class GrowthReportBuilder
{
    public function __construct(
        private readonly GrowthReportStore $store,
        private readonly GrowthReportCollector $collector,
        private readonly GrowthReportAssessor $assessor,
    ) {}

    public function build(ProspectReport $report): void
    {
        $evidence = $this->collector->collect($report);
        ['result' => $result, 'ai' => $ai] = $this->assessor->assess($report, $evidence, function (array $tasks) use (&$evidence, $report): void {
            $evidence['ai'] = $tasks;
            $this->store->put($report, 'evidence.json', $evidence);
        });
        $snapshot = $this->snapshot($report, $evidence, $result, $ai);
        $this->store->put($report, 'snapshot.json', $snapshot);
        $this->render($report);
    }

    /** Renders the stored snapshot again. Buys nothing and calls no model. */
    public function render(ProspectReport $report): void
    {
        $process = Process::path(base_path())->timeout(120)
            ->input((string) $this->store->get($report, 'snapshot.json'))
            ->run([config('growth_report.python'), '-I', resource_path('growth-report/render.py')]);
        if (! $process->successful()) {
            throw new RuntimeException('The report could not be rendered: '.mb_substr($process->errorOutput(), -600));
        }
        $pages = json_decode($process->output(), true, 512, JSON_THROW_ON_ERROR);
        $violations = app(ReportConsistency::class)->violations($pages['claims']['facts'], $pages['claims']['sections']);
        $this->store->put($report, 'consistency.json', ['violations' => $violations]);
        if ($violations !== []) {
            throw new RuntimeException('The report contradicts its own evidence: '.json_encode($violations));
        }
        $this->store->put($report, 'evidence.html', $pages['evidence']);
        $this->store->put($report, 'report.html', $pages['html']);
    }

    /**
     * Everything the page states, fixed at one moment.
     *
     * @return array<string, mixed>
     */
    private function snapshot(ProspectReport $report, array $evidence, array $result, array $ai): array
    {
        $assessment = app(ProfileAssessment::class);
        $facts = app(ProfileScoreEvidence::class)->factsFromReport($report);
        $info = (array) data_get($evidence, 'info.items.0.items.0', []);
        $own = array_values(array_filter([$info['category'] ?? $facts['category'], ...(array) ($info['additional_categories'] ?? [])]));
        $vertical = $assessment->vertical($own[0] ?? null);
        $seen = collect($evidence['scans'])->flatMap(fn (array $scan): array => array_column($scan['competitors'], 'category'))->map(strval(...))->unique()->values();
        $related = app(RelatedListings::class);
        $rows = array_values(array_filter($result['context']['demand'], fn (array $row): bool => in_array($row['group'], ['customer', 'price', 'confirm'], true) && ($row['volume'] !== null || $row['total'] !== null)));
        $drafted = collect($ai['description']['items'] ?? [])->first(fn (array $i): bool => mb_strlen($i['text']) > 80)['text'] ?? '';
        $publishable = new ProfileAssessmentAi(app(PromptRegistryService::class), app(AiProviderRouter::class), app(BudgetGuard::class));

        return [
            'std' => config('profile_assessment'),
            'score_cfg' => config('profile_score'),
            'checks' => $assessment->catalogue(),
            'result' => $result,
            'ai' => (object) $ai,
            'collected' => ['info' => $evidence['info'], 'reviews' => $evidence['reviews'] ?? (object) [], 'posts' => $evidence['posts'] ?? (object) []],
            'web' => (object) ($evidence['web'] ?? []),
            'scans' => $evidence['scans'],
            'report' => ['name' => $report->business_name, 'address' => $facts['address'], 'phone' => $facts['phone'] ?? null, 'website' => $facts['website'] ?? null,
                'place_id' => $report->place_id, 'rating' => data_get($report->business_snapshot, 'rating'), 'reviews' => data_get($report->business_snapshot, 'review_count')],
            'own_categories' => $own,
            'direct_categories' => $seen->filter(fn (string $category): bool => $related->isDirectCompetitor($category, $own, $assessment->vertical($category), $vertical))->values()->all(),
            'sample_limit' => app(ReviewIntelligence::class)->sampleLimit($result['review_intelligence']),
            'demand' => app(SearchDemand::class)->distinct($rows, (string) $result['context']['city']),
            'demand_meta' => ['city' => $evidence['demand']['city'], 'collected_at' => $evidence['demand']['collected_at']],
            'terms' => (new GrowthPriorities)->terms($result['business']['vertical']),
            'publishable' => $publishable->publishable($drafted),
        ];
    }
}
