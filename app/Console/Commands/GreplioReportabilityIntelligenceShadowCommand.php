<?php

namespace App\Console\Commands;

use App\Constants\ReportabilityAction;
use App\Constants\ReportabilityVerdict;
use App\Constants\ReviewReportabilityStatus;
use App\Models\ReportabilityIntelligenceAnalysis;
use App\Models\Review;
use App\Models\ReviewReportabilityAnalysis;
use App\Models\Tenant;
use App\Services\Greplio\Reportability\ReportabilityIntelligenceEngine;
use App\Services\Greplio\Reportability\ReportabilityPolicyPackService;
use App\Support\Greplio\Reportability\ReportabilityLabel;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\File;

/**
 * Step 27A — shadow-run the canonical Reportability Intelligence engine over the
 * full eligible corpus and write a CURRENT vs VNEXT artifact for human review.
 *
 * Shadow only: it persists reportability_intelligence_analyses rows and never
 * touches review_reportability_analyses, reviews, report status or Google.
 */
#[Signature('greplio:reportability-intelligence:shadow
    {--tenant-id= : Tenant to analyze}
    {--all-reviews : Analyze every eligible review of the tenant}
    {--limit=0 : Max reviews (0 = all)}
    {--review-id= : Comma-separated review ids to (re)analyze (retries a failed subset)}
    {--shard= : Optional i/n review-id split for parallel runs}
    {--skip-analyzed : Reuse shadow rows that already match the current prompt version}
    {--from-store : Build the artifact from persisted shadow rows only (0 AI calls)}
    {--output= : Artifact directory}')]
#[Description('Shadow-run Reportability Intelligence (Step 27A) and write a CURRENT vs VNEXT artifact.')]
class GreplioReportabilityIntelligenceShadowCommand extends Command
{
    public function handle(ReportabilityIntelligenceEngine $engine): int
    {
        $tenantId = (int) $this->option('tenant-id');

        if ($tenantId <= 0) {
            $this->error('--tenant-id is required.');

            return self::FAILURE;
        }

        $tenant = Tenant::query()->find($tenantId);

        if ($tenant === null) {
            $this->error('Tenant not found: '.$tenantId);

            return self::FAILURE;
        }

        $reviews = $this->eligibleReviews($tenantId);
        $this->info("Reportability intelligence vNext for tenant {$tenantId}: {$reviews->count()} eligible reviews (".ReportabilityIntelligenceEngine::PROMPT_VERSION.').');

        if (! $this->option('from-store')) {
            $this->analyze($reviews, $engine);
        }

        $summary = $this->summary($tenantId, $reviews);
        $paths = $this->writeArtifact($tenantId, $summary);

        $this->table(['Key', 'Value'], [
            ['reviews', (string) $summary['totals']['reviews']],
            ['analyzed', (string) $summary['totals']['analyzed']],
            ['contract failures', (string) $summary['totals']['failures']],
            ['strong cases', (string) $summary['totals'][ReportabilityVerdict::STRONG_CASE]],
            ['possible cases', (string) $summary['totals'][ReportabilityVerdict::POSSIBLE_CASE]],
            ['not enough evidence', (string) $summary['totals'][ReportabilityVerdict::NOT_ENOUGH_EVIDENCE]],
            ['not reportable', (string) $summary['totals'][ReportabilityVerdict::NOT_REPORTABLE]],
            ['report recommendations', (string) $summary['totals']['report_recommendations']],
            ['current candidates rejected', (string) $summary['totals']['current_candidates_rejected']],
            ['new candidates found', (string) $summary['totals']['new_candidates_found']],
            ['artifact json', $paths['json']],
            ['artifact md', $paths['md']],
        ]);

        return self::SUCCESS;
    }

