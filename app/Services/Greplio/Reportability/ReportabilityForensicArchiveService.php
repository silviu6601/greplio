<?php

namespace App\Services\Greplio\Reportability;

use App\Constants\ReportabilityAction;
use App\Constants\ReportabilityPolicyCategory;
use App\Constants\ReportabilityVerdict;
use App\Models\ReportabilityIntelligenceAnalysis;
use App\Models\Review;
use App\Models\ReviewReportabilityAnalysis;
use App\Models\Tenant;
use App\Support\Greplio\Forensics\SecretScanPatterns;
use App\Support\Greplio\Reportability\LegacyCandidateReasoner;
use App\Support\Greplio\Reportability\ReportabilityLabel;
use App\Support\Greplio\Reportability\ReportabilityReportingGuide;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\File;
use ZipArchive;

/**
 * Step 27A — the single self-contained forensic package for the Reportability
 * Intelligence shadow run.
 *
 * Read-only: it reads the shadow store, the current reportability analyses and
 * the active policy pack, and writes one ZIP a human or another AI can review
 * without this repository. It never mutates a production decision.
 */
class ReportabilityForensicArchiveService
{
    public const ARCHIVE_NAME = 'greplio-reportability-step27b.zip';

    public const ROOT_DIR_NAME = 'greplio-reportability-step27b';

    public function __construct(
        private ReportabilityPolicyPackService $policyPack,
    ) {}

