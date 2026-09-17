<?php

namespace App\Console\Commands;

use App\Constants\ReportabilityAction;
use App\Constants\ReportabilityPolicyCategory;
use App\Constants\ReportabilityVerdict;
use App\Constants\ReviewReportabilityStatus;
use App\Models\ReportabilityIntelligenceAnalysis;
use App\Models\Review;
use App\Models\ReviewReportabilityAnalysis;
use App\Models\Tenant;
use App\Services\Greplio\Reportability\ReportabilityIntelligenceEngine;
use App\Services\Greplio\Reportability\ReportabilityPolicyPackService;
use App\Support\Greplio\Reportability\LegacyCandidateReasoner;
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
    {--policy-pack-version= : Frozen policy pack version the whole run must use (defaults to the active frozen pack)}
    {--purge-other-prompt-versions : Delete shadow rows written with an older prompt version before the run (shadow store only)}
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

        $policyPack = app(ReportabilityPolicyPackService::class);
        $requestedVersion = (string) ($this->option('policy-pack-version') ?? '');

        if ($requestedVersion !== '') {
            $frozen = $policyPack->pinned($requestedVersion);

            if ($frozen === null) {
                $this->error('Frozen policy pack not found: '.$requestedVersion);

                return self::FAILURE;
            }

            $policyPack->usePinnedVersion($frozen->version);
        }

        $activePack = $policyPack->pack();

        $this->info("Reportability intelligence vNext for tenant {$tenantId}: {$reviews->count()} eligible reviews (".ReportabilityIntelligenceEngine::PROMPT_VERSION.').');
        $this->line('POLICY_PACK_VERSION '.$activePack['version'].' · POLICY_PACK_HASH '.$activePack['hash']
            .' · REFRESHED_AT '.($activePack['refreshed_at'] ?? 'unknown')
            .' · frozen '.((bool) ($activePack['pinned'] ?? false) ? 'yes' : 'no'));

        if ((bool) $this->option('purge-other-prompt-versions')) {
            $purged = ReportabilityIntelligenceAnalysis::query()
                ->where('tenant_id', $tenantId)
                ->where('prompt_version', '!=', ReportabilityIntelligenceEngine::PROMPT_VERSION)
                ->delete();

            $this->line("Purged {$purged} shadow rows written with an older prompt version.");
        }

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
            ['review-evidence recommendations', (string) $summary['totals']['review_evidence_recommendations']],
            ['policy pack versions used', (string) count($summary['totals']['policy_pack_versions_used'])],
            ['grounding failures', (string) $summary['totals']['grounding_failures']],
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
            'review_evidence_recommendations' => 0,
            'current_candidates' => 0,
            'current_candidates_rejected' => 0,
            'new_candidates_found' => 0,
            'sensitive' => 0,
            'grounding_failures' => 0,
            'policy_category_distribution' => [],
            'policy_pack_versions_used' => [],
            'policy_pack_hashes_used' => [],
        ];

        $entries = [];
        $grounding = [];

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
            $totals['review_evidence_recommendations'] += $row->recommended_action === ReportabilityAction::REVIEW_EVIDENCE ? 1 : 0;
            $totals['sensitive'] += $row->sensitive ? 1 : 0;
            $totals['current_candidates'] += $currentSurfaced ? 1 : 0;
            $totals['current_candidates_rejected'] += ($currentSurfaced && ! $vnextSurfaced) ? 1 : 0;
            $totals['new_candidates_found'] += (! $currentSurfaced && $vnextSurfaced) ? 1 : 0;
            $totals['policy_pack_versions_used'][(string) $row->policy_pack_version] =
                ($totals['policy_pack_versions_used'][(string) $row->policy_pack_version] ?? 0) + 1;
            $totals['policy_pack_hashes_used'][(string) $row->policy_pack_hash] =
                ($totals['policy_pack_hashes_used'][(string) $row->policy_pack_hash] ?? 0) + 1;

            if ($row->policy_category !== null) {
                $totals['policy_category_distribution'][$row->policy_category] =
                    ($totals['policy_category_distribution'][$row->policy_category] ?? 0) + 1;
            }

            foreach ($this->groundingFindings($row, $review) as $finding) {
                $grounding[] = ['review_id' => (int) $reviewId, 'finding' => $finding];
            }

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
                    'matched_signals' => is_array($currentRow->matched_signals) ? $currentRow->matched_signals : [],
                    'surfaced' => $currentSurfaced,
                    'analysis_source' => data_get($currentRow->metadata, 'analysis_source'),
                    'suggested_category' => data_get($currentRow->metadata, 'suggested_report_category')
                        ?? data_get($currentRow->metadata, 'best_matching_google_category'),
                    'rejected_category' => data_get($currentRow->metadata, 'rejected_category'),
                    'category_match_strength' => data_get($currentRow->metadata, 'category_match_strength'),
                    'category_gate_passed' => data_get($currentRow->metadata, 'category_gate_passed'),
                    'category_gate_rejected' => data_get($currentRow->metadata, 'category_gate_rejected'),
                    'report_chance_score' => data_get($currentRow->metadata, 'report_chance_score'),
                    'rejected_category_reason' => data_get($currentRow->metadata, 'rejected_category_reason')
                        ?? data_get($currentRow->metadata, 'reportability_guardrail_reason'),
                ],
                'vnext' => [
                    'verdict' => $row->verdict,
                    'verdict_label' => ReportabilityLabel::verdict($row->verdict),
                    'policy_category' => $row->policy_category,
                    'policy_category_label' => $row->policy_category !== null
                        ? ReportabilityLabel::category($row->policy_category)
                        : null,
                    'policy_category_group' => data_get(ReportabilityPolicyCategory::definition($row->policy_category), 'group'),
                    'policy_category_description' => ReportabilityPolicyCategory::description($row->policy_category),
                    'official_policy_basis' => ReportabilityPolicyCategory::bases($row->policy_category),
                    'official_policy_source' => ReportabilityPolicyCategory::sourceUrl($row->policy_category),
                    'official_policy_anchor' => ReportabilityPolicyCategory::sourceAnchor($row->policy_category),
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

        arsort($totals['policy_category_distribution']);
        arsort($totals['policy_pack_versions_used']);
        arsort($totals['policy_pack_hashes_used']);
        $totals['grounding_failures'] = count($grounding);

        usort($entries, fn (array $a, array $b): int => $b['rating'] <=> $a['rating'] ?: $a['review_id'] <=> $b['review_id']);

        return [
            'generated_at' => Carbon::now()->toIso8601String(),
            'tenant_id' => $tenantId,
            'prompt_version' => ReportabilityIntelligenceEngine::PROMPT_VERSION,
            'policy' => [
                'version' => $policy['version'],
                'hash' => $policy['hash'] ?? null,
                'frozen' => (bool) ($policy['pinned'] ?? false),
                'refreshed_at' => $policy['refreshed_at'],
                'source_status' => $policy['source_status'],
                'sources' => $policy['sources'],
                'categories' => $policy['categories'],
                'retired_labels' => ReportabilityPolicyCategory::retiredLabels(),
            ],
            'totals' => $totals,
            'grounding' => $grounding,
            'entries' => $entries,
        ];
    }

    /**
     * Deterministic grounding audit of one stored answer: a REPORT/POSSIBLE
     * verdict needs an exact official category, and the customer-facing text
     * must never promise removal, leak provider/debug wording, or invent facts
     * that the review text does not contain.
     *
     * @return array<int, string>
     */
    private function groundingFindings(ReportabilityIntelligenceAnalysis $row, Review $review): array
    {
        $findings = [];
        $reportable = in_array($row->verdict, [ReportabilityVerdict::STRONG_CASE, ReportabilityVerdict::POSSIBLE_CASE], true);

        if ($reportable && ! ReportabilityPolicyCategory::isOfficial($row->policy_category)) {
            $findings[] = 'reportable_verdict_without_official_policy_category';
        }

        if ($row->recommended_action === ReportabilityAction::REPORT
            && ($row->verdict !== ReportabilityVerdict::STRONG_CASE || ! ReportabilityPolicyCategory::isOfficial($row->policy_category))) {
            $findings[] = 'report_action_without_strong_official_basis';
        }

        $customerText = mb_strtolower((string) $row->plain_reason.' '.(string) $row->customer_guidance.' '.implode(' ', (array) $row->evidence_from_review));

        if (preg_match('/\b(google will (definitely )?(remove|delete)|will be removed|guaranteed removal)\b/', $customerText) === 1) {
            $findings[] = 'removal_promised';
        }

        if (preg_match('/\b(dataforseo|openai|gpt-[0-9a-z\-]+|deepseek|prompt_version)\b/', $customerText) === 1) {
            $findings[] = 'provider_or_debug_wording_leaked';
        }

        if (preg_match('/\b(competitor|fake account|never visited|fabricated|paid review)\b/', $customerText) === 1
            && preg_match('/\b(competitor|fake account|never visited|fabricated|paid)\b/', mb_strtolower((string) $review->review_text)) !== 1) {
            $findings[] = 'invented_fact_not_in_review_text';
        }

        if ($row->verdict === ReportabilityVerdict::NOT_REPORTABLE && $row->policy_category !== null) {
            $findings[] = 'not_reportable_with_policy_category';
        }

        return $findings;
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
        $json = $outputDir.'/step27a1-shadow-'.$stamp.'.json';
        $md = $outputDir.'/step27a1-shadow-'.$stamp.'.md';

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
            '- POLICY_PACK_VERSION: '.$summary['policy']['version'],
            '- POLICY_PACK_HASH: '.($summary['policy']['hash'] ?? 'unknown'),
            '- REFRESHED_AT: '.($summary['policy']['refreshed_at'] ?? 'unknown'),
            '- policy pack frozen: '.($summary['policy']['frozen'] ? 'yes (immutable row)' : 'no (derived)'),
            '- source status: '.$summary['policy']['source_status'],
            '- reviews: '.$summary['totals']['reviews'].' · analyzed: '.$summary['totals']['analyzed']
                .' · failures: '.$summary['totals']['failures'],
            '- report recommendations: '.$summary['totals']['report_recommendations']
                .' · review-evidence recommendations: '.$summary['totals']['review_evidence_recommendations'],
            '- policy pack versions used: '.count($summary['totals']['policy_pack_versions_used'])
                .' · grounding failures: '.$summary['totals']['grounding_failures'],
            '',
            '## What the verdicts mean',
            '',
            '- NOT_REPORTABLE — the supplied content itself provides no credible policy basis (including a rating-only',
            '  review, which has no written content at all). This is the normal answer for bad experiences.',
            '- NOT_ENOUGH_EVIDENCE — there is a plausible policy concern, but the evidence supplied is genuinely',
            '  insufficient to support reporting. It is never used to populate a bucket.',
            '- POSSIBLE_CASE — the text contains a concrete signal of an exact Google policy problem and a human should',
            '  inspect the wording first (action REVIEW_EVIDENCE).',
            '- STRONG_CASE — the text itself shows a credible current policy problem with an exact category (action',
            '  REPORT). No REPORT is ever produced without an explicit official policy basis.',
            '',
            'Greplio never promises that Google will remove a review: reporting stays a human action.',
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

        $lines[] = '';
        $lines[] = '## Policy pack versions used by the corpus';
        $lines[] = '';

        if (($summary['totals']['policy_pack_versions_used'] ?? []) === []) {
            $lines[] = 'None.';
        }

        foreach ($summary['totals']['policy_pack_versions_used'] as $version => $count) {
            $lines[] = '- '.$version.' · '.$count.' rows';
        }

        $lines[] = '';
        $lines[] = '## POLICY_CATEGORY_DISTRIBUTION';
        $lines[] = '';

        if (($summary['totals']['policy_category_distribution'] ?? []) === []) {
            $lines[] = 'None — no review had a credible official policy basis.';
        }

        foreach ($summary['totals']['policy_category_distribution'] as $category => $count) {
            $lines[] = '- '.$category.' ('.ReportabilityPolicyCategory::label($category).') · '.$count;
        }

        $lines[] = '';
        $lines[] = '## Grounding failures';
        $lines[] = '';

        if (($summary['grounding'] ?? []) === []) {
            $lines[] = 'None.';
        }

        foreach ($summary['grounding'] as $finding) {
            $lines[] = '- Review '.$finding['review_id'].': '.$finding['finding'];
        }

        $sections = [
            'Strong cases' => fn (array $e): bool => $e['vnext']['verdict'] === ReportabilityVerdict::STRONG_CASE,
            'Possible cases' => fn (array $e): bool => $e['vnext']['verdict'] === ReportabilityVerdict::POSSIBLE_CASE,
            'Not enough evidence (plausible concern, insufficient evidence)' => fn (array $e): bool => $e['vnext']['verdict'] === ReportabilityVerdict::NOT_ENOUGH_EVIDENCE,
            'Human-review audit of every non-NOT_REPORTABLE result' => fn (array $e): bool => $e['vnext']['verdict'] !== ReportabilityVerdict::NOT_REPORTABLE,
            'Report recommendations' => fn (array $e): bool => $e['vnext']['recommended_action'] === ReportabilityAction::REPORT,
            'Review-evidence recommendations' => fn (array $e): bool => $e['vnext']['recommended_action'] === ReportabilityAction::REVIEW_EVIDENCE,
            'Review 214 (was STRONG_CASE / low-quality information)' => fn (array $e): bool => $e['review_id'] === 214,
            'Review 153 (was POSSIBLE_CASE / not helpful)' => fn (array $e): bool => $e['review_id'] === 153,
            'Legacy current candidates (disagreements)' => fn (array $e): bool => ($e['current']['surfaced'] ?? false) === true,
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
                $lines[] = '- OFFICIAL POLICY CATEGORY: '.($entry['vnext']['policy_category_label'] ?? 'none');

                foreach ((array) $entry['vnext']['official_policy_basis'] as $basis) {
                    $lines[] = '- EXACT POLICY BASIS: '.$basis;
                }

                if (($entry['vnext']['official_policy_source'] ?? null) !== null) {
                    $lines[] = '- POLICY SOURCE: '.$entry['vnext']['official_policy_source'].'#'.$entry['vnext']['official_policy_anchor'];
                }

                $lines[] = '- WHY: '.$entry['vnext']['plain_reason'];

                if ($entry['vnext']['evidence_from_review'] !== []) {
                    $lines[] = '- EVIDENCE FROM REVIEW: '.implode(' | ', $entry['vnext']['evidence_from_review']);
                }

                if ($entry['vnext']['missing_evidence'] !== []) {
                    $lines[] = '- MISSING EVIDENCE: '.implode(' | ', $entry['vnext']['missing_evidence']);
                }

                $lines[] = '- RECOMMENDED ACTION: '.$entry['vnext']['action_label'].' ('.$entry['vnext']['recommended_action'].')';
                $lines[] = '- PLAIN-LANGUAGE EXPLANATION: '.$entry['vnext']['customer_guidance'];

                if (($entry['current']['surfaced'] ?? false) === true) {
                    $legacy = LegacyCandidateReasoner::explain($entry);
                    $lines[] = '- LEGACY DISAGREEMENT: current '.($entry['current']['status'] ?? 'n/a')
                        .' · suggested category '.($entry['current']['suggested_category'] ?? 'none')
                        .' · vNext '.$entry['vnext']['verdict']
                        .' · reason '.$legacy['code'].' — '.$legacy['explanation'];
                }
            }
        }

        return implode("\n", $lines)."\n";
    }
}