    /**
     * @return Collection<int, Review>
     */
    private function eligibleReviews(int $tenantId): Collection
    {
        $query = Review::query()
            ->where('tenant_id', $tenantId)
            ->whereNull('source_removed_at')
            ->orderBy('id');

        $shard = (string) ($this->option('shard') ?? '');

        if (preg_match('/^(\d+)\/(\d+)$/', $shard, $matches) === 1) {
            $index = max(1, (int) $matches[1]);
            $total = max(1, (int) $matches[2]);

            if ($index > $total) {
                $this->error('--shard index must be <= total.');

                return collect();
            }

            $query->whereRaw('(id % ?) = ?', [$total, $index - 1]);
        }

        $reviewIds = array_values(array_filter(array_map(
            fn (string $id): int => (int) trim($id),
            explode(',', (string) ($this->option('review-id') ?? '')),
        )));

        if ($reviewIds !== []) {
            $query->whereIn('id', $reviewIds);
        }

        $limit = (int) $this->option('limit');

        if ($limit > 0) {
            $query->limit($limit);
        }

        return $query->get();
    }

    /**
     * @param  Collection<int, Review>  $reviews
     */
    private function analyze(Collection $reviews, ReportabilityIntelligenceEngine $engine): void
    {
        $skipAnalyzed = (bool) $this->option('skip-analyzed');
        $bar = $this->output->createProgressBar($reviews->count());
        $skipped = 0;

        foreach ($reviews as $review) {
            if ($skipAnalyzed && ReportabilityIntelligenceAnalysis::query()
                ->where('review_id', $review->id)
                ->where('prompt_version', ReportabilityIntelligenceEngine::PROMPT_VERSION)
                ->where('contract_valid', true)
                ->exists()) {
                $skipped++;
                $bar->advance();

                continue;
            }

            $engine->analyze($review);
            $bar->advance();
        }

        $bar->finish();
        $this->newLine(2);

        if ($skipped > 0) {
            $this->line("Reused {$skipped} existing shadow analyses.");
        }
    }