    /**
     * @return array{zip: string, root: string, sha256: string, size_bytes: int, zip_valid: bool, secret_scan: array{result: string, files_scanned: int, findings: array<int, string>}, prompt_version: string, metrics: array<string, mixed>}
     */
    public function build(Tenant $tenant, ?Carbon $asOf = null): array
    {
        $asOf ??= Carbon::now();
        $root = $this->rootPath();

        File::deleteDirectory($root);
        File::ensureDirectoryExists($root);

        $rows = ReportabilityIntelligenceAnalysis::query()
            ->where('tenant_id', $tenant->id)
            ->where('prompt_version', ReportabilityIntelligenceEngine::PROMPT_VERSION)
            ->orderBy('review_id')
            ->get();

        $current = ReviewReportabilityAnalysis::query()
            ->where('tenant_id', $tenant->id)
            ->get()
            ->keyBy('review_id');

        $reviews = Review::query()
            ->where('tenant_id', $tenant->id)
            ->whereNull('source_removed_at')
            ->get()
            ->keyBy('id');

        $pack = $this->policyPack->pack();
        $entries = $this->entries($rows, $current, $reviews);
        $metrics = $this->metrics($entries, $rows, $pack, $asOf);

        $this->writeReadme($root, $tenant, $metrics, $pack, $asOf);
        $this->writeManifest($root, $tenant, $metrics, $pack, $asOf);
        $this->writeCurrent($root, $current, $reviews);
        $this->writeVnext($root, $entries);
        $this->writePolicy($root, $pack, $asOf);
        $this->writeProduction($root, $tenant, $asOf);
        $this->writeCode($root);
        $this->writeMetrics($root, $metrics);

        $secretScan = $this->secretScan($root);
        File::put($root.'/secret-scan.json', (string) json_encode($secretScan, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        $this->writeSums($root);

        return $this->zip($root, $secretScan, $metrics);
    }

    public function archivePath(): string
    {
        $configured = config('services.greplio.reportability_archive_path');

        return is_string($configured) && $configured !== ''
            ? $configured
            : $this->baseDir().'/'.self::ARCHIVE_NAME;
    }

    public function baseDir(): string
    {
        $configured = config('services.greplio.reportability_archive_dir');

        return is_string($configured) && $configured !== ''
            ? $configured
            : storage_path('app/greplio/reportability-intelligence/private');
    }

    private function rootPath(): string
    {
        return $this->baseDir().'/'.self::ROOT_DIR_NAME;
    }

    /**
     * @param  Collection<int, ReportabilityIntelligenceAnalysis>  $rows
     * @param  Collection<int, ReviewReportabilityAnalysis>  $current
     * @param  Collection<int, Review>  $reviews
     * @return array<int, array<string, mixed>>
     */
    private function entries(Collection $rows, Collection $current, Collection $reviews): array
    {
        $entries = [];

        foreach ($rows as $row) {
            $review = $reviews->get($row->review_id);

            if ($review === null) {
                continue;
            }

            $currentRow = $current->get($row->review_id);
            $currentSurfaced = $currentRow !== null && ! in_array($currentRow->status, ['not_reportable', 'not_checked'], true);
            $vnextSurfaced = in_array($row->verdict, [ReportabilityVerdict::STRONG_CASE, ReportabilityVerdict::POSSIBLE_CASE], true);

            $entries[] = [
                'review_id' => (int) $row->review_id,
                'location_id' => (int) $row->location_id,
                'rating' => (int) $review->rating,
                'reviewer' => (string) $review->reviewer_name,
                'review_text' => mb_substr(trim((string) $review->review_text), 0, 4000),
                'has_text' => filled($review->review_text),
                'reviewed_at' => self::iso($review->reviewed_at),
                'current' => $currentRow === null ? null : [
                    'status' => (string) $currentRow->status,
                    'category' => $currentRow->recommended_policy_category,
                    'confidence_score' => $currentRow->confidence_score,
                    'confidence_level' => $currentRow->confidence_level,
                    'reason' => (string) ($currentRow->recommended_google_reason ?? ''),
                    'evidence' => is_array($currentRow->evidence_snippets) ? $currentRow->evidence_snippets : [],
                    'matched_signals' => is_array($currentRow->matched_signals) ? $currentRow->matched_signals : [],
                    'surfaced' => $currentSurfaced,
                    'report_status' => (string) $currentRow->report_status,
                    'analysis_source' => data_get($currentRow->metadata, 'analysis_source'),
                    'suggested_category' => data_get($currentRow->metadata, 'suggested_report_category')
                        ?? data_get($currentRow->metadata, 'best_matching_google_category'),
                    'rejected_category' => data_get($currentRow->metadata, 'rejected_category'),
                    'category_match_strength' => data_get($currentRow->metadata, 'category_match_strength'),
                    'category_gate_passed' => data_get($currentRow->metadata, 'category_gate_passed'),
                    'category_gate_rejected' => data_get($currentRow->metadata, 'category_gate_rejected'),
                    'rejected_category_reason' => data_get($currentRow->metadata, 'rejected_category_reason')
                        ?? data_get($currentRow->metadata, 'reportability_guardrail_reason'),
                    'report_chance_score' => data_get($currentRow->metadata, 'report_chance_score'),
                ],
                'vnext' => [
                    'verdict' => (string) $row->verdict,
                    'verdict_label' => ReportabilityLabel::verdict($row->verdict),
                    'policy_category' => $row->policy_category,
                    'policy_category_label' => $row->policy_category !== null ? ReportabilityLabel::category($row->policy_category) : null,
                    'policy_category_group' => data_get(ReportabilityPolicyCategory::definition($row->policy_category), 'group'),
                    'policy_category_description' => ReportabilityPolicyCategory::description($row->policy_category),
                    'official_policy_basis' => ReportabilityPolicyCategory::bases($row->policy_category),
                    'official_policy_source' => ReportabilityPolicyCategory::sourceUrl($row->policy_category),
                    'official_policy_anchor' => ReportabilityPolicyCategory::sourceAnchor($row->policy_category),
                    'plain_reason' => (string) $row->plain_reason,
                    'evidence_from_review' => is_array($row->evidence_from_review) ? $row->evidence_from_review : [],
                    'missing_evidence' => is_array($row->missing_evidence) ? $row->missing_evidence : [],
                    'recommended_action' => (string) $row->recommended_action,
                    'action_label' => ReportabilityLabel::action($row->recommended_action),
                    'customer_guidance' => (string) $row->customer_guidance,
                    'sensitive' => (bool) $row->sensitive,
                    'contract_valid' => (bool) $row->contract_valid,
                    'failure_reason' => $row->failure_reason,
                    'surfaced' => $vnextSurfaced,
                    'provider' => $row->provider,
                    'model' => $row->model,
                    'input_tokens' => $row->input_tokens,
                    'output_tokens' => $row->output_tokens,
                    'latency_ms' => $row->latency_ms,
                    'policy_pack_version' => $row->policy_pack_version,
                    'policy_pack_hash' => $row->policy_pack_hash,
                ],
                'disagreement' => $currentSurfaced !== $vnextSurfaced,
            ];
        }

        foreach ($entries as $index => $entry) {
            if (($entry['current']['surfaced'] ?? false) === true) {
                $entries[$index]['legacy_reason'] = LegacyCandidateReasoner::explain($entry);
            }
        }

        return $entries;
    }

    /**
     * @param  array<int, array<string, mixed>>  $entries
     * @param  Collection<int, ReportabilityIntelligenceAnalysis>  $rows
     * @param  array<string, mixed>  $pack
     * @return array<string, mixed>
     */
    private function metrics(array $entries, Collection $rows, array $pack, Carbon $asOf): array
    {
        $verdicts = [];
        $actions = [];
        $categories = [];
        $statuses = [];
        $disagreements = 0;
        $rejected = 0;
        $newCandidates = 0;
        $sensitive = 0;
        $reviewEvidenceRecommendations = 0;
        $legacyPatterns = [];
        $groundingFailures = [];

        foreach ($entries as $entry) {
            $verdicts[$entry['vnext']['verdict']] = ($verdicts[$entry['vnext']['verdict']] ?? 0) + 1;
            $actions[$entry['vnext']['recommended_action']] = ($actions[$entry['vnext']['recommended_action']] ?? 0) + 1;

            if ($entry['vnext']['policy_category'] !== null) {
                $categories[$entry['vnext']['policy_category']] = ($categories[$entry['vnext']['policy_category']] ?? 0) + 1;
            }

            $status = (string) ($entry['current']['status'] ?? 'not_analyzed');
            $statuses[$status] = ($statuses[$status] ?? 0) + 1;
            $disagreements += $entry['disagreement'] ? 1 : 0;
            $rejected += (($entry['current']['surfaced'] ?? false) === true && $entry['vnext']['surfaced'] === false) ? 1 : 0;
            $newCandidates += (($entry['current']['surfaced'] ?? false) === false && $entry['vnext']['surfaced'] === true) ? 1 : 0;
            $sensitive += $entry['vnext']['sensitive'] ? 1 : 0;
            $reviewEvidenceRecommendations += $entry['vnext']['recommended_action'] === ReportabilityAction::REVIEW_EVIDENCE ? 1 : 0;

            if (isset($entry['legacy_reason'])) {
                $pattern = (string) $entry['legacy_reason']['code'];
                $legacyPatterns[$pattern] = ($legacyPatterns[$pattern] ?? 0) + 1;
            }

            foreach ($this->groundingFindings($entry) as $finding) {
                $groundingFailures[] = ['review_id' => $entry['review_id'], 'finding' => $finding];
            }
        }

        ksort($verdicts);
        ksort($actions);
        arsort($categories);
        arsort($statuses);
        arsort($legacyPatterns);

        $latencies = $rows->pluck('latency_ms')->filter()->map(fn ($value): int => (int) $value)->values();
        $inputTokens = (int) $rows->sum('input_tokens');
        $outputTokens = (int) $rows->sum('output_tokens');

        return [
            'as_of' => $asOf->toDateString(),
            'total_reviews' => count($entries),
            'total_analyzed' => $rows->count(),
            'contract_failures' => $rows->where('contract_valid', false)->count(),
            'verdicts' => $verdicts,
            'actions' => $actions,
            'categories' => $categories,
            'current_status_distribution' => $statuses,
            'disagreements' => $disagreements,
            'current_candidates_rejected' => $rejected,
            'new_candidates_found' => $newCandidates,
            'sensitive' => $sensitive,
            'report_recommendations' => $actions[ReportabilityAction::REPORT] ?? 0,
            'review_evidence_recommendations' => $reviewEvidenceRecommendations,
            'legacy_candidate_patterns' => $legacyPatterns,
            'grounding_failures' => count($groundingFailures),
            'grounding' => $groundingFailures,
            'tokens' => ['input' => $inputTokens, 'output' => $outputTokens],
            'latency_ms' => [
                'mean' => $latencies->isEmpty() ? null : (int) round($latencies->avg()),
                'min' => $latencies->isEmpty() ? null : (int) $latencies->min(),
                'max' => $latencies->isEmpty() ? null : (int) $latencies->max(),
            ],
            'policy_pack_versions_used' => $rows
                ->groupBy('policy_pack_version')
                ->map(fn ($group): int => $group->count())
                ->sortDesc()
                ->all(),
            'policy' => [
                'version' => $pack['version'],
                'hash' => $pack['hash'] ?? null,
                'frozen' => (bool) ($pack['pinned'] ?? false),
                'refreshed_at' => $pack['refreshed_at'],
                'source_status' => $pack['source_status'],
                'sources' => count((array) $pack['sources']),
                'categories' => array_map(fn (array $category): string => $category['code'], (array) $pack['categories']),
                'retired_labels' => ReportabilityPolicyCategory::retiredLabels(),
            ],
            'policy_pack_hashes_used' => $rows
                ->groupBy('policy_pack_hash')
                ->map(fn ($group): int => $group->count())
                ->sortDesc()
                ->all(),
            'single_policy_pack_version_used' => $rows->pluck('policy_pack_version')->filter()->unique()->count() === 1
                && $rows->pluck('policy_pack_hash')->filter()->unique()->count() === 1,
        ];
    }

    /**
     * Deterministic grounding audit of one stored answer (mirrors the shadow
     * command): every REPORT needs an exact official category and no
     * customer-facing text may promise removal, leak provider wording or invent
     * facts the review does not contain.
     *
     * @param  array<string, mixed>  $entry
     * @return array<int, string>
     */
    private function groundingFindings(array $entry): array
    {
        $vnext = (array) $entry['vnext'];
        $category = $vnext['policy_category'] ?? null;
        $reviewText = mb_strtolower((string) ($entry['review_text'] ?? ''));
        $findings = [];

        if (in_array($vnext['verdict'] ?? null, [ReportabilityVerdict::STRONG_CASE, ReportabilityVerdict::POSSIBLE_CASE], true)
            && ! ReportabilityPolicyCategory::isOfficial($category)) {
            $findings[] = 'reportable_verdict_without_official_policy_category';
        }

        if (($vnext['recommended_action'] ?? null) === ReportabilityAction::REPORT
            && (($vnext['verdict'] ?? null) !== ReportabilityVerdict::STRONG_CASE || ! ReportabilityPolicyCategory::isOfficial($category))) {
            $findings[] = 'report_action_without_strong_official_basis';
        }

        $customerText = mb_strtolower(
            (string) ($vnext['plain_reason'] ?? '').' '
            .(string) ($vnext['customer_guidance'] ?? '').' '
            .implode(' ', (array) ($vnext['evidence_from_review'] ?? [])),
        );

        if (preg_match('/\b(google will (definitely )?(remove|delete)|will be removed|guaranteed removal)\b/', $customerText) === 1) {
            $findings[] = 'removal_promised';
        }

        if (preg_match('/\b(dataforseo|openai|gpt-[0-9a-z\-]+|deepseek|prompt_version)\b/', $customerText) === 1) {
            $findings[] = 'provider_or_debug_wording_leaked';
        }

        if (preg_match('/\b(competitor|fake account|never visited|fabricated|paid review)\b/', $customerText) === 1
            && preg_match('/\b(competitor|fake account|never visited|fabricated|paid)\b/', $reviewText) !== 1) {
            $findings[] = 'invented_fact_not_in_review_text';
        }

        if (($vnext['verdict'] ?? null) === ReportabilityVerdict::NOT_REPORTABLE && $category !== null) {
            $findings[] = 'not_reportable_with_policy_category';
        }

        return $findings;
    }

    /**
     * @param  array<string, mixed>  $metrics
     * @param  array<string, mixed>  $pack
     */
    private function writeReadme(string $root, Tenant $tenant, array $metrics, array $pack, Carbon $asOf): void
    {
        $lines = [
            '# Greplio Step 27A.1 — Reportability Intelligence vNext (shadow, calibrated)',
            '',
            'Self-contained forensic package. Everything here is read-only evidence: no production',
            'reportability decision, review, or Google state was changed by this run.',
            '',
            '## Scope',
            '',
            '- Tenant: `'.$tenant->uuid.'` (id '.$tenant->id.')',
            '- Generated: '.$asOf->toIso8601String(),
            '- Prompt: `'.ReportabilityIntelligenceEngine::PROMPT_VERSION.'`',
            '- Policy pack: `'.$pack['version'].'` ('.$pack['source_status'].')',
            '- Policy pack hash: `'.($pack['hash'] ?? 'unknown').'`',
            '- Policy pack frozen: '.((bool) ($pack['pinned'] ?? false) ? 'yes (immutable snapshot row)' : 'no (derived pack)'),
            '- Policy pack refreshed at: '.($pack['refreshed_at'] ?? 'unknown'),
            '- Reviews analyzed: '.$metrics['total_analyzed'].' of '.$metrics['total_reviews'],
            '',
            '## How to read it',
            '',
            '- `current/` — what the production Reportable Reviews pipeline surfaces today.',
            '- `vnext/` — the shadow verdict for every review, plus the human-review sets.',
            '- `policy/` — the structured official policy pack, its sources and the prompt used.',
            '- `production/` — the Step 27B production wiring, the human reporting capability and the browser QA evidence.',
            '- `code/` — the engine, taxonomy, command and tests that produced this package.',
            '- `metrics/` — distributions, disagreements, tokens and latency.',
            '',
            '## Verdict semantics (fixed by Step 27A.1)',
            '',
            '- NOT_REPORTABLE — the supplied content itself provides no credible policy basis. A rating-only review',
            '  (no written text) belongs here: there is simply no content that could violate a policy.',
            '- NOT_ENOUGH_EVIDENCE — a plausible policy concern exists, but the evidence supplied is genuinely',
            '  insufficient to support reporting. It is not a bucket to fill.',
            '- POSSIBLE_CASE — a concrete signal of an exact Google policy problem; a human must inspect the wording.',
            '- STRONG_CASE — the review text itself shows a credible current policy problem with an exact category.',
            '',
            'Customer guidance is conservative: REPORT means a credible explicit policy basis exists, REVIEW_EVIDENCE',
            'means a human should check the evidence first, DO_NOT_REPORT means there is no credible policy basis.',
            'Greplio never implies that Google will remove the review.',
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
            $lines[] = '| '.$verdict.' | '.(int) ($metrics['verdicts'][$verdict] ?? 0).' |';
        }

        $lines = array_merge($lines, [
            '',
            'Current candidates rejected by vNext: '.$metrics['current_candidates_rejected'],
            'New candidates found by vNext: '.$metrics['new_candidates_found'],
            'Report recommendations: '.$metrics['report_recommendations'],
            'Review-evidence recommendations: '.$metrics['review_evidence_recommendations'],
            'Grounding failures: '.$metrics['grounding_failures'],
            'Policy pack versions used: '.implode(', ', array_map(
                fn (string $version, int $count): string => $version.' ('.$count.')',
                array_keys((array) $metrics['policy_pack_versions_used']),
                array_values((array) $metrics['policy_pack_versions_used']),
            )),
            'Contract failures: '.$metrics['contract_failures'],
            '',
            'No numeric confidence score is used as a customer-facing decision, and no file in this',
            'package contains credentials or raw environment values.',
        ]);

        File::put($root.'/README.md', implode("\n", $lines)."\n");
    }

    /**
     * @param  array<string, mixed>  $metrics
     * @param  array<string, mixed>  $pack
     */
    private function writeManifest(string $root, Tenant $tenant, array $metrics, array $pack, Carbon $asOf): void
    {
        File::put($root.'/MANIFEST.json', (string) json_encode([
            'step' => '27B',
            'generated_at' => $asOf->toIso8601String(),
            'tenant_id' => $tenant->id,
            'tenant_uuid' => $tenant->uuid,
            'prompt_version' => ReportabilityIntelligenceEngine::PROMPT_VERSION,
            'policy_pack_version' => $pack['version'],
            'policy_pack_hash' => $pack['hash'] ?? null,
            'policy_pack_refreshed_at' => $pack['refreshed_at'],
            'policy_pack_frozen' => (bool) ($pack['pinned'] ?? false),
            'policy_pack_versions_used' => $metrics['policy_pack_versions_used'],
            'policy_taxonomy' => array_keys(ReportabilityPolicyCategory::definitions()),
            'retired_taxonomy_labels' => array_map(
                fn (array $retired): string => $retired['retired'],
                ReportabilityPolicyCategory::retiredLabels(),
            ),
            'metrics' => $metrics,
            'production_behaviour_changed' => false,
            'real_google_report_actions' => 0,
            'real_google_writes' => 0,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    /**
     * @param  Collection<int, ReviewReportabilityAnalysis>  $current
     * @param  Collection<int, Review>  $reviews
     */
    private function writeCurrent(string $root, Collection $current, Collection $reviews): void
    {
        File::ensureDirectoryExists($root.'/current');

        File::put($root.'/current/current-pipeline.md', implode("\n", [
            '# Current Reportable Reviews pipeline (as shipped)',
            '',
            '- Eligibility: `ReviewReportabilityService::shouldAnalyzeByDefault()` — rating at or below the',
            '  configured approval threshold (default 3), plus any review carrying a strong policy signal.',
            '- Analyzer: `OpenAiReviewReportabilityAnalyzer` (legacy direct provider call, OpenAI Responses API)',
            '  with the deterministic keyword analyzer (`DeterministicReviewReportabilityAnalyzer`) as fallback.',
            '- Post-check: `GoogleReviewCategoryGate` validates the proposed Google report category against the',
            '  review text (private information, low-quality information, profanity, bullying, hate speech, harm).',
            '- Policy source: `GoogleReviewPolicySourceService` snapshot (bundled pack + optional cached refresh).',
            '- States: `ReviewReportabilityStatus` — not_checked, likely_reportable, possibly_reportable,',
            '  insufficient_evidence, unlikely_reportable, not_reportable, needs_human_review.',
            '- Persistence: `review_reportability_analyses` (+ `review_reportability_events` for the audit trail),',
            '  including `report_status` / `manually_reported_at` for human reporting tracking.',
            '- UI: `ReviewReportabilityAnalyses` Filament resource (surfaces likely_reportable,',
            '  possibly_reportable, needs_human_review and insufficient_evidence).',
            '',
            'The vNext engine in this package does not read or write any of these rows.',
        ])."\n");

        $rows = [];

        foreach ($current as $row) {
            $review = $reviews->get($row->review_id);
            $rows[] = [
                'review_id' => (int) $row->review_id,
                'rating' => (int) $row->rating,
                'status' => (string) $row->status,
                'category' => $row->recommended_policy_category,
                'confidence_score' => $row->confidence_score,
                'confidence_level' => $row->confidence_level,
                'reason' => (string) ($row->recommended_google_reason ?? ''),
                'evidence' => is_array($row->evidence_snippets) ? $row->evidence_snippets : [],
                'report_status' => (string) $row->report_status,
                'manually_reported_at' => self::iso($row->manually_reported_at),
                'review_text' => mb_substr(trim((string) $review?->review_text), 0, 400),
            ];
        }

        File::put($root.'/current/current-candidates.json', (string) json_encode([
            'surfaced_statuses' => ['likely_reportable', 'possibly_reportable', 'needs_human_review', 'insufficient_evidence'],
            'rows' => $rows,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    /**
     * @param  array<int, array<string, mixed>>  $entries
     */
    private function writeVnext(string $root, array $entries): void
    {
        File::ensureDirectoryExists($root.'/vnext');

        File::put($root.'/vnext/all-reviews-vnext.json', (string) json_encode([
            'entries' => $entries,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

        $csv = [
            'review_id,rating,has_text,current_status,vnext_verdict,vnext_category,vnext_action,sensitive,disagreement,plain_reason',
        ];

        foreach ($entries as $entry) {
            $csv[] = implode(',', array_map(fn ($value): string => '"'.str_replace('"', '""', (string) $value).'"', [
                $entry['review_id'],
                $entry['rating'],
                $entry['has_text'] ? 'yes' : 'no',
                $entry['current']['status'] ?? 'not_analyzed',
                $entry['vnext']['verdict'],
                $entry['vnext']['policy_category'] ?? '',
                $entry['vnext']['recommended_action'],
                $entry['vnext']['sensitive'] ? 'yes' : 'no',
                $entry['disagreement'] ? 'yes' : 'no',
                $entry['vnext']['plain_reason'],
            ]));
        }

        File::put($root.'/vnext/all-reviews-vnext.csv', implode("\n", $csv)."\n");

        $sections = [
            'strong-cases.md' => 'Strong cases',
            'possible-cases.md' => 'Possible cases',
            'non-not-reportable-audit.md' => 'Human-review audit of every non-NOT_REPORTABLE result',
            'rejected-current-candidates.md' => 'Current candidates vNext rejects',
            'new-candidates.md' => 'New candidates found by vNext',
            'insufficient-evidence.md' => 'Not enough evidence',
            'sensitive-cases.md' => 'Sensitive cases',
            'report-recommendations.md' => 'Recommendations to report',
            'review-evidence-recommendations.md' => 'Recommendations to review the evidence first',
        ];

        foreach ($sections as $file => $title) {
            File::put($root.'/vnext/'.$file, $this->section($title, $entries, $file));
        }

        File::put($root.'/vnext/current-vs-vnext.md', $this->comparison($entries));
        File::put($root.'/vnext/review-214-and-153.md', $this->calibrationDetail($entries, [214, 153]));
        $this->writeLegacyCandidates($root, $entries);
    }

    /**
     * @param  array<int, array<string, mixed>>  $entries
     */
    private function section(string $title, array $entries, string $file): string
    {
        $matched = array_values(array_filter($entries, fn (array $entry): bool => match ($file) {
            'strong-cases.md' => $entry['vnext']['verdict'] === ReportabilityVerdict::STRONG_CASE,
            'possible-cases.md' => $entry['vnext']['verdict'] === ReportabilityVerdict::POSSIBLE_CASE,
            'non-not-reportable-audit.md' => $entry['vnext']['verdict'] !== ReportabilityVerdict::NOT_REPORTABLE,
            'rejected-current-candidates.md' => ($entry['current']['surfaced'] ?? false) === true && $entry['vnext']['surfaced'] === false,
            'new-candidates.md' => ($entry['current']['surfaced'] ?? false) === false && $entry['vnext']['surfaced'] === true,
            'insufficient-evidence.md' => $entry['vnext']['verdict'] === ReportabilityVerdict::NOT_ENOUGH_EVIDENCE,
            'sensitive-cases.md' => $entry['vnext']['sensitive'] === true,
            'report-recommendations.md' => $entry['vnext']['recommended_action'] === ReportabilityAction::REPORT,
            'review-evidence-recommendations.md' => $entry['vnext']['recommended_action'] === ReportabilityAction::REVIEW_EVIDENCE,
            default => false,
        }));

        $lines = ['# '.$title, '', 'Records: '.count($matched), ''];

        if ($matched === []) {
            $lines[] = 'None.';

            return implode("\n", $lines)."\n";
        }

        foreach ($matched as $entry) {
            $lines[] = '## Review '.$entry['review_id'].' · '.$entry['rating'].'★';
            $lines[] = '';
            $lines[] = 'Review: '.($entry['review_text'] !== '' ? $entry['review_text'] : '_(rating only — no review text)_');
            $lines[] = '';
            $lines[] = '- CURRENT: '.($entry['current']['status'] ?? 'not analyzed')
                .' · category '.($entry['current']['category'] ?? 'none')
                .' · score '.($entry['current']['confidence_score'] ?? '-');
            $lines[] = '- CURRENT REASON: '.(($entry['current']['reason'] ?? '') !== '' ? $entry['current']['reason'] : '—');
            $lines[] = '- VNEXT: '.$entry['vnext']['verdict'].' · '.($entry['vnext']['policy_category_label'] ?? 'no category')
                .' · '.$entry['vnext']['action_label'];
            $lines[] = '- OFFICIAL POLICY CATEGORY: '.($entry['vnext']['policy_category'] ?? 'none')
                .' ('.$entry['vnext']['policy_category_label'].')';

            foreach ((array) $entry['vnext']['official_policy_basis'] as $basis) {
                $lines[] = '- EXACT POLICY BASIS: '.$basis;
            }

            if (($entry['vnext']['official_policy_source'] ?? null) !== null) {
                $lines[] = '- POLICY SOURCE: '.$entry['vnext']['official_policy_source'].'#'.$entry['vnext']['official_policy_anchor'];
            }

            $lines[] = '- WHY: '.$entry['vnext']['plain_reason'];

            if ($entry['vnext']['evidence_from_review'] !== []) {
                $lines[] = '- EVIDENCE FROM THE REVIEW: '.implode(' | ', $entry['vnext']['evidence_from_review']);
            }

            if ($entry['vnext']['missing_evidence'] !== []) {
                $lines[] = '- MISSING EVIDENCE: '.implode(' | ', $entry['vnext']['missing_evidence']);
            }

            $lines[] = '- NEXT STEP: '.$entry['vnext']['customer_guidance'];
            $lines[] = '- SENSITIVE: '.($entry['vnext']['sensitive'] ? 'yes' : 'no');
            $lines[] = '';
        }

        return implode("\n", $lines)."\n";
    }

    /**
     * @param  array<int, array<string, mixed>>  $entries
     */
    private function comparison(array $entries): string
    {
        $lines = [
            '# Current vs vNext (reportability)',
            '',
            '| Review | Rating | Current status | Current category | vNext verdict | vNext category | vNext action | Agreement |',
            '| --- | --- | --- | --- | --- | --- | --- | --- |',
        ];

        foreach ($entries as $entry) {
            $lines[] = '| '.$entry['review_id'].' | '.$entry['rating'].' | '
                .(string) ($entry['current']['status'] ?? 'not analyzed').' | '
                .(string) ($entry['current']['category'] ?? '—').' | '
                .$entry['vnext']['verdict'].' | '
                .(string) ($entry['vnext']['policy_category'] ?? '—').' | '
                .$entry['vnext']['recommended_action'].' | '
                .($entry['disagreement'] ? 'DISAGREE' : 'agree').' |';
        }

        return implode("\n", $lines)."\n";
    }

    /**
     * @param  array<int, array<string, mixed>>  $entries
     */
    private function writeLegacyCandidates(string $root, array $entries): void
    {
        File::ensureDirectoryExists($root.'/legacy');

        $candidates = array_values(array_filter($entries, fn (array $entry): bool => ($entry['current']['surfaced'] ?? false) === true));
        /*
         * Step 27A saw the "credit card" keyword push a positive review into a
         * personal-information signal. List every positive review with that
         * wording so the pattern stays auditable (the stored row no longer
         * carries the rejected keyword hit).
         */
        $keywordFalsePositives = array_values(array_filter(
            $entries,
            fn (array $entry): bool => (int) $entry['rating'] >= 4
                && preg_match('/credit card|card surcharge|surcharge/i', (string) $entry['review_text']) === 1,
        ));
        $patterns = [];

        foreach ($candidates as $candidate) {
            $code = (string) ($candidate['legacy_reason']['code'] ?? 'unclassified');
            $patterns[$code] = ($patterns[$code] ?? 0) + 1;
        }

        arsort($patterns);

        File::put($root.'/legacy/current-candidates-disagreements.json', (string) json_encode([
            'total_current_candidates' => count($candidates),
            'patterns' => $patterns,
            'positive_card_wording_reviews' => array_map(fn (array $entry): array => [
                'review_id' => $entry['review_id'],
                'rating' => $entry['rating'],
                'current_status' => $entry['current']['status'] ?? null,
                'current_suggested_category' => $entry['current']['suggested_category'] ?? null,
                'vnext_verdict' => $entry['vnext']['verdict'],
                'vnext_policy_category' => $entry['vnext']['policy_category'],
            ], $keywordFalsePositives),
            'candidates' => $candidates,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

        $lines = [
            '# Legacy current candidates vs vNext',
            '',
            '- current production candidates surfaced: '.count($candidates),
            '- rejected by vNext: '.count(array_filter($candidates, fn (array $entry): bool => $entry['vnext']['surfaced'] === false)),
            '- accepted by vNext: '.count(array_filter($candidates, fn (array $entry): bool => $entry['vnext']['surfaced'] === true)),
            '',
            '## Rejection patterns',
            '',
        ];

        foreach ($patterns as $pattern => $count) {
            $lines[] = '- '.$pattern.': '.$count;
        }

        $lines[] = '';
        $lines[] = '## Credit-card keyword false-positive audit (positive reviews with card/surcharge wording)';
        $lines[] = '';
        $lines[] = 'A positive review that mentions a card or surcharge can trip the "personal information" keyword rule,';
        $lines[] = 'even though Google\'s personal-information policy only covers private details of an identifiable person.';
        $lines[] = 'These are the reviews where that wording appears, with the current decision and the vNext verdict.';
        $lines[] = '';

        if ($keywordFalsePositives === []) {
            $lines[] = 'None in this corpus.';
        }

        foreach ($keywordFalsePositives as $entry) {
            $lines[] = '- Review '.$entry['review_id'].' ('.$entry['rating'].'★): current status '.($entry['current']['status'] ?? 'n/a')
                .' · suggested category '.($entry['current']['suggested_category'] ?? 'none')
                .' · vNext '.$entry['vnext']['verdict'].' · '.($entry['vnext']['policy_category'] ?? 'no official category');
        }

        $lines[] = '';

        foreach ($candidates as $entry) {
            $current = (array) $entry['current'];
            $vnext = (array) $entry['vnext'];
            $legacy = (array) ($entry['legacy_reason'] ?? ['code' => 'unclassified', 'explanation' => '']);

            $lines[] = '## Review '.$entry['review_id'].' · '.$entry['rating'].'★';
            $lines[] = '';
            $lines[] = 'Review: '.($entry['review_text'] !== '' ? $entry['review_text'] : '_(rating only — no review text)_');
            $lines[] = '';
            $lines[] = '- CURRENT verdict/status: '.($current['status'] ?? 'n/a')
                .' · category '.($current['category'] ?? 'none')
                .' · suggested '.($current['suggested_category'] ?? 'none')
                .' · match strength '.($current['category_match_strength'] ?? 'n/a')
                .' · gate passed '.((($current['category_gate_passed'] ?? null) === true) ? 'yes' : 'no')
                .' · analyzer '.($current['analysis_source'] ?? 'n/a')
                .' · score '.($current['confidence_score'] ?? '-');
            $lines[] = '- CURRENT guardrail reason: '.(($current['rejected_category_reason'] ?? '') !== '' ? $current['rejected_category_reason'] : '—');
            $lines[] = '- VNEXT verdict/category: '.$vnext['verdict'].' · '.($vnext['policy_category'] ?? 'no official category')
                .' · '.$vnext['action_label'];
            $lines[] = '- OFFICIAL POLICY BASIS: '.(($vnext['official_policy_basis'] ?? []) === []
                ? 'none — no current Google policy basis in the review text'
                : implode(' | ', (array) $vnext['official_policy_basis']));
            $lines[] = '- REASON FOR DISAGREEMENT ('.$legacy['code'].'): '.$legacy['explanation'];
            $lines[] = '- VNEXT WHY: '.$vnext['plain_reason'];
            $lines[] = '';
        }

        File::put($root.'/legacy/current-candidates-disagreements.md', implode("\n", $lines)."\n");
    }

    /**
     * @param  array<int, array<string, mixed>>  $entries
     * @param  array<int, int>  $reviewIds
     */
    private function calibrationDetail(array $entries, array $reviewIds): string
    {
        $lines = [
            '# Step 27A.1 calibration detail — reviews 214 and 153',
            '',
            'Both rows were re-evaluated with the same frozen policy pack as the rest of the corpus.',
            '',
        ];

        foreach ($reviewIds as $reviewId) {
            $entry = null;

            foreach ($entries as $candidate) {
                if ((int) $candidate['review_id'] === $reviewId) {
                    $entry = $candidate;
                    break;
                }
            }

            if ($entry === null) {
                $lines[] = '## Review '.$reviewId;
                $lines[] = '';
                $lines[] = 'Not present in the analyzed corpus.';
                $lines[] = '';

                continue;
            }

            $vnext = (array) $entry['vnext'];
            $lines[] = '## Review '.$reviewId.' · '.$entry['rating'].'★';
            $lines[] = '';
            $lines[] = 'Review text: '.($entry['review_text'] !== '' ? $entry['review_text'] : '_(rating only)_');
            $lines[] = '';
            $lines[] = '- VERDICT: '.$vnext['verdict'];
            $lines[] = '- POLICY CATEGORY: '.($vnext['policy_category'] ?? 'none');
            $lines[] = '- EXACT POLICY BASIS: '.(($vnext['official_policy_basis'] ?? []) === []
                ? 'none'
                : implode(' | ', (array) $vnext['official_policy_basis']));
            $lines[] = '- RECOMMENDED ACTION: '.$vnext['action_label'];
            $lines[] = '- WHY: '.$vnext['plain_reason'];
            $lines[] = '- EVIDENCE FROM REVIEW: '.(($vnext['evidence_from_review'] ?? []) === []
                ? 'none'
                : implode(' | ', (array) $vnext['evidence_from_review']));
            $lines[] = '- MISSING EVIDENCE: '.(($vnext['missing_evidence'] ?? []) === []
                ? 'none'
                : implode(' | ', (array) $vnext['missing_evidence']));
            $lines[] = '- NEXT STEP: '.$vnext['customer_guidance'];
            $lines[] = '- SENSITIVE: '.($vnext['sensitive'] ? 'yes' : 'no');
            $lines[] = '';
        }

        $lines[] = '## Step 27A baseline for comparison';
        $lines[] = '';
        $lines[] = '- Review 214 was STRONG_CASE / REPORT with the retired label "low quality information".';
        $lines[] = '- Review 153 was POSSIBLE_CASE / REVIEW_EVIDENCE with the retired label "not helpful".';
        $lines[] = '';

        return implode("\n", $lines)."\n";
    }

    private function writeProduction(string $root, Tenant $tenant, Carbon $asOf): void
    {
        File::ensureDirectoryExists($root.'/production');

        $cases = app(ReportableReviewCaseService::class);
        $rows = ReviewReportabilityAnalysis::query()
            ->where('tenant_id', $tenant->id)
            ->get();
        $visible = $rows->filter(fn (ReviewReportabilityAnalysis $row): bool => $row->decision_engine === 'vnext'
            && $row->vnext_state === ReportableReviewCaseService::STATE_READY
            && in_array((string) $row->vnext_verdict, ReportableReviewCaseService::VISIBLE_VERDICTS, true));

        $summary = [
            'generated_at' => $asOf->toIso8601String(),
            'production_engine' => $cases->enabled() ? 'reportability-intelligence (canonical)' : 'legacy',
            'rollback_path' => 'config services.greplio.reportability_canonical_enabled = false (env GREPLIO_REPORTABILITY_CANONICAL_ENABLED); legacy columns stay untouched',
            'async_analysis_path' => 'App\\Jobs\\Greplio\\AnalyzeReviewReportabilityJob (redis-intelligence / review-intelligence queue), dispatched by the review sync when a review is new or materially changed',
            'fingerprint' => 'review content + verified business context + prompt version + policy pack version/hash',
            'policy_pack' => $cases->policyPackSummary(),
            'visible_dataset' => [
                'canonical_verdicts' => ReportableReviewCaseService::VISIBLE_VERDICTS,
                'human_tracked_rows' => $rows->filter(fn ($row): bool => $row->manually_reported_at !== null
                    || ($row->report_status !== null && $row->report_status !== 'not_reported'))->count(),
                'visible_rows' => $visible->count(),
                'not_reportable_rows' => $rows->where('vnext_verdict', ReportabilityVerdict::NOT_REPORTABLE)->count(),
                'failed_rows' => $rows->where('vnext_state', ReportableReviewCaseService::STATE_FAILED)->count(),
            ],
            'report_action' => [
                'REPORT_ACTION_TYPE' => 'external_open_plus_manual_tracking',
                'AUTOMATED_OR_MANUAL' => 'manual',
                'TRACKING_BEHAVIOR' => 'ReviewReportabilityService::markManuallyReported / updateReportStatus (report_status + manually_reported_at); Greplio cannot submit a Google report and never claims to',
            ],
            'reporting_guidance' => [
                'CONTEXTUAL_GUIDE' => 'slide-over section: how to report this review (policy-specific Google reporting reason) + what happens next + one-time appeal',
                'BOTTOM_GUIDE' => 'page section: how Google review reporting works + the truth statement that a negative review is not automatically reportable',
                'STEPS' => ReportabilityReportingGuide::steps(),
                'BOTTOM_STEPS' => ReportabilityReportingGuide::bottomSteps(),
                'TRUTH_STATEMENT' => ReportabilityReportingGuide::truthStatement(),
                'GOOGLE_STATUS_GUIDANCE' => ReportabilityReportingGuide::whatHappensNext(),
                'APPEAL_GUIDANCE' => ReportabilityReportingGuide::appealNote(),
                'OFFICIAL_LINKS' => [
                    'REVIEWS_MANAGEMENT_TOOL' => ReportabilityReportingGuide::managementToolUrl(),
                    'APPEAL' => ReportabilityReportingGuide::appealUrl(),
                    'REPORT_HELP' => ReportabilityPolicyCategory::REPORT_HELP_URL,
                ],
                'POLICY_HINT_SOURCE' => 'structured policy taxonomy (App\\Constants\\ReportabilityPolicyCategory) — no hardcoded links in views',
                'PER_REVIEW_WEB_SEARCH' => 'no',
            ],
            'case_rows' => $visible->map(fn ($row): array => [
                'review_id' => (int) $row->review_id,
                'verdict' => (string) $row->vnext_verdict,
                'policy_category' => $row->vnext_policy_category,
                'recommended_action' => (string) $row->vnext_recommended_action,
                'report_status' => (string) $row->report_status,
                'policy_pack_version' => $row->vnext_policy_pack_version,
                'policy_pack_hash' => $row->vnext_policy_pack_hash,
            ])->values()->all(),
        ];

        File::put($root.'/production/production-wiring.json', (string) json_encode($summary, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

        $lines = [
            '# Step 27B production wiring',
            '',
            '- Production engine: `'.$summary['production_engine'].'`',
            '- Rollback: '.$summary['rollback_path'],
            '- Async analysis: '.$summary['async_analysis_path'],
            '- Fingerprint: '.$summary['fingerprint'],
            '- Active policy pack: `'.$summary['policy_pack']['version'].'` (frozen: '.($summary['policy_pack']['pinned'] ? 'yes' : 'no').')',
            '',
            '## Visible dataset',
            '',
            '- Canonical verdicts shown: '.implode(', ', $summary['visible_dataset']['canonical_verdicts']),
            '- Visible rows: '.$summary['visible_dataset']['visible_rows'],
            '- Human-tracked rows: '.$summary['visible_dataset']['human_tracked_rows'],
            '- NOT_REPORTABLE rows (stay in Reviews): '.$summary['visible_dataset']['not_reportable_rows'],
            '- Failed analyses (retryable, never reportable): '.$summary['visible_dataset']['failed_rows'],
            '',
            '## Human-controlled reporting',
            '',
            '- REPORT_ACTION_TYPE: `'.$summary['report_action']['REPORT_ACTION_TYPE'].'`',
            '- AUTOMATED_OR_MANUAL: `'.$summary['report_action']['AUTOMATED_OR_MANUAL'].'`',
            '- TRACKING_BEHAVIOR: '.$summary['report_action']['TRACKING_BEHAVIOR'],
            '',
            'Greplio has no Google report submission API: the primary action opens the real review in Google and the',
            'manager records the outcome here. Greplio never promises removal and never reports automatically.',
            '',
            '## User guidance (Step 27B.2)',
            '',
            '- Contextual guide: '.$summary['reporting_guidance']['CONTEXTUAL_GUIDE'],
            '- Bottom guide: '.$summary['reporting_guidance']['BOTTOM_GUIDE'],
            '- Google status guidance: '.$summary['reporting_guidance']['GOOGLE_STATUS_GUIDANCE'],
            '- Appeal guidance: '.$summary['reporting_guidance']['APPEAL_GUIDANCE'],
            '- Official links come from the structured policy taxonomy: no hardcoded view links.',
            '- Per-review web search: no.',
            '',
            '## Cases in this corpus',
            '',
            '| Review | Verdict | Policy | Recommendation | Report status |',
            '| --- | --- | --- | --- | --- |',
        ];

        foreach ($summary['case_rows'] as $case) {
            $lines[] = '| '.$case['review_id'].' | '.$case['verdict'].' | '.($case['policy_category'] ?? '—')
                .' | '.$case['recommended_action'].' | '.$case['report_status'].' |';
        }

        $qa = $this->latestBrowserQaSummary();

        $lines[] = '';
        $lines[] = '## Browser QA (Step 27B)';
        $lines[] = '';

        if ($qa === null) {
            $lines[] = 'No browser QA summary was found next to the archive (the QA run publishes one per run).';
        } else {
            $lines[] = '- captured at: '.($qa['capturedAt'] ?? 'unknown');
            $lines[] = '- run dir: `'.($qa['runDir'] ?? '').'`';
            $lines[] = '- checks: '.count((array) ($qa['checks'] ?? [])).' — all passed: '.(
                collect((array) ($qa['checks'] ?? []))->every(fn ($value): bool => $value === true) ? 'yes' : 'no'
            );
            $lines[] = '- provider requests during render: '.count((array) ($qa['providerRequests'] ?? []));
            $lines[] = '';

            foreach ((array) ($qa['screenshots'] ?? []) as $shot) {
                $lines[] = '- screenshot: `'.basename((string) $shot).'`';
            }
        }

        File::put($root.'/production/production-wiring.md', implode("\n", $lines)."\n");
    }

    /**
     * @return array<string, mixed>|null
     */
    private function latestBrowserQaSummary(): ?array
    {
        $dirs = glob(base_path('.browser-qa/screenshots/reportable-reviews-*')) ?: [];
        rsort($dirs);

        foreach ($dirs as $dir) {
            $file = $dir.'/reportable-reviews-summary.json';

            if (! File::exists($file)) {
                continue;
            }

            $decoded = json_decode((string) File::get($file), true);

            if (is_array($decoded)) {
                return $decoded;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $pack
     */
    private function writePolicy(string $root, array $pack, Carbon $asOf): void
    {
        File::ensureDirectoryExists($root.'/policy');

        File::put($root.'/policy/policy-pack.json', (string) json_encode($pack, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        File::put($root.'/policy/source-manifest.json', (string) json_encode([
            'policy_pack_version' => $pack['version'],
            'policy_pack_hash' => $pack['hash'] ?? null,
            'frozen' => (bool) ($pack['pinned'] ?? false),
            'category_version' => $pack['category_version'],
            'source_status' => $pack['source_status'],
            'sources' => $pack['sources'],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

        $lines = [
            '# Policy refresh',
            '',
            '- policy pack version: `'.$pack['version'].'`',
            '- policy pack hash: `'.($pack['hash'] ?? 'unknown').'`',
            '- frozen (immutable snapshot): '.((bool) ($pack['pinned'] ?? false) ? 'yes' : 'no'),
            '- category version: `'.($pack['category_version'] ?? 'unknown').'`',
            '- source status: `'.$pack['source_status'].'`',
            '- refreshed at: '.($pack['refreshed_at'] ?? 'bundled/unknown'),
            '- recorded at: '.$asOf->toIso8601String(),
            '- official sources: '.count((array) $pack['sources']),
            '',
            '| Source | Type | HTTP | Last checked |',
            '| --- | --- | --- | --- |',
        ];

        foreach ((array) $pack['sources'] as $source) {
            $lines[] = '| '.$source['title'].' ('.$source['url'].') | '.$source['type'].' | '
                .(string) ($source['http_status'] ?? '—').' | '.(string) ($source['last_checked_at'] ?? '—').' |';
        }

        $lines[] = '';
        $lines[] = 'Raw policy pages are never stored: only the structured guidance derived from them is kept';
        $lines[] = 'and handed to the model.';

        File::put($root.'/policy/refresh-results.md', implode("\n", $lines)."\n");
        File::put($root.'/policy/prompt-used.md', $this->promptSnapshot());
        File::put($root.'/policy/category-mapping.md', $this->categoryMapping());
    }

    /**
     * The customer-facing taxonomy and the retired Step 27A labels, so a human
     * can audit that every category corresponds to a real Google policy concept.
     */
    private function categoryMapping(): string
    {
        $lines = [
            '# Reportability policy taxonomy (pinned official pack)',
            '',
            'Source of truth: the pinned structured snapshot in `policy/policy-pack.json`, derived from',
            'Google\'s current Maps user-generated content policy.',
            '',
            '| Code | Customer label | Official policy group | Exact policy basis | Source |',
            '| --- | --- | --- | --- | --- |',
        ];

        foreach (ReportabilityPolicyCategory::definitions() as $code => $definition) {
            $lines[] = '| `'.$code.'` | '.$definition['label'].' | '.$definition['group'].' | '
                .$definition['official_basis'].' | '.$definition['source_url'].'#'.$definition['source_anchor'].' |';
        }

        $lines[] = '';
        $lines[] = '## Retired labels (removed from the customer-facing taxonomy)';
        $lines[] = '';
        $lines[] = '| Retired label | Why it was removed | Replaced by |';
        $lines[] = '| --- | --- | --- |';

        foreach (ReportabilityPolicyCategory::retiredLabels() as $retired) {
            $lines[] = '| `'.$retired['retired'].'` | '.$retired['reason'].' | '
                .implode(', ', array_map(fn (string $code): string => '`'.$code.'`', $retired['replaced_by'])).' |';
        }

        $lines[] = '';
        $lines[] = 'No REPORT or POSSIBLE_CASE may use a retired label: the engine\'s schema only accepts the';
        $lines[] = 'official codes above, and an answer without an exact official category is downgraded to';
        $lines[] = 'NOT_ENOUGH_EVIDENCE instead of becoming a report recommendation.';

        return implode("\n", $lines)."\n";
    }

    private function promptSnapshot(): string
    {
        $reflection = new \ReflectionClass(ReportabilityIntelligenceEngine::class);
        $engine = $reflection->newInstanceWithoutConstructor();
        $method = $reflection->getMethod('systemPrompt');
        $method->setAccessible(true);

        return "# Prompt used for the full-corpus shadow run\n\n"
            .'- Prompt version: `'.ReportabilityIntelligenceEngine::PROMPT_VERSION."`\n"
            ."- Provider / model: configured through GreplioAiRouter (DEV: deepseek / deepseek-v4-pro)\n\n"
            ."The runtime receives the review, the verified business context and the structured active policy pack only.\n"
            ."Raw research or policy pages are never part of a production prompt.\n\n"
            ."## System prompt\n\n"
            ."```\n".$method->invoke($engine)."\n```\n";
    }

    private function writeCode(string $root): void
    {
        File::ensureDirectoryExists($root.'/code');

        $files = [
            'Services/Greplio/Reportability/ReportabilityIntelligenceEngine.php',
            'Services/Greplio/Reportability/ReportabilityIntelligenceResult.php',
            'Services/Greplio/Reportability/ReportabilityContextBuilder.php',
            'Services/Greplio/Reportability/ReportabilityPolicyPackService.php',
            'Services/Greplio/Reportability/ReportabilityForensicArchiveService.php',
            'Constants/ReportabilityVerdict.php',
            'Constants/ReportabilityAction.php',
            'Constants/ReportabilityPolicyCategory.php',
            'Models/ReportabilityPolicyPack.php',
            'Models/ReviewReportabilityAnalysis.php',
            'Support/Greplio/Reportability/ReportabilityLabel.php',
            'Support/Greplio/Reportability/ReportabilityReportingGuide.php',
            'Support/Greplio/Reportability/LegacyCandidateReasoner.php',
            'Services/Greplio/Reportability/ReportableReviewCaseService.php',
            'Services/Greplio/Reportability/ReportabilityContextFingerprint.php',
            'Jobs/Greplio/AnalyzeReviewReportabilityJob.php',
            'Filament/Dashboard/Resources/ReviewReportabilityAnalyses/ReviewReportabilityAnalysisResource.php',
            'Filament/Dashboard/Resources/ReviewReportabilityAnalyses/Pages/ListReviewReportabilityAnalyses.php',
            'Console/Commands/GreplioReportabilityIntelligenceShadowCommand.php',
            'Console/Commands/GreplioReportabilityPolicyPackPinCommand.php',
            'Console/Commands/GreplioReportabilityIntelligenceArchiveCommand.php',
            'Console/Commands/GreplioMaterializeReportableReviewsCommand.php',
        ];

        foreach ($files as $relative) {
            $source = app_path($relative);

            if (File::exists($source)) {
                File::ensureDirectoryExists(dirname($root.'/code/'.$relative));
                File::copy($source, $root.'/code/'.$relative);
            }
        }

        File::put($root.'/code/README.md', implode("\n", [
            '# Source shipped with this artifact',
            '',
            'The files under `code/` are the engine, taxonomy, model, commands, support classes and tests that',
            'produced this package.',
            '',
            'One shared helper is intentionally not copied here: `app/Support/Greplio/Forensics/SecretScanPatterns.php`.',
            'It holds the literal credential regexes used by the secret scan, and shipping those literals would',
            'make the scan match its own pattern list. The scan result for this archive is in `secret-scan.json`.',
        ])."\n");

        File::ensureDirectoryExists($root.'/code/tests');
        File::copy(
            base_path('tests/Feature/ReportabilityIntelligenceStep27ATest.php'),
            $root.'/code/tests/ReportabilityIntelligenceStep27ATest.php',
        );

        foreach ([
            'ReportabilityPolicyPackStep27A1Test.php',
            'ReportabilityForensicArchiveStep27ATest.php',
            'ReportableReviewsProductionStep27BTest.php',
        ] as $testFile) {
            if (File::exists(base_path('tests/Feature/'.$testFile))) {
                File::copy(base_path('tests/Feature/'.$testFile), $root.'/code/tests/'.$testFile);
            }
        }

        File::put($root.'/code/schema-summary.md', implode("\n", [
            '# Schema summary',
            '',
            '## Shadow store (Step 27A, additive)',
            '',
            '`reportability_intelligence_analyses`',
            '',
            '| Column | Purpose |',
            '| --- | --- |',
            '| tenant_id / location_id / review_id | tenant-scoped ownership of the assessment |',
            '| prompt_version | engine revision that produced the row |',
            '| policy_pack_version | exact policy pack used (auditable) |',
            '| policy_pack_hash | exact frozen pack hash used (one hash per benchmark) |',
            '| context_fingerprint | stable review/context fingerprint for idempotence |',
            '| provider / model | configured provider and model (from GreplioAiRouter) |',
            '| verdict | STRONG_CASE / POSSIBLE_CASE / NOT_ENOUGH_EVIDENCE / NOT_REPORTABLE |',
            '| policy_category | bounded official category code, or null |',
            '| plain_reason / customer_guidance | plain-language why + next step |',
            '| evidence_from_review / missing_evidence | evidence vs gaps |',
            '| recommended_action | REPORT / REVIEW_EVIDENCE / DO_NOT_REPORT |',
            '| sensitive | serious allegation flag |',
            '| contract_valid / failure_reason | retryable failure state |',
            '| tokens / latency / analyzed_at | benchmark telemetry |',
            '',
            '## Frozen policy snapshots (Step 27A.1, additive)',
            '',
            '`reportability_policy_packs` stores one immutable row per refresh: version, hash, refreshed_at,',
            'official sources, categories and the structured payload. Eloquent refuses to update or delete a',
            'frozen row, so a benchmark cannot rotate the policy pack it is pinned to.',
            '',
            '## Untouched production tables',
            '',
            '`review_reportability_analyses`, `review_reportability_events`, `reviews` and `review_risk_alerts`',
            'are read-only in this step: the shadow engine never writes them.',
        ])."\n");
    }

    /**
     * @param  array<string, mixed>  $metrics
     */
    private function writeMetrics(string $root, array $metrics): void
    {
        File::ensureDirectoryExists($root.'/metrics');

        File::put($root.'/metrics/reportability-metrics.json', (string) json_encode($metrics, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

        $lines = [
            '# Reportability intelligence metrics',
            '',
            '- reviews: '.$metrics['total_reviews'].' · analyzed: '.$metrics['total_analyzed'].' · contract failures: '.$metrics['contract_failures'],
            '- current candidates rejected by vNext: '.$metrics['current_candidates_rejected'],
            '- new candidates found by vNext: '.$metrics['new_candidates_found'],
            '- report recommendations: '.$metrics['report_recommendations'],
            '- sensitive cases: '.$metrics['sensitive'],
            '- tokens: '.$metrics['tokens']['input'].' in / '.$metrics['tokens']['output'].' out',
            '- latency: mean '.($metrics['latency_ms']['mean'] ?? '-').'ms · min '.($metrics['latency_ms']['min'] ?? '-')
                .'ms · max '.($metrics['latency_ms']['max'] ?? '-').'ms',
            '- cost: no USD figure — the AI router has no price table for the configured model',
            '',
            '## Verdicts',
            '',
        ];

        foreach ($metrics['verdicts'] as $verdict => $count) {
            $lines[] = '- '.$verdict.': '.$count;
        }

        $lines[] = '';
        $lines[] = '## Current pipeline status distribution';
        $lines[] = '';

        foreach ($metrics['current_status_distribution'] as $status => $count) {
            $lines[] = '- '.$status.': '.$count;
        }

        $lines[] = '';
        $lines[] = '## Policy categories used by vNext';
        $lines[] = '';

        if ($metrics['categories'] === []) {
            $lines[] = '- none';
        }

        foreach ($metrics['categories'] as $category => $count) {
            $lines[] = '- '.ReportabilityLabel::category((string) $category).': '.$count;
        }

        File::put($root.'/metrics/reportability-metrics.md', implode("\n", $lines)."\n");
    }

    /**
     * @return array{result: string, files_scanned: int, findings: array<int, string>}
     */
    private function secretScan(string $root): array
    {
        $findings = [];
        $scanned = 0;

        foreach (File::allFiles($root) as $file) {
            $relative = str_replace($root.'/', '', $file->getPathname());

            if (str_ends_with($relative, 'secret-scan.json')) {
                continue;
            }

            $scanned++;
            $contents = (string) File::get($file->getPathname());

            foreach (SecretScanPatterns::all() as $pattern) {
                if (preg_match($pattern, $contents) === 1) {
                    $findings[] = $relative;
                    break;
                }
            }
        }

        return [
            'result' => $findings === [] ? 'PASS' : 'FAIL',
            'files_scanned' => $scanned,
            'findings' => $findings,
        ];
    }

    private function writeSums(string $root): void
    {
        $lines = [];

        foreach (File::allFiles($root) as $file) {
            $relative = str_replace($root.'/', '', $file->getPathname());

            if ($relative === 'SHA256SUMS') {
                continue;
            }

            $lines[] = hash_file('sha256', $file->getPathname()).'  '.$relative;
        }

        sort($lines);
        File::put($root.'/SHA256SUMS', implode("\n", $lines)."\n");
    }

    /**
     * @param  array{result: string, files_scanned: int, findings: array<int, string>}  $secretScan
     * @param  array<string, mixed>  $metrics
     * @return array{zip: string, root: string, sha256: string, size_bytes: int, zip_valid: bool, secret_scan: array{result: string, files_scanned: int, findings: array<int, string>}, prompt_version: string, metrics: array<string, mixed>}
     */
    private function zip(string $root, array $secretScan, array $metrics): array
    {
        $zipPath = $this->archivePath();
        File::ensureDirectoryExists(dirname($zipPath));

        if (File::exists($zipPath)) {
            File::delete($zipPath);
        }

        $zip = new ZipArchive;
        $opened = $zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE);

        if ($opened === true) {
            foreach (File::allFiles($root) as $file) {
                $relative = str_replace($root.'/', '', $file->getPathname());
                $zip->addFile($file->getPathname(), self::ROOT_DIR_NAME.'/'.$relative);
            }

            $zip->close();
        }

        $valid = File::exists($zipPath) && (new ZipArchive)->open($zipPath) === true;
        $size = File::exists($zipPath) ? (int) File::size($zipPath) : 0;

        return [
            'zip' => $zipPath,
            'root' => $root,
            'sha256' => hash_file('sha256', $zipPath),
            'size_bytes' => $size,
            'zip_valid' => $valid,
            'secret_scan' => $secretScan,
            'prompt_version' => ReportabilityIntelligenceEngine::PROMPT_VERSION,
            'metrics' => $metrics,
        ];
    }

    private static function iso(mixed $value): ?string
    {
        if ($value instanceof CarbonInterface) {
            return $value->toIso8601String();
        }

        if ($value instanceof \DateTimeInterface) {
            return $value->format(\DateTimeInterface::ATOM);
        }

        return is_string($value) && $value !== '' ? $value : null;
    }
}
