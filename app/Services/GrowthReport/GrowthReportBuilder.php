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
use App\Services\ProfileOptimization\Score\Assessment\WebsiteIdentity;
use App\Services\ProfileOptimization\Score\ProfileScoreEvidence;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Process;
use InvalidArgumentException;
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

    public function build(ProspectReport $report, bool $resume = false): void
    {
        $this->once($report, fn () => $this->assessAndRender($report, $this->collector->collect($report, $resume)));
    }

    /** Applies the current rules to evidence already held. No search data or map points are bought. */
    public function reassess(ProspectReport $report): void
    {
        $this->once($report, function () use ($report): void {
            $evidence = $this->store->json($report, 'evidence.json');
            if (! isset($evidence['info'], $evidence['demand'])) {
                throw new InvalidArgumentException('No collected evidence is held for this report.');
            }
            // The stored judgement is kept, so the same evidence reads the same way each time.
            if (! isset($evidence['intent'])) {
                $evidence['intent'] = $this->collector->classify($report, $evidence);
                $this->store->put($report, 'evidence.json', $evidence);
            }
            $this->assessAndRender($report, GrowthReportCollector::measuredOnly($evidence));
        });
    }

    /** A second request while one is running would buy the same evidence twice. */
    private function once(ProspectReport $report, \Closure $work): void
    {
        $lock = Cache::lock('growth-build:'.$report->uuid, 1800);
        if (! $lock->get()) {
            throw new RuntimeException('This report is already being built.');
        }
        try {
            $work();
        } finally {
            // Access revoked while the build ran: what it wrote is removed again.
            if (ProspectReport::query()->whereKey($report->getKey())->whereNotNull('revoked_at')->exists()) {
                $this->store->forget($report);
            }
            $lock->release();
        }
    }

    private function assessAndRender(ProspectReport $report, array $evidence): void
    {
        $held = $evidence;
        $evidence = GrowthReportCollector::inTrade($evidence);
        ['result' => $result, 'ai' => $ai] = $this->assessor->assess($report, $evidence, function (array $tasks) use (&$evidence, $held, $report): void {
            // Failed measurements stay on record so a later build knows they were tried.
            $evidence['ai'] = $tasks;
            $this->store->put($report, 'evidence.json', [...$held, 'ai' => $tasks, 'scans' => [...(array) data_get($this->store->json($report, 'evidence.json'), 'scans', []), ...$held['scans']]]);
        });
        $this->store->put($report, 'snapshot.json', $this->snapshot($report, $evidence, $result, $ai));
        $this->render($report);
    }

    /** Renders the stored snapshot again. Buys nothing and calls no model. */
    public function render(ProspectReport $report): void
    {
        $snapshotRaw = $this->store->get($report, 'snapshot.json');
        $snapshot = $snapshotRaw === null ? [] : json_decode((string) $snapshotRaw, true, 512, JSON_THROW_ON_ERROR);
        if ((array) ($snapshot['scans'] ?? []) === []) {
            $this->store->put($report, 'report.html', $this->fallbackHtml($report, $snapshot));
            $this->store->put($report, 'evidence.html', $this->fallbackHtml($report, $snapshot));
            $this->store->put($report, 'consistency.json', ['violations' => []]);

            return;
        }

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
            throw new InvalidArgumentException('The report contradicts its own evidence: '.json_encode($violations));
        }
        $this->store->put($report, 'evidence.html', $pages['evidence']);
        $this->store->put($report, 'report.html', $pages['html']);
    }

    /** A sparse report without map coordinates still keeps its demand and findings visible. */
    private function fallbackHtml(ProspectReport $report, array $snapshot): string
    {
        $name = e((string) data_get($snapshot, 'report.listed_name', $report->business_name));
        $address = e((string) data_get($snapshot, 'report.address', $report->address));
        $city = e((string) data_get($snapshot, 'demand_meta.city', $report->search?->city ?? ''));

        return "<!doctype html><html lang=\"en\"><head><meta charset=\"utf-8\"><title>Business Growth Report — {$name}</title></head><body>"
            ."<h1>{$name}</h1><p>{$address}</p>"
            ."<p>Search demand was collected for {$city}. Google Maps positions were not sampled because no map coordinates were available for this listing.</p>"
            .'<p>This is an honest availability notice, not a claim of ranking or reach.</p></body></html>';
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
        $categories = implode(' ', $own);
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
            // Searches that were tried and could not be measured, never shown as absent.
            'unavailable' => array_values(array_filter(array_diff(array_keys((array) data_get($this->store->json($report, 'evidence.json'), 'scans', [])), array_keys($evidence['scans'])),
                fn (string $keyword): bool => ! GrowthReportCollector::offTrade($keyword, $categories))),
            'report' => ['name' => app(WebsiteIdentity::class)->friendlyName((string) $report->business_name, (array) ($evidence['web']['pages'] ?? [])), 'listed_name' => $report->business_name, 'address' => $facts['address'], 'phone' => $facts['phone'] ?? null, 'website' => $facts['website'] ?? null,
                'place_id' => $report->place_id, 'rating' => data_get($report->business_snapshot, 'rating'), 'reviews' => data_get($report->business_snapshot, 'review_count')],
            'own_categories' => $own,
            'direct_categories' => $seen->filter(fn (string $category): bool => $related->isDirectCompetitor($category, $own, $assessment->vertical($category), $vertical))->values()->all(),
            'sample_limit' => app(ReviewIntelligence::class)->sampleLimit($result['review_intelligence']),
            'demand' => app(SearchDemand::class)->distinct($rows, (string) $result['context']['city']),
            'demand_meta' => Arr::only($evidence['demand'], ['city', 'region', 'country', 'language', 'location_code', 'source', 'collected_at']),
            'terms' => (new GrowthPriorities)->terms($result['business']['vertical']),
            'publishable' => $publishable->publishable($drafted),
        ];
    }
}