    /**
     * @param  Collection<int, Review>  $reviews
     * @return array<string, mixed>
     */
    private function summary(int $tenantId, Collection $reviews): array
    {
        $rows = ReportabilityIntelligenceAnalysis::query()
            ->where('tenant_id', $tenantId)
            ->where('prompt_version', ReportabilityIntelligenceEngine::PROMPT_VERSION)
            ->get()
            ->keyBy('review_id');

        $current = ReviewReportabilityAnalysis::query()
            ->where('tenant_id', $tenantId)
            ->get()
            ->keyBy('review_id');

        $policy = app(ReportabilityPolicyPackService::class)->pack();

        $totals = [
            'reviews' => $reviews->count(),
            'analyzed' => $rows->count(),
            'failures' => $rows->where('contract_valid', false)->count(),
            ReportabilityVerdict::STRONG_CASE => 0,
            ReportabilityVerdict::POSSIBLE_CASE => 0,
            ReportabilityVerdict::NOT_ENOUGH_EVIDENCE => 0,
            ReportabilityVerdict::NOT_REPORTABLE => 0,
            'report_recommendations' => 0,
            'current_candidates' => 0,
            'current_candidates_rejected' => 0,
            'new_candidates_found' => 0,
            'sensitive' => 0,
        ];

        $entries = [];

        foreach ($rows as $reviewId => $row) {
            $review = $reviews->firstWhere('id', $reviewId) ?? Review::query()->find($reviewId);

            if ($review === null) {
                continue;
            }

            $currentRow = $current->get($reviewId);
            $currentSurfaced = $currentRow !== null
                && $currentRow->status !== null
                && ! in_array($currentRow->status, ['not_reportable', 'not_checked'], true);
            $vnextSurfaced = in_array($row->verdict, [ReportabilityVerdict::STRONG_CASE, ReportabilityVerdict::POSSIBLE_CASE], true);

            $totals[$row->verdict] = ($totals[$row->verdict] ?? 0) + 1;
            $totals['report_recommendations'] += $row->recommended_action === ReportabilityAction::REPORT ? 1 : 0;
            $totals['sensitive'] += $row->sensitive ? 1 : 0;
            $totals['current_candidates'] += $currentSurfaced ? 1 : 0;
            $totals['current_candidates_rejected'] += ($currentSurfaced && ! $vnextSurfaced) ? 1 : 0;
            $totals['new_candidates_found'] += (! $currentSurfaced && $vnextSurfaced) ? 1 : 0;

            $entries[] = [
                'review_id' => (int) $reviewId,
                'location_id' => (int) $review->location_id,
                'rating' => (int) $review->rating,
                'reviewer' => (string) $review->reviewer_name,
                'review_text' => mb_substr(trim((string) $review->review_text), 0, 600),
                'has_text' => filled($review->review_text),
                'current' => $currentRow === null ? null : [
                    'status' => (string) $currentRow->status,
                    'status_label' => ReviewReportabilityStatus::options()[$currentRow->status] ?? (string) $currentRow->status,
                    'category' => $currentRow->recommended_policy_category,
                    'confidence_score' => $currentRow->confidence_score,
                    'confidence_level' => $currentRow->confidence_level,
                    'reason' => (string) ($currentRow->recommended_google_reason ?? ''),
                    'evidence' => is_array($currentRow->evidence_snippets) ? $currentRow->evidence_snippets : [],
                    'surfaced' => $currentSurfaced,
                    'analysis_source' => data_get($currentRow->metadata, 'analysis_source'),
                ],
                'vnext' => [
                    'verdict' => $row->verdict,
                    'verdict_label' => ReportabilityLabel::verdict($row->verdict),
                    'policy_category' => $row->policy_category,
                    'policy_category_label' => $row->policy_category !== null
                        ? ReportabilityLabel::category($row->policy_category)
                        : null,
                    'plain_reason' => (string) $row->plain_reason,
                    'evidence_from_review' => is_array($row->evidence_from_review) ? $row->evidence_from_review : [],
                    'missing_evidence' => is_array($row->missing_evidence) ? $row->missing_evidence : [],
                    'recommended_action' => $row->recommended_action,
                    'action_label' => ReportabilityLabel::action($row->recommended_action),
                    'customer_guidance' => (string) $row->customer_guidance,
                    'sensitive' => (bool) $row->sensitive,
                    'contract_valid' => (bool) $row->contract_valid,
                    'failure_reason' => $row->failure_reason,
                    'provider' => $row->provider,
                    'model' => $row->model,
                    'input_tokens' => $row->input_tokens,
                    'output_tokens' => $row->output_tokens,
                    'latency_ms' => $row->latency_ms,
                    'surfaced' => $vnextSurfaced,
                ],
                'disagreement' => $currentSurfaced !== $vnextSurfaced,
            ];
        }

        usort($entries, fn (array $a, array $b): int => $b['rating'] <=> $a['rating'] ?: $a['review_id'] <=> $b['review_id']);

        return [
            'generated_at' => Carbon::now()->toIso8601String(),
            'tenant_id' => $tenantId,
            'prompt_version' => ReportabilityIntelligenceEngine::PROMPT_VERSION,
            'policy' => [
                'version' => $policy['version'],
                'refreshed_at' => $policy['refreshed_at'],
                'source_status' => $policy['source_status'],
                'sources' => $policy['sources'],
                'categories' => $policy['categories'],
            ],
            'totals' => $totals,
            'entries' => $entries,
        ];
    }

    /**
     * @param  array<string, mixed>  $summary
     * @return array{json: string, md: string}
     */
    private function writeArtifact(int $tenantId, array $summary): array
    {
        $outputDir = filled($this->option('output'))
            ? (string) $this->option('output')
            : storage_path('app/greplio/reportability-intelligence');

        File::ensureDirectoryExists($outputDir);

        $stamp = Carbon::now()->format('Ymd-His');
        $json = $outputDir.'/step27a-shadow-'.$stamp.'.json';
        $md = $outputDir.'/step27a-shadow-'.$stamp.'.md';

        File::put($json, (string) json_encode($summary, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        File::put($md, $this->markdown($summary));

        return ['json' => $json, 'md' => $md];
    }

    /**
     * @param  array<string, mixed>  $summary
     */
    private function markdown(array $summary): string
    {
        $lines = [
            '# Step 27A — Reportability Intelligence vNext (shadow)',
            '',
            '- generated_at: '.$summary['generated_at'],
            '- prompt version: '.$summary['prompt_version'],
            '- policy pack: '.$summary['policy']['version'].' ('.$summary['policy']['source_status'].')',
            '- reviews: '.$summary['totals']['reviews'].' · analyzed: '.$summary['totals']['analyzed']
                .' · failures: '.$summary['totals']['failures'],
            '',
            '## Verdicts',
            '',
            '| Verdict | Count |',
            '| --- | --- |',
        ];

        foreach ([
            ReportabilityVerdict::STRONG_CASE,
            ReportabilityVerdict::POSSIBLE_CASE,
            ReportabilityVerdict::NOT_ENOUGH_EVIDENCE,
            ReportabilityVerdict::NOT_REPORTABLE,
        ] as $verdict) {
            $lines[] = '| '.$verdict.' | '.(int) ($summary['totals'][$verdict] ?? 0).' |';
        }

        $sections = [
            'Strong cases' => fn (array $e): bool => $e['vnext']['verdict'] === ReportabilityVerdict::STRONG_CASE,
            'Possible cases' => fn (array $e): bool => $e['vnext']['verdict'] === ReportabilityVerdict::POSSIBLE_CASE,
            'Report recommendations' => fn (array $e): bool => $e['vnext']['recommended_action'] === ReportabilityAction::REPORT,
            'Current candidates vNext rejects' => fn (array $e): bool => ($e['current']['surfaced'] ?? false) === true && $e['vnext']['surfaced'] === false,
            'New candidates vNext finds' => fn (array $e): bool => ($e['current']['surfaced'] ?? false) === false && $e['vnext']['surfaced'] === true,
            'Sensitive cases' => fn (array $e): bool => $e['vnext']['sensitive'] === true,
            'Not enough evidence' => fn (array $e): bool => $e['vnext']['verdict'] === ReportabilityVerdict::NOT_ENOUGH_EVIDENCE,
            'Disagreements with the current engine' => fn (array $e): bool => $e['disagreement'] === true,
        ];

        foreach ($sections as $title => $filter) {
            $lines[] = '';
            $lines[] = '## '.$title;
            $lines[] = '';

            $matched = array_values(array_filter($summary['entries'], $filter));

            if ($matched === []) {
                $lines[] = 'None.';

                continue;
            }

            foreach ($matched as $entry) {
                $lines[] = '### Review '.$entry['review_id'].' · '.$entry['rating'].'★';
                $lines[] = '';
                $lines[] = 'Review: '.($entry['review_text'] !== '' ? $entry['review_text'] : '_(rating only)_');
                $lines[] = '';
                $current = $entry['current'] ?? null;
                $lines[] = '- CURRENT: '.($current === null
                    ? 'not analyzed'
                    : (string) $current['status']
                        .($current['category'] !== null ? ' · '.$current['category'] : '')
                        .($current['confidence_score'] !== null ? ' · score '.$current['confidence_score'] : ''));

                if (($entry['current']['reason'] ?? '') !== '') {
                    $lines[] = '- CURRENT REASON: '.$entry['current']['reason'];
                }

                $lines[] = '- VNEXT: '.$entry['vnext']['verdict'].' · '.$entry['vnext']['recommended_action']
                    .($entry['vnext']['policy_category'] !== null ? ' · '.$entry['vnext']['policy_category'] : '');
                $lines[] = '- WHY: '.$entry['vnext']['plain_reason'];

                if ($entry['vnext']['evidence_from_review'] !== []) {
                    $lines[] = '- EVIDENCE: '.implode(' | ', $entry['vnext']['evidence_from_review']);
                }

                if ($entry['vnext']['missing_evidence'] !== []) {
                    $lines[] = '- MISSING: '.implode(' | ', $entry['vnext']['missing_evidence']);
                }

                $lines[] = '- NEXT STEP: '.$entry['vnext']['customer_guidance'];
            }
        }

        return implode("\n", $lines)."\n";
    }
}
