<?php

namespace App\Services\Greplio\Forensics;

use App\Services\Greplio\ReviewReplies\Intelligence\ReviewReplyIntelligenceBenchmarkSpec;
use App\Services\Greplio\ReviewReplies\Intelligence\ReviewReplyPromptBuilder;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use RuntimeException;
use ZipArchive;

/**
 * Step 25C — builds the single canonical forensic ZIP.
 *
 * The archive is generated under storage/app (never public/) and contains the
 * database truth, the current reply corpus, the full DeepSeek vNext benchmark,
 * the prompts used, the materially involved source code, the metrics and the
 * repository state, plus MANIFEST.json, SHA256SUMS and a secret scan.
 *
 * Package identity (step name, BENCHMARK_CODE_HEAD, ARCHIVE_GENERATED_AT_HEAD,
 * WORKTREE_STATE) comes from ReviewReplyForensicArchiveMetadata, and the build
 * fails instead of shipping a package that identifies itself as a previous step
 * or cannot state which code built it.
 */
final class ReviewReplyForensicArchiveService
{
    public const ARCHIVE_NAME = 'greplio-review-reply-forensic-step25c.zip';

    public const ROOT_DIR_NAME = 'greplio-review-reply-forensic-step25c';

    public function __construct(
        private readonly ReviewReplyForensicDataService $data,
        private readonly ReviewReplyCorpusAnalyzer $analyzer,
        private readonly ReviewReplyPromptBuilder $prompts,
        private readonly ReviewReplyIntelligenceBenchmarkSpec $playbook,
        private readonly ReviewReplyForensicArchiveMetadata $metadata = new ReviewReplyForensicArchiveMetadata,
    ) {}

    /**
     * Absolute path of the single allow-listed forensic archive.
     *
     * The path is fixed by configuration (never by request input), which is what
     * lets the authenticated download action accept no path parameter at all.
     */
    public function archivePath(): string
    {
        $configured = config('services.greplio.review_reply_forensic_archive_path');

        return is_string($configured) && $configured !== ''
            ? $configured
            : storage_path('app/greplio/review/private/forensic-step25a2/'.self::ARCHIVE_NAME);
    }

    /**
     * @param  array<string, mixed>  $facts
     * @param  array<string, string>  $testResults
     * @return array<string, mixed>
     */
    public function build(
        int $tenantId,
        string $userEmail,
        string $tenantUuid,
        array $facts,
        array $testResults,
        float $inputPricePerMillion = ReviewReplyVNextBenchmarkService::DEFAULT_INPUT_PRICE_PER_MILLION,
        float $outputPricePerMillion = ReviewReplyVNextBenchmarkService::DEFAULT_OUTPUT_PRICE_PER_MILLION,
    ): array {
        $base = storage_path('app/greplio/review/private/forensic-step25a2');
        $root = "{$base}/".self::ROOT_DIR_NAME;

        if (File::isDirectory($root)) {
            File::deleteDirectory($root);
        }

        foreach ([
            'current-reviews',
            'vnext',
            'prompts',
            'production-logic/architecture',
            'production-logic/source',
            'production-logic/tests',
            'metrics',
            'repository',
        ] as $folder) {
            File::ensureDirectoryExists("{$root}/{$folder}", 0755, true);
        }

        $reviews = $this->data->reviews($tenantId);
        $counts = $this->data->counts($reviews);
        $benchmark = $this->benchmarkRecords($base);
        $blind = $this->blindRecords($base);

        $currentCorpus = $this->currentCorpus($reviews);
        $vnextCorpus = $this->vnextCorpus($benchmark, $reviews);
        $currentBaseline = $this->analyzer->analyze($currentCorpus);
        $vnextBaseline = $this->analyzer->analyze($vnextCorpus);
        $metrics = $this->metrics($benchmark, $blind, $currentBaseline, $vnextBaseline, $inputPricePerMillion, $outputPricePerMillion);
        $provenance = $this->provenance($reviews);
        $truth = $this->metadata->truth($facts);
        $this->metadata->assertTruthful($truth);

        $this->writeSystemTruth($root, $facts, $truth, $counts, $provenance, $reviews);
        $this->copyVerificationArtifacts($root, $base);
        $this->writeCurrentReviews($root, $reviews, $currentBaseline, $currentCorpus);
        $this->writeVnext($root, $benchmark, $blind, $metrics, $vnextBaseline);
        $this->writePromptsAndAi($root, $facts, $reviews);
        $this->writeCodeFlow($root, $facts);
        $this->copySourceFiles($root, $facts['source_files'] ?? []);
        $this->copyTests($root, $facts['test_files'] ?? []);
        $this->writeTestResults($root, $testResults);
        $this->writeMetrics($root, $metrics, $benchmark, $blind, $currentBaseline, $vnextBaseline);
        $this->writeRepositoryState($root, $facts, $truth);
        $this->writeReadme($root, $truth, $tenantUuid, $userEmail, $counts, $benchmark, $metrics);

        $secretScan = $this->secretScan($root);
        File::put("{$root}/secret-scan.json", json_encode($secretScan, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");

        $manifest = $this->writeManifest($root, $tenantId, $userEmail, $tenantUuid, $facts, $truth, $counts, $benchmark, $blind, $metrics, $inputPricePerMillion, $outputPricePerMillion, $secretScan);
        $this->writeChecksums($root);

        $zipPath = $this->archivePath();

        if (File::exists($zipPath)) {
            File::delete($zipPath);
        }

        $this->zip($root, $zipPath);

        $valid = $this->validateZip($zipPath);

        return [
            'archive_path' => $zipPath,
            'archive_root' => $root,
            'file_count' => $this->fileCount($root),
            'size_bytes' => File::size($zipPath),
            'sha256' => hash_file('sha256', $zipPath),
            'valid' => $valid,
            'secret_scan' => $secretScan,
            'manifest' => $manifest,
            'metrics' => $metrics,
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $reviews
     * @return array<int, array<string, mixed>>
     */
    private function currentCorpus(array $reviews): array
    {
        $entries = [];

        foreach ($reviews as $review) {
            $reply = trim((string) data_get($review, 'draft.draft_text', ''));

            if ($reply === '') {
                continue;
            }

            $entries[] = [
                'review_id' => $review['review_id'],
                'rating' => $review['rating'],
                'reply' => $reply,
                'review_text' => $review['review_text'],
                'review_language' => $review['original_language'] ?: $review['displayed_review_text_language'],
                'reply_language' => data_get($review, 'draft.review_language_code') ?: $review['reply_language'],
                'location_name' => data_get($review, 'location.name'),
                'location_city' => data_get($review, 'location.city'),
                'cta_present' => null,
                'cta_strategy' => null,
                'relationship_goal' => null,
            ];
        }

        return $entries;
    }

    /**
     * @param  array<int, array<string, mixed>>  $benchmark
     * @param  array<int, array<string, mixed>>  $reviews
     * @return array<int, array<string, mixed>>
     */
    private function vnextCorpus(array $benchmark, array $reviews): array
    {
        $reviewIndex = [];

        foreach ($reviews as $review) {
            $reviewIndex[(int) $review['review_id']] = $review;
        }

        $entries = [];

        foreach ($benchmark as $record) {
            $reply = trim((string) data_get($record, 'vnext.reply', ''));

            if ($reply === '') {
                continue;
            }

            $entries[] = [
                'review_id' => $record['review_id'],
                'rating' => $record['rating'],
                'reply' => $reply,
                'review_text' => data_get($reviewIndex, "{$record['review_id']}.review_text"),
                'review_language' => data_get($reviewIndex, "{$record['review_id']}.original_language"),
                'reply_language' => data_get($reviewIndex, "{$record['review_id']}.original_language"),
                'location_name' => data_get($reviewIndex, "{$record['review_id']}.location.name"),
                'location_city' => data_get($reviewIndex, "{$record['review_id']}.location.city"),
                'cta_present' => (bool) data_get($record, 'vnext.cta_present', false),
                'cta_strategy' => data_get($record, 'vnext.cta_strategy'),
                'relationship_goal' => data_get($record, 'vnext.relationship_goal'),
            ];
        }

        return $entries;
    }

    /**
     * Merge every benchmark shard, keeping the record with the most AI calls
     * when a review appears more than once (probe runs and shard re-runs).
     *
     * @return array<int, array<string, mixed>>
     */
    private function benchmarkRecords(string $base): array
    {
        $records = [];

        foreach (File::glob("{$base}/benchmark-shard-*.jsonl") as $file) {
            foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
                $row = json_decode($line, true);

                if (! is_array($row) || ! isset($row['review_id'])) {
                    continue;
                }

                $id = (int) $row['review_id'];
                $rowFailed = ($row['error'] ?? null) !== null || ($row['outcome'] ?? null) === 'GENERATION_FAILED';
                $existingFailed = isset($records[$id])
                    && (($records[$id]['error'] ?? null) !== null || ($records[$id]['outcome'] ?? null) === 'GENERATION_FAILED');

                if (! isset($records[$id])
                    || ($existingFailed && ! $rowFailed)
                    || ($existingFailed === $rowFailed && (int) ($row['ai_calls'] ?? 0) > (int) ($records[$id]['ai_calls'] ?? 0))
                ) {
                    $records[$id] = $row;
                }
            }
        }

        ksort($records);

        return array_values($records);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function blindRecords(string $base): array
    {
        $records = [];

        foreach (File::glob("{$base}/blind-shard-*.jsonl") as $file) {
            foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
                $row = json_decode($line, true);

                if (is_array($row) && isset($row['review_id'])) {
                    $id = (int) $row['review_id'];
                    $rowFailed = ($row['error'] ?? null) !== null;
                    $existingFailed = isset($records[$id]) && ($records[$id]['error'] ?? null) !== null;

                    if (! isset($records[$id]) || ($existingFailed && ! $rowFailed)) {
                        $records[$id] = $row;
                    }
                }
            }
        }

        ksort($records);

        return array_values($records);
    }

    /**
     * @param  array<int, array<string, mixed>>  $reviews
     * @return array<string, mixed>
     */
    private function provenance(array $reviews): array
    {
        $counts = [
            'AI_GENERATED' => 0,
            'LEGACY_AI_GENERATED' => 0,
            'TEMPLATE' => 0,
            'FALLBACK' => 0,
            'MANUAL' => 0,
            'IMPORTED' => 0,
            'UNKNOWN' => 0,
        ];
        $evidence = [];

        foreach ($reviews as $review) {
            $draft = $review['draft'] ?? null;

            if ($draft === null) {
                continue;
            }

            $classification = $this->classifyProvenance($review, $draft);
            $counts[$classification]++;
            $evidence[] = [
                'review_id' => $review['review_id'],
                'draft_id' => $draft['draft_id'],
                'classification' => $classification,
                'source' => $draft['source'],
                'generator_slug' => $draft['generator_slug'],
                'provider' => $draft['provider'],
                'model' => $draft['model'],
                'prompt_version' => $draft['prompt_version'],
                'ai_attempted' => $draft['ai_attempted'],
                'provider_succeeded' => $draft['provider_succeeded'],
                'fallback_used' => $draft['fallback_used'],
                'generation_source' => $draft['generation_source'],
                'created_at' => $draft['created_at'],
            ];
        }

        return ['counts' => $counts, 'evidence' => $evidence];
    }

    /**
     * Classify current reply provenance strictly from persisted evidence.
     *
     * @param  array<string, mixed>  $review
     * @param  array<string, mixed>  $draft
     */
    private function classifyProvenance(array $review, array $draft): string
    {
        $source = (string) ($draft['source'] ?? '');
        $generator = (string) ($draft['generator_slug'] ?? '');
        $providerSucceeded = filter_var($draft['provider_succeeded'] ?? null, FILTER_VALIDATE_BOOL);
        $fallbackUsed = filter_var($draft['fallback_used'] ?? null, FILTER_VALIDATE_BOOL);
        $provider = (string) ($draft['provider'] ?? '');

        if (filled($draft['approved_by_user_id'] ?? null) && $source === '') {
            return 'MANUAL';
        }

        if ($source === 'rule_based_v1' || str_contains($generator, 'rule_based') || $fallbackUsed === true) {
            return $providerSucceeded === true ? 'FALLBACK' : 'TEMPLATE';
        }

        if ($providerSucceeded === true || in_array($provider, ['openai', 'openai_v2', 'deepseek'], true)) {
            return 'AI_GENERATED';
        }

        if ($source === 'openai' && ($draft['ai_attempted'] ?? null) === true) {
            return 'LEGACY_AI_GENERATED';
        }

        return 'UNKNOWN';
    }

    /**
     * @param  array<int, array<string, mixed>>  $benchmark
     * @param  array<int, array<string, mixed>>  $blind
     * @param  array<string, mixed>  $currentBaseline
     * @param  array<string, mixed>  $vnextBaseline
     * @return array<string, mixed>
     */
    private function metrics(
        array $benchmark,
        array $blind,
        array $currentBaseline,
        array $vnextBaseline,
        float $inputPrice,
        float $outputPrice,
    ): array {
        $readyByAttempt = [1 => 0, 2 => 0, 3 => 0, 4 => 0, 5 => 0];
        $generatorCalls = 0;
        $judgeCalls = 0;
        $selectorCalls = 0;
        $blindCalls = 0;
        $inputTokens = 0;
        $outputTokens = 0;
        $reasoningTokens = 0;
        $totalLatency = 0.0;
        $cost = 0.0;
        $readyOutcomes = 0;
        $selectorOutcomes = 0;
        $interrupted = 0;
        $failed = 0;
        $attemptTotal = 0;
        $attemptCounts = [];
        $maxGenerationsSeen = 0;
        $selectorRequired = 0;
        $directContactTotal = 0;
        $directContactWithChannel = 0;
        $managementTeamPhraseCount = 0;
        $policyFlags = [
            'factually_grounded' => 0,
            'privacy_safe' => 0,
            'review_policy_safe' => 0,
            'sensitive_case_handled_well' => 0,
            'context_trustworthy' => 0,
            'no_untracked_operational_promise' => 0,
            'third_party_handled_well' => 0,
            'no_unsupported_business_inference' => 0,
        ];
        $latencySingleAttempt = [];
        $latencyMultiAttempt = [];

        foreach ($benchmark as $record) {
            $outcome = (string) ($record['outcome'] ?? 'UNKNOWN');
            $attempts = (int) ($record['generation_attempts'] ?? 0);
            $attemptTotal += $attempts;
            $attemptCounts[$attempts] = ($attemptCounts[$attempts] ?? 0) + 1;
            $maxGenerationsSeen = max($maxGenerationsSeen, (int) ($record['max_generation_attempts'] ?? 0));

            if ($outcome === 'READY') {
                $readyOutcomes++;
                $readyOn = (int) ($record['ready_on_attempt'] ?? 0);

                if (isset($readyByAttempt[$readyOn])) {
                    $readyByAttempt[$readyOn]++;
                }
            } elseif ($outcome === 'FINAL_SELECTOR') {
                $selectorOutcomes++;
            } elseif ($outcome === 'INTERRUPTED') {
                // Provider interruption: retryable, excluded from the corpus
                // quality rates until a later pass completes the review.
                $interrupted++;
            } else {
                $failed++;
            }

            if ($record['final_selector_required'] ?? false) {
                $selectorRequired++;
            }

            foreach ((array) ($record['policy_flags'] ?? []) as $flag) {
                if (array_key_exists($flag, $policyFlags)) {
                    $policyFlags[$flag]++;
                }
            }

            $ctaStrategy = (string) data_get($record, 'vnext.cta_strategy', '');

            if ($ctaStrategy === 'DIRECT_CONTACT') {
                $directContactTotal++;

                if ((bool) data_get($record, 'direct_contact.available', false)) {
                    $directContactWithChannel++;
                }
            }

            if (str_contains(strtolower((string) ($record['final_reply'] ?? '')), 'management team')) {
                $managementTeamPhraseCount++;
            }

            foreach ((array) ($record['calls'] ?? []) as $call) {
                match ((string) ($call['stage'] ?? '')) {
                    'generator' => $generatorCalls++,
                    'quality_director' => $judgeCalls++,
                    'final_selector' => $selectorCalls++,
                    'blind_ab' => $blindCalls++,
                    default => null,
                };

                $inputTokens += (int) ($call['input_tokens'] ?? 0);
                $outputTokens += (int) ($call['output_tokens'] ?? 0);
                $reasoningTokens += (int) ($call['reasoning_tokens'] ?? 0);
                $totalLatency += (float) ($call['latency_ms'] ?? 0);
            }

            $cost += (float) ($record['estimated_cost_usd'] ?? 0);

            if ($attempts > 1) {
                $latencyMultiAttempt[] = (float) ($record['latency_ms'] ?? 0);
            } else {
                $latencySingleAttempt[] = (float) ($record['latency_ms'] ?? 0);
            }
        }

        foreach ($blind as $record) {
            foreach ((array) ($record['calls'] ?? []) as $call) {
                $blindCalls++;
                $inputTokens += (int) ($call['input_tokens'] ?? 0);
                $outputTokens += (int) ($call['output_tokens'] ?? 0);
                $totalLatency += (float) ($call['latency_ms'] ?? 0);
            }

            $cost += (float) ($record['estimated_cost_usd'] ?? 0);
        }

        $wins = ['CURRENT_BETTER' => 0, 'VNEXT_BETTER' => 0, 'TIE' => 0];

        foreach ($blind as $record) {
            $outcome = (string) ($record['outcome'] ?? 'TIE');
            $wins[$outcome] = ($wins[$outcome] ?? 0) + 1;
        }

        $blindTotal = array_sum($wins);
        $reviewedCount = count($benchmark);
        $completedCount = $readyOutcomes + $selectorOutcomes;
        $averageAttempts = $completedCount > 0 ? round($attemptTotal / $completedCount, 3) : null;
        $policyFlagTotal = array_sum($policyFlags);

        return [
            'benchmark_reviews' => $reviewedCount,
            'blind_comparisons' => $blindTotal,
            'blind_wins' => $wins,
            'blind_vnext_win_rate' => $blindTotal > 0 ? round($wins['VNEXT_BETTER'] / $blindTotal * 100, 1) : null,
            'ready_on_attempt' => $readyByAttempt,
            'ready_outcomes' => $readyOutcomes,
            'final_selector_outcomes' => $selectorOutcomes,
            'provider_interrupted' => $interrupted,
            'generation_failures' => $failed,
            'final_selector_required' => $selectorRequired,
            'average_generation_attempts' => $averageAttempts,
            'max_generations_configured' => $maxGenerationsSeen,
            'max_generation_attempts_observed' => $attemptCounts === [] ? 0 : max(array_keys($attemptCounts)),
            'attempt_distribution' => $attemptCounts,
            'policy_flags' => $policyFlags,
            'direct_contact_total' => $directContactTotal,
            'direct_contact_with_actionable_channel' => $directContactWithChannel,
            'management_team_phrase_count' => $managementTeamPhraseCount,
            'policy_flag_total' => $policyFlagTotal,
            'ready_within_limit_rate' => $completedCount > 0 ? round($readyOutcomes / $completedCount * 100, 1) : null,
            'current_reply_count' => $currentBaseline['count'] ?? 0,
            'vnext_reply_count' => $vnextBaseline['count'] ?? 0,
            'ai_calls' => [
                'generator' => $generatorCalls,
                'quality_director' => $judgeCalls,
                'final_selector' => $selectorCalls,
                'blind_ab' => $blindCalls,
                'total' => $generatorCalls + $judgeCalls + $selectorCalls + $blindCalls,
            ],
            'tokens' => [
                'input' => $inputTokens,
                'output' => $outputTokens,
                'reasoning' => $reasoningTokens,
            ],
            'cost_estimate_usd' => round($cost, 4),
            'cost_per_review_usd' => $reviewedCount > 0 ? round($cost / $reviewedCount, 4) : null,
            'average_latency_ms_single_attempt' => $latencySingleAttempt === [] ? null : round(array_sum($latencySingleAttempt) / count($latencySingleAttempt), 1),
            'average_latency_ms_multi_attempt' => $latencyMultiAttempt === [] ? null : round(array_sum($latencyMultiAttempt) / count($latencyMultiAttempt), 1),
            'total_latency_ms' => round($totalLatency, 1),
            'price_assumptions' => [
                'input_per_million_usd' => $inputPrice,
                'output_per_million_usd' => $outputPrice,
                'note' => 'Estimated from token counts with DeepSeek Flash-like list prices; recompute from tokens for exactness.',
            ],
            'unsupported_business_inference' => $vnextBaseline['unsupported_business_inference_findings'] ?? [],
            'unsupported_business_inference_count' => $vnextBaseline['unsupported_business_inference_count'] ?? 0,
            'current_baseline' => $currentBaseline,
            'vnext_baseline' => $vnextBaseline,
        ];
    }

    /**
     * Attempt distribution: how many reviews needed 1, 2, 3 ... generation
     * attempts before READY (or before the final selector was required).
     *
     * @param  array<int, int>  $attemptCounts
     * @return array<string, int>
     */
    private function attemptDistribution(array $attemptCounts): array
    {
        $distribution = [];

        foreach ($attemptCounts as $attempts => $count) {
            $distribution[(string) $attempts] = $count;
        }

        ksort($distribution);

        return $distribution;
    }

    /**
     * Copy the live UI and download verification evidence into the archive when
     * it exists in the working directory.
     */
    private function copyVerificationArtifacts(string $root, string $base): void
    {
        foreach (['ui-verification.json', 'download-verification.json'] as $file) {
            if (File::exists("{$base}/{$file}")) {
                File::copy("{$base}/{$file}", "{$root}/current-reviews/{$file}");
            }
        }

        if (File::isDirectory("{$base}/ui-screenshots")) {
            File::ensureDirectoryExists("{$root}/current-reviews/ui-screenshots", 0755, true);

            foreach (File::files("{$base}/ui-screenshots") as $screenshot) {
                File::copy($screenshot->getPathname(), "{$root}/current-reviews/ui-screenshots/{$screenshot->getFilename()}");
            }
        }
    }

    /**
     * @param  array<string, mixed>  $facts
     * @param  array<string, mixed>  $counts
     * @param  array<string, mixed>  $provenance
     * @param  array<int, array<string, mixed>>  $reviews
     */
    private function writeSystemTruth(string $root, array $facts, array $truth, array $counts, array $provenance, array $reviews): void
    {
        $byLocation = [];

        foreach ($reviews as $review) {
            $name = (string) data_get($review, 'location.name', 'unknown');
            $byLocation[$name] = ($byLocation[$name] ?? 0) + 1;
        }

        $executive = [
            '# Executive summary — Greplio forensic review-reply audit',
            '',
            ...$this->metadata->describe($truth),
            '',
            '- Target user: `'.$facts['user_email'].'` (user id '.$facts['user_id'].')',
            '- Target tenant: `'.$facts['tenant_uuid'].'` (tenant id '.$facts['tenant_id'].', '.$facts['tenant_name'].')',
            '- Git HEAD at audit time: `'.$facts['head'].'` on `'.$facts['branch'].'` (ARCHIVE_GENERATED_AT_HEAD)',
            '- Reviews in database: **'.$counts['total_reviews'].'** ('.count($byLocation).' locations)',
            '- Reviews with a suggested reply row: **'.$counts['with_suggested_reply'].'**',
            '- Reviews with a published reply: **'.$counts['with_published_reply'].'**',
            '- Current production reply provider/model: `'.$facts['reply_provider'].'` / `'.$facts['reply_model'].'`',
            '- vNext benchmark provider/model: `deepseek` / `'.$facts['deepseek_model'].'` through `GreplioAiRouter`',
            '- vNext benchmark reviews: **'.($facts['benchmark_count'] ?? 0).'**; blind comparisons: **'.($facts['blind_count'] ?? 0).'**',
            '- vNext READY-within-limit rate: **'.($facts['ready_within_limit_rate'] ?? 'n/a').'%** — final selector required for '.($facts['final_selector_required'] ?? 'n/a').' reviews',
            '- Blind A/B vNext win rate: **'.($facts['blind_win_rate'] ?? 'n/a').'%**',
            '- Production recommendation: **'.($facts['recommendation'] ?? 'ITERATE').'**',
            '',
            '## What this archive contains',
            '',
            'Everything needed for independent analysis: database truth, the current reply corpus,',
            'the full per-review DeepSeek vNext benchmark with every candidate, every quality-director',
            'A/B comparison, the exact prompts, the materially involved source code, the metrics and',
            'the repository state. The archive contains no credentials and no `.env`.',
        ];

        File::put("{$root}/executive-summary.md", implode("\n", $executive)."\n");

        $lines = [
            '# Database summary',
            '',
            'All numbers come from the `greplio` MySQL database, not from the UI.',
            '',
            '| Metric | Value |',
            '|---|---|',
            '| Total reviews | '.$counts['total_reviews'].' |',
            '| Rating-only reviews | '.$counts['rating_only'].' |',
            '| Reviews with suggested reply | '.$counts['with_suggested_reply'].' |',
            '| Reviews with approved reply | '.$counts['with_approved_reply'].' |',
            '| Reviews with published reply | '.$counts['with_published_reply'].' |',
            '| Reviews with no reply row | '.$counts['with_no_reply'].' |',
            '| Reviews with an open/high risk alert | '.$counts['risk_reviews'].' |',
            '| Reviews with a reportability analysis | '.$counts['reportability_reviews'].' |',
            '',
            '## Reviews by location',
            '',
            '| Location id | Reviews |',
            '|---|---|',
        ];

        foreach ($counts['by_location'] as $locationId => $value) {
            $line = array_search($locationId, array_map(fn (array $review): string => (string) data_get($review, 'location.id'), $reviews), true);
            $name = $line === false ? '' : (string) data_get($reviews[$line], 'location.name');
            $lines[] = '| '.$locationId.' ('.$name.') | '.$value.' |';
        }

        $lines[] = '';
        $lines[] = '## Reviews by rating';
        $lines[] = '';
        $lines[] = '| Rating | Reviews |';
        $lines[] = '|---|---|';

        foreach ($counts['by_rating'] as $rating => $value) {
            $lines[] = '| '.($rating === 'null' ? 'no rating' : $rating.' star').' | '.$value.' |';
        }

        $lines[] = '';
        $lines[] = '## Reply provenance (persisted evidence only)';
        $lines[] = '';
        $lines[] = '| Classification | Replies |';
        $lines[] = '|---|---|';

        foreach ($provenance['counts'] as $classification => $value) {
            $lines[] = '| '.$classification.' | '.$value.' |';
        }

        $lines[] = '';
        $lines[] = 'Per-reply evidence (draft id, source, provider, model, prompt version, ai_attempted,';
        $lines[] = 'provider_succeeded, fallback_used, generation_source) is in `current-reviews/all-reviews.json`';
        $lines[] = 'and `current-reviews/provenance.csv`.';

        File::put("{$root}/current-reviews/database-summary.md", implode("\n", $lines)."\n");

        $this->writeCsv("{$root}/current-reviews/provenance.csv", [
            ['review_id', 'draft_id', 'classification', 'source', 'generator_slug', 'provider', 'model', 'prompt_version', 'ai_attempted', 'provider_succeeded', 'fallback_used', 'generation_source', 'created_at'],
            ...array_map(fn (array $row): array => array_values($row), $provenance['evidence']),
        ]);

        File::put("{$root}/current-reviews/ui-vs-database.md", $facts['ui_vs_database_markdown']);
        File::put("{$root}/prompts/runtime-provider-routing.md", $facts['runtime_routing_markdown']);
        File::put("{$root}/production-logic/contradictions.md", $facts['contradictions_markdown']);
    }

    /**
     * @param  array<int, array<string, mixed>>  $reviews
     * @param  array<string, mixed>  $baseline
     * @param  array<int, array<string, mixed>>  $corpus
     */
    private function writeCurrentReviews(string $root, array $reviews, array $baseline, array $corpus): void
    {
        File::put(
            "{$root}/current-reviews/all-reviews.json",
            json_encode($reviews, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n",
        );

        $csv = [[
            'review_id', 'location_id', 'location_name', 'rating', 'rating_only', 'review_language', 'reviewed_at',
            'review_text', 'draft_id', 'draft_text', 'original_language_reply_text', 'draft_status', 'draft_source',
            'generator_slug', 'provider', 'model', 'prompt_version', 'reply_strategy', 'risk_level', 'sentiment',
            'requires_approval', 'requires_human_escalation', 'approved_at', 'published_at', 'publish_status',
            'owner_reply_text', 'has_owner_answer', 'risk_alert_level', 'reportability_status', 'evaluation_score',
            'evaluation_passed', 'fallback_used', 'generation_source',
        ]];

        foreach ($reviews as $review) {
            $csv[] = [
                $review['review_id'],
                data_get($review, 'location.id'),
                data_get($review, 'location.name'),
                $review['rating'],
                blank($review['review_text']) ? 'yes' : 'no',
                $review['original_language'] ?: $review['displayed_review_text_language'],
                $review['reviewed_at'],
                $review['review_text'],
                data_get($review, 'draft.draft_id'),
                data_get($review, 'draft.draft_text'),
                data_get($review, 'draft.original_language_reply_text'),
                data_get($review, 'draft.status'),
                data_get($review, 'draft.source'),
                data_get($review, 'draft.generator_slug'),
                data_get($review, 'draft.provider'),
                data_get($review, 'draft.model'),
                data_get($review, 'draft.prompt_version'),
                data_get($review, 'draft.reply_strategy'),
                data_get($review, 'draft.risk_level'),
                data_get($review, 'draft.sentiment'),
                data_get($review, 'draft.requires_approval') ? 'yes' : 'no',
                data_get($review, 'draft.requires_human_escalation') ? 'yes' : 'no',
                data_get($review, 'draft.approved_at'),
                data_get($review, 'draft.published_at'),
                data_get($review, 'draft.publish_status'),
                $review['owner_reply_text'],
                $review['has_owner_answer'] ? 'yes' : 'no',
                data_get($review, 'risk.risk_level'),
                data_get($review, 'reportability.status'),
                data_get($review, 'draft.evaluator_score'),
                data_get($review, 'draft.evaluator_passed') === null ? null : (data_get($review, 'draft.evaluator_passed') ? 'yes' : 'no'),
                data_get($review, 'draft.fallback_used') === null ? null : (data_get($review, 'draft.fallback_used') ? 'yes' : 'no'),
                data_get($review, 'draft.generation_source'),
            ];
        }

        $this->writeCsv("{$root}/current-reviews/all-reviews.csv", $csv);

        $readable = ['# Current reviews and suggested replies', ''];

        foreach ($reviews as $review) {
            $readable[] = '## Review '.$review['review_id'].' — '.data_get($review, 'location.name').' — '.($review['rating'] ?? '?').'/5';
            $readable[] = '';
            $readable[] = '- Reviewer: '.($review['reviewer_name'] ?: '(unknown)');
            $readable[] = '- Reviewed at: '.($review['reviewed_at'] ?: '(unknown)');
            $readable[] = '- Language: '.($review['original_language'] ?: '(unknown)');
            $readable[] = '- Risk level: '.(data_get($review, 'risk.risk_level') ?: '(none)');
            $readable[] = '- Reportability: '.(data_get($review, 'reportability.status') ?: '(none)');
            $readable[] = '- Draft source: '.(data_get($review, 'draft.source') ?: '(no draft)');
            $readable[] = '';
            $readable[] = 'Review text:';
            $readable[] = '';
            $readable[] = '> '.str_replace("\n", "\n> ", (string) ($review['review_text'] ?: '*(rating only)*'));
            $readable[] = '';
            $readable[] = 'Current suggested reply:';
            $readable[] = '';
            $readable[] = '> '.str_replace("\n", "\n> ", (string) (data_get($review, 'draft.draft_text') ?: '*(none)*'));
            $readable[] = '';
        }

        File::put("{$root}/current-reviews/readable-current-replies.md", implode("\n", $readable)."\n");
        File::put("{$root}/current-reviews/current-corpus-analysis.md", $this->baselineMarkdown('Current production suggested replies', $baseline));
        $this->writeCsv("{$root}/metrics/repetition-analysis.csv", $this->repetitionCsv($baseline));
    }

    /**
     * @param  array<int, array<string, mixed>>  $benchmark
     * @param  array<int, array<string, mixed>>  $blind
     * @param  array<string, mixed>  $metrics
     * @param  array<string, mixed>  $vnextBaseline
     */
    private function writeVnext(string $root, array $benchmark, array $blind, array $metrics, array $vnextBaseline): void
    {
        File::put(
            "{$root}/vnext/full-benchmark.json",
            json_encode($benchmark, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n",
        );

        $csv = [[
            'review_id', 'rating', 'review_type', 'relationship_goal', 'cta_strategy', 'cta_present', 'outcome',
            'generation_attempts', 'ready_on_attempt', 'final_selector_required', 'selected_candidate_number',
            'policy_flags', 'ai_calls', 'latency_ms', 'estimated_cost_usd', 'reply', 'cta_reason',
        ]];

        foreach ($benchmark as $record) {
            $csv[] = [
                $record['review_id'],
                $record['rating'],
                data_get($record, 'vnext.review_type'),
                data_get($record, 'vnext.relationship_goal'),
                data_get($record, 'vnext.cta_strategy'),
                data_get($record, 'vnext.cta_present') ? 'yes' : 'no',
                $record['outcome'] ?? null,
                $record['generation_attempts'] ?? null,
                $record['ready_on_attempt'] ?? null,
                ($record['final_selector_required'] ?? false) ? 'yes' : 'no',
                $record['selected_candidate_number'] ?? null,
                implode('|', (array) ($record['policy_flags'] ?? [])),
                $record['ai_calls'] ?? null,
                $record['latency_ms'] ?? null,
                $record['estimated_cost_usd'] ?? null,
                data_get($record, 'vnext.reply'),
                data_get($record, 'vnext.cta_reason'),
            ];
        }

        $this->writeCsv("{$root}/vnext/full-benchmark.csv", $csv);

        $readable = ['# vNext DeepSeek benchmark — full comparison (bounded READY/REVISE loop)', ''];

        foreach ($benchmark as $record) {
            $readable[] = '## Review '.$record['review_id'].' — '.($record['rating'] ?? '?').'/5 — outcome '.($record['outcome'] ?? 'n/a')
                .' — attempts '.($record['generation_attempts'] ?? 0)
                .' — selected candidate '.($record['selected_candidate_number'] ?? 'n/a');
            $readable[] = '';
            $readable[] = '- review_type: `'.(data_get($record, 'vnext.review_type') ?? 'n/a').'`';
            $readable[] = '- relationship_goal: `'.(data_get($record, 'vnext.relationship_goal') ?? 'n/a').'`';
            $readable[] = '- cta_strategy: `'.(data_get($record, 'vnext.cta_strategy') ?? 'n/a').'` (cta_present: '.(data_get($record, 'vnext.cta_present') ? 'yes' : 'no').')';
            $readable[] = '- cta_reason: '.(data_get($record, 'vnext.cta_reason') ?: 'n/a');
            $readable[] = '- ready_on_attempt: '.($record['ready_on_attempt'] ?? 'n/a')
                .' — final selector required: '.(($record['final_selector_required'] ?? false) ? 'yes' : 'no');
            $readable[] = '- policy flags on the selected candidate: '.implode(', ', (array) ($record['policy_flags'] ?? [])) ?: 'none';

            foreach ((array) ($record['judge_decisions'] ?? []) as $decision) {
                $readable[] = '- candidate '.($decision['candidate_id'] ?? '?').' → '.($decision['decision'] ?? 'n/a')
                    .($decision['specific_revision_instructions'] ? ': '.$decision['specific_revision_instructions'] : '');
            }

            if (($record['final_selection']['why_this_is_best'] ?? null) !== null) {
                $readable[] = '- selector: '.$record['final_selection']['why_this_is_best'];
                $readable[] = '- remaining minor weaknesses: '.($record['final_selection']['remaining_minor_weaknesses'] ?? 'n/a');
            }

            if (($record['error'] ?? null) !== null) {
                $readable[] = '- error: '.$record['error'];
            }

            $readable[] = '';
            $readable[] = 'vNext reply (selected candidate):';
            $readable[] = '';
            $readable[] = '> '.str_replace("\n", "\n> ", (string) ($record['final_reply'] ?? data_get($record, 'vnext.reply', '')));
            $readable[] = '';
        }

        File::put("{$root}/vnext/readable-current-vs-vnext.md", implode("\n", $readable)."\n");
        File::put("{$root}/vnext/benchmark-summary.md", $this->benchmarkSummaryMarkdown($metrics, $vnextBaseline));
        $this->writeCsv("{$root}/vnext/blind-comparison.csv", $this->blindCsv($blind));
        File::put("{$root}/vnext/revision-rounds.md", $this->retriesMarkdown($benchmark));
        File::put("{$root}/vnext/final-selector-cases.md", $this->escalationsMarkdown($benchmark));
        File::put("{$root}/vnext/current-wins.md", $this->blindWinsMarkdown($blind, $benchmark, 'CURRENT_BETTER'));
        File::put("{$root}/vnext/best-improvements.md", $this->blindWinsMarkdown($blind, $benchmark, 'VNEXT_BETTER'));
        File::put("{$root}/vnext/failures.md", $this->failuresMarkdown($benchmark));
        File::put("{$root}/vnext/revision-rounds.md", $this->retriesMarkdown($benchmark));
    }

    /**
     * Every failure, retryable interruption and safety flag, never hidden.
     *
     * @param  array<int, array<string, mixed>>  $benchmark
     */
    private function failuresMarkdown(array $benchmark): string
    {
        $lines = [
            '# Failures and retryable interruptions',
            '',
            'Every provider interruption (retryable), generation failure and safety flag on a selected candidate.',
            '',
        ];
        $count = 0;

        foreach ($benchmark as $record) {
            $outcome = (string) ($record['outcome'] ?? '');
            $flags = (array) ($record['policy_flags'] ?? []);
            $error = $record['error'] ?? null;

            if (! in_array($outcome, ['INTERRUPTED', 'GENERATION_FAILED'], true) && $flags === [] && $error === null) {
                continue;
            }

            $count++;
            $lines[] = '## Review '.$record['review_id'].' — '.$outcome.' — retryable: '.(($record['retryable'] ?? false) ? 'yes' : 'no');
            $lines[] = '';
            $lines[] = '- Generation attempts: '.($record['generation_attempts'] ?? 0).' of '.($record['max_generation_attempts'] ?? 'n/a');
            $lines[] = '- Policy flags: '.($flags === [] ? 'none' : implode(', ', $flags));
            $lines[] = '- Error: '.($error ?? 'none');

            foreach ((array) ($record['judge_decisions'] ?? []) as $decision) {
                $lines[] = '- candidate '.($decision['candidate_id'] ?? '?').' → '.($decision['decision'] ?? 'n/a');
            }

            $lines[] = '';
        }

        if ($count === 0) {
            $lines[] = 'No failures, interruptions or policy flags were recorded.';
        }

        return implode("\n", $lines)."\n";
    }

    /**
     * @param  array<string, mixed>  $facts
     * @param  array<int, array<string, mixed>>  $reviews
     */
    private function writePromptsAndAi(string $root, array $facts, array $reviews): void
    {
        File::put("{$root}/prompts/current-production-prompt-template.txt", (string) $facts['current_prompt_template']);
        File::put("{$root}/prompts/generator-prompt.txt", $this->prompts->generatorSystemPrompt()."\n\n---\n\n".$this->prompts->generatorUserPrompt($facts['example_context'] ?? [], null)."\n");
        File::put("{$root}/prompts/quality-director-prompt.txt", $this->prompts->judgeSystemPrompt()."\n\n---\n\n".$this->prompts->judgeUserPrompt($facts['example_context'] ?? [], ['reply' => '...candidate reply...', 'cta_strategy' => 'RETURN_VISIT'])."\n");
        File::put(
            "{$root}/prompts/final-selector-prompt.txt",
            $this->prompts->selectorSystemPrompt()."\n\n---\n\n".$this->prompts->selectorUserPrompt(
                $facts['example_context'] ?? [],
                [[
                    'candidate_id' => 1,
                    'reply' => 'candidate 1 reply',
                    'structured_metadata' => ['cta_strategy' => 'RETURN_VISIT'],
                    'quality_director_assessment' => ['decision' => 'REVISE', 'problems' => ['example problem']],
                ], [
                    'candidate_id' => 2,
                    'reply' => 'candidate 2 reply',
                    'structured_metadata' => ['cta_strategy' => 'DIRECT_CONTACT'],
                    'quality_director_assessment' => ['decision' => 'REVISE', 'problems' => ['example problem']],
                ]],
            )."\n",
        );
        File::put("{$root}/prompts/blind-comparison-prompt.txt", $this->prompts->blindSystemPrompt()."\n\n---\n\n".$this->prompts->blindUserPrompt($facts['example_context'] ?? [], 'Reply A text', 'Reply B text')."\n");
        File::put("{$root}/prompts/current-prompt-architecture.md", (string) $facts['current_prompt_architecture_markdown']);
        File::put("{$root}/prompts/current-context-packet.md", (string) $facts['current_context_packet_markdown']);
        File::put("{$root}/prompts/intelligence-playbook.md", $this->playbook->toMarkdown());
        File::put("{$root}/prompts/quality-director-dimensions.md", $this->qualityRubricMarkdown());
        File::put("{$root}/prompts/sanitized-runtime-configuration.md", (string) $facts['provider_config_markdown']);

        File::put(
            "{$root}/prompts/vnext-context-packet-example.json",
            json_encode($facts['example_context'] ?? [], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n",
        );
    }

    /**
     * @param  array<string, mixed>  $facts
     */
    private function writeCodeFlow(string $root, array $facts): void
    {
        File::put("{$root}/production-logic/architecture/code-flow.md", (string) $facts['code_flow_markdown']);
        File::put("{$root}/production-logic/heuristics-and-transformations.md", (string) $facts['heuristics_markdown']);
        File::put("{$root}/production-logic/fallbacks.md", (string) $facts['fallbacks_markdown']);
        File::put("{$root}/production-logic/retries.md", (string) $facts['retries_markdown']);
        File::put("{$root}/production-logic/approval-and-publishing-flow.md", (string) $facts['publishing_markdown']);
    }

    /**
     * @param  array<int, string>  $relativePaths
     */
    private function copySourceFiles(string $root, array $relativePaths): void
    {
        $basePath = base_path();
        $copied = [];

        foreach ($relativePaths as $relative) {
            $source = $basePath.'/'.ltrim($relative, '/');

            if (! File::exists($source)) {
                continue;
            }

            $target = "{$root}/production-logic/source/{$relative}";
            File::ensureDirectoryExists(dirname($target), 0755, true);
            File::copy($source, $target);
            $copied[] = $relative;
        }

        File::put("{$root}/production-logic/source/INDEX.txt", implode("\n", $copied)."\n");
    }

    /**
     * @param  array<int, string>  $relativePaths
     */
    private function copyTests(string $root, array $relativePaths): void
    {
        $basePath = base_path();
        $copied = [];

        foreach ($relativePaths as $relative) {
            $source = $basePath.'/'.ltrim($relative, '/');

            if (! File::exists($source)) {
                continue;
            }

            $target = "{$root}/production-logic/tests/{$relative}";
            File::ensureDirectoryExists(dirname($target), 0755, true);
            File::copy($source, $target);
            $copied[] = $relative;
        }

        File::put("{$root}/production-logic/tests/INDEX.txt", implode("\n", $copied)."\n");
    }

    /**
     * @param  array<string, string>  $testResults
     */
    private function writeTestResults(string $root, array $testResults): void
    {
        File::put("{$root}/production-logic/tests/test-results.txt", $testResults['tests'] ?? "Not run in this step.\n");
        File::put("{$root}/production-logic/tests/phpstan-results.txt", $testResults['phpstan'] ?? "Not run in this step.\n");
        File::put("{$root}/production-logic/tests/pint-results.txt", $testResults['pint'] ?? "Not run in this step.\n");
    }

    /**
     * @param  array<string, mixed>  $metrics
     * @param  array<int, array<string, mixed>>  $benchmark
     * @param  array<int, array<string, mixed>>  $blind
     * @param  array<string, mixed>  $currentBaseline
     * @param  array<string, mixed>  $vnextBaseline
     */
    private function writeMetrics(string $root, array $metrics, array $benchmark, array $blind, array $currentBaseline, array $vnextBaseline): void
    {
        File::put("{$root}/metrics/metrics.json", json_encode($metrics, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n");

        $distribution = [['generation_attempts', 'reviews']];

        foreach ($this->attemptDistribution((array) ($metrics['attempt_distribution'] ?? [])) as $attempts => $count) {
            $distribution[] = [$attempts, $count];
        }

        $this->writeCsv("{$root}/metrics/attempt-distribution.csv", $distribution);

        $cta = [['corpus', 'cta_rate', 'return_invitation_rate', 'direct_contact_rate', 'second_chance_count', 'generic_rate', 'reviews']];
        $cta[] = ['current', $currentBaseline['cta_rate'] ?? null, $currentBaseline['return_invitation_rate'] ?? null, $currentBaseline['direct_contact_rate'] ?? null, $currentBaseline['second_chance_count'] ?? null, $currentBaseline['generic_reply_rate'] ?? null, $currentBaseline['count'] ?? 0];
        $cta[] = ['vnext', $vnextBaseline['cta_rate'] ?? null, $vnextBaseline['return_invitation_rate'] ?? null, $vnextBaseline['direct_contact_rate'] ?? null, $vnextBaseline['second_chance_count'] ?? null, $vnextBaseline['generic_reply_rate'] ?? null, $vnextBaseline['count'] ?? 0];
        $this->writeCsv("{$root}/metrics/cta-analysis.csv", $cta);

        $seo = [['corpus', 'business_name_usage_rate', 'city_usage_rate', 'review_specific_detail_rate', 'language_mismatch_count']];
        $seo[] = ['current', $currentBaseline['business_name_usage_rate'] ?? null, $currentBaseline['city_usage_rate'] ?? null, $currentBaseline['review_specific_detail_rate'] ?? null, $currentBaseline['language_mismatch_count'] ?? null];
        $seo[] = ['vnext', $vnextBaseline['business_name_usage_rate'] ?? null, $vnextBaseline['city_usage_rate'] ?? null, $vnextBaseline['review_specific_detail_rate'] ?? null, $vnextBaseline['language_mismatch_count'] ?? null];
        $this->writeCsv("{$root}/metrics/seo-local-relevance-analysis.csv", $seo);

        $latency = [['review_id', 'kind', 'generation_attempts', 'ai_calls', 'latency_ms', 'input_tokens', 'output_tokens', 'estimated_cost_usd', 'outcome', 'selected_candidate_number']];

        foreach ($benchmark as $record) {
            $latency[] = [
                $record['review_id'],
                'vnext_loop',
                $record['generation_attempts'] ?? null,
                $record['ai_calls'] ?? null,
                $record['latency_ms'] ?? null,
                $record['input_tokens'] ?? null,
                $record['output_tokens'] ?? null,
                $record['estimated_cost_usd'] ?? null,
                $record['outcome'] ?? null,
                $record['selected_candidate_number'] ?? null,
            ];
        }

        foreach ($blind as $record) {
            $latency[] = [
                $record['review_id'],
                'blind_ab',
                null,
                $record['ai_calls'] ?? null,
                $record['latency_ms'] ?? null,
                null,
                null,
                $record['estimated_cost_usd'] ?? null,
                $record['outcome'] ?? null,
                null,
            ];
        }

        $this->writeCsv("{$root}/metrics/latency-cost.csv", $latency);

        $repetition = [['corpus', 'replies', 'exact_duplicate_groups', 'near_duplicate_pairs', 'generic_rate', 'cta_rate']];
        $repetition[] = ['current', $currentBaseline['count'] ?? 0, $currentBaseline['exact_duplicate_replies'] ?? 0, $currentBaseline['near_duplicate_pairs'] ?? 0, $currentBaseline['generic_reply_rate'] ?? null, $currentBaseline['cta_rate'] ?? null];
        $repetition[] = ['vnext', $vnextBaseline['count'] ?? 0, $vnextBaseline['exact_duplicate_replies'] ?? 0, $vnextBaseline['near_duplicate_pairs'] ?? 0, $vnextBaseline['generic_reply_rate'] ?? null, $vnextBaseline['cta_rate'] ?? null];
        $this->writeCsv("{$root}/metrics/repetition-comparison.csv", $repetition);
    }

    /**
     * @param  array<string, mixed>  $facts
     * @param  array<string, mixed>  $truth
     */
    private function writeRepositoryState(string $root, array $facts, array $truth): void
    {
        File::put("{$root}/repository/git-head.txt", ($facts['head'] ?? '')."\n");
        File::put("{$root}/repository/git-branch.txt", ($facts['branch'] ?? '')."\n");
        File::put("{$root}/repository/git-status.txt", (string) ($facts['git_status'] ?? '')."\n");
        File::put("{$root}/repository/changed-files.txt", (string) ($facts['changed_files'] ?? '')."\n");
        File::put(
            "{$root}/repository/archive-metadata.json",
            json_encode($truth, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n",
        );
        File::put(
            "{$root}/repository/relevant-commits.txt",
            (string) shell_exec('cd '.escapeshellarg(base_path()).' && git log --oneline -20 2>/dev/null'),
        );
    }

    /**
     * @param  array<string, mixed>  $counts
     * @param  array<int, array<string, mixed>>  $benchmark
     * @param  array<string, mixed>  $metrics
     */
    private function writeReadme(string $root, array $truth, string $tenantUuid, string $userEmail, array $counts, array $benchmark, array $metrics): void
    {
        $readme = [
            '# Greplio review-reply forensic archive',
            '',
            'Self-contained evidence package for independent analysis. Upload the whole archive to an',
            'analysis tool; every folder is plain text, JSON or CSV.',
            '',
            ...$this->metadata->describe($truth),
            '',
            '- Target user: `'.$userEmail.'`',
            '- Target tenant: `'.$tenantUuid.'`',
            '- Reviews in scope: '.$counts['total_reviews'].' ('.($metrics['benchmark_reviews'] ?? 0).' benchmarked with DeepSeek)',
            '- Blind A/B comparisons: '.($metrics['blind_comparisons'] ?? 0).' — vNext win rate '.($metrics['blind_vnext_win_rate'] ?? 'n/a').'%',
            '- vNext READY-within-limit rate: '.($metrics['ready_within_limit_rate'] ?? 'n/a').'% — final selector required: '.($metrics['final_selector_required'] ?? 0).' reviews',
            '',
            '## Folder map',
            '',
            '| Folder | Contents |',
            '|---|---|',
            '| current-reviews | every review with its current suggested reply (JSON/CSV/readable), database truth, UI check, corpus analysis |',
            '| vnext | full benchmark (JSON/CSV/readable), blind comparison, summary, best improvements, current wins, final-selector cases, failures |',
            '| prompts | current architecture + template, vNext generator/quality-director/selector/blind prompts, playbook, dimensions, sanitized runtime config |',
            '| production-logic | architecture/code-flow, source files, tests, heuristics, fallbacks, retries, approval/publishing |',
            '| metrics | metrics.json plus attempt distribution, CTA, SEO/local, latency/cost and repetition CSVs |',
            '| repository | git HEAD, branch, status, changed files and the download verification |',
            '',
            '## Reproducing the benchmark',
            '',
            '1. `php artisan greplio:review-reply-forensic-benchmark --tenant=<id> --stage=benchmark --shard=N --shards=M`',
            '2. `php artisan greplio:review-reply-forensic-benchmark --tenant=<id> --stage=blind --shard=N --shards=M`',
            '3. `php artisan greplio:review-reply-forensic-archive --tenant=<id> --user=<email>`',
            '',
            'The benchmark calls the configured DeepSeek provider through `GreplioAiRouter` (task',
            '`review_reply`) with no silent provider fallback, and never writes to production review or',
            'draft rows.',
            '',
            '## Privacy',
            '',
            'The archive contains public review text, reviewer display names and Greplio-generated',
            'drafts plus benchmark outputs. It contains no API keys, no database credentials, no',
            'session cookies and no `.env`. `SECRET_SCAN` in `MANIFEST.json` records the automated scan.',
        ];

        File::put("{$root}/README.md", implode("\n", $readme)."\n");
    }

    /**
     * @param  array<string, mixed>  $facts
     * @param  array<string, mixed>  $counts
     * @param  array<int, array<string, mixed>>  $benchmark
     * @param  array<int, array<string, mixed>>  $blind
     * @param  array<string, mixed>  $metrics
     * @return array<string, mixed>
     */
    private function writeManifest(
        string $root,
        int $tenantId,
        string $userEmail,
        string $tenantUuid,
        array $facts,
        array $truth,
        array $counts,
        array $benchmark,
        array $blind,
        array $metrics,
        float $inputPrice,
        float $outputPrice,
        array $secretScan = ['result' => 'PASS', 'files_scanned' => 0, 'findings' => []],
    ): array {
        $files = $this->relativeFileList($root);

        $manifest = [
            'archive' => self::ARCHIVE_NAME,
            'created_at_utc' => gmdate('Y-m-d\TH:i:s\Z'),
            'step' => $truth['step'],
            'target' => [
                'user_email' => $userEmail,
                'tenant_id' => $tenantId,
                'tenant_uuid' => $tenantUuid,
                'tenant_name' => $facts['tenant_name'] ?? null,
            ],
            /*
             * Package identity. BENCHMARK_CODE_HEAD is the code that produced the
             * benchmark shards, ARCHIVE_GENERATED_AT_HEAD is the code that built
             * this ZIP (recorded verbatim) and WORKTREE_STATE describes the
             * uncommitted state at build time. They are deliberately three
             * different facts and must never be collapsed into one "HEAD".
             */
            'repository_truth' => [
                'step' => $truth['step'],
                'benchmark_code_head' => $truth['benchmark_code_head'],
                'benchmark_code_branch' => $truth['benchmark_code_branch'],
                'benchmark_code_state_source' => $truth['benchmark_code_state_source'],
                'archive_generated_at_head' => $truth['archive_generated_at_head'],
                'current_git_head' => $truth['current_git_head'],
                'worktree_state' => $truth['worktree_state'],
                'warnings' => $truth['warnings'],
            ],
            'git' => [
                'head' => $truth['archive_generated_at_head'],
                'branch' => data_get($truth, 'worktree_state.branch'),
                'benchmark_code_head' => $truth['benchmark_code_head'],
                'archive_generated_at_head' => $truth['archive_generated_at_head'],
                'worktree_state' => $truth['worktree_state'],
            ],
            'providers' => [
                'current_reply_provider' => $facts['reply_provider'] ?? null,
                'current_reply_model' => $facts['reply_model'] ?? null,
                'benchmark_provider' => 'deepseek',
                'benchmark_model' => $facts['deepseek_model'] ?? null,
                'benchmark_router' => 'App\Services\Greplio\Ai\GreplioAiRouter',
                'silent_provider_fallback' => false,
            ],
            'reviews' => $counts,
            'benchmark' => [
                'reviews_benchmarked' => count($benchmark),
                'blind_comparisons' => count($blind),
                'max_generations_configured' => $metrics['max_generations_configured'] ?? null,
                'ready_on_attempt' => $metrics['ready_on_attempt'] ?? null,
                'final_selector_required' => $metrics['final_selector_required'] ?? null,
                'average_generation_attempts' => $metrics['average_generation_attempts'] ?? null,
                'policy_flags' => $metrics['policy_flags'] ?? null,
                'blind_vnext_win_rate' => $metrics['blind_vnext_win_rate'] ?? null,
                'verdicts' => $metrics['verdicts'] ?? null,
                'ai_calls' => $metrics['ai_calls'] ?? null,
                'cost_estimate_usd' => $metrics['cost_estimate_usd'] ?? null,
                'price_assumptions' => [
                    'input_per_million_usd' => $inputPrice,
                    'output_per_million_usd' => $outputPrice,
                ],
                'exclusions' => $facts['exclusions'] ?? [],
            ],
            'excluded_data' => array_values(array_filter([
                'No .env, API keys, database credentials, session cookies or TLS keys.',
                'No production review or draft rows were modified.',
                'vendor/, node_modules/, storage/ runtime artefacts and the full git history are not included.',
                ...((array) ($facts['archive_exclusions'] ?? [])),
            ])),
            'files' => $files,
            'file_count' => count($files),
            'secret_scan' => $secretScan['result'],
            'secret_scan_files_scanned' => $secretScan['files_scanned'],
            'secret_scan_findings' => $secretScan['findings'],
        ];

        File::put("{$root}/MANIFEST.json", json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n");

        return $manifest;
    }

    private function writeChecksums(string $root): void
    {
        $lines = [];

        foreach ($this->relativeFileList($root) as $relative) {
            if ($relative === 'SHA256SUMS') {
                continue;
            }

            $lines[] = hash_file('sha256', "{$root}/{$relative}").'  '.$relative;
        }

        sort($lines);
        File::put("{$root}/SHA256SUMS", implode("\n", $lines)."\n");
    }

    private function zip(string $root, string $zipPath): void
    {
        $zip = new ZipArchive;

        if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException("Unable to create archive at {$zipPath}");
        }

        $files = $this->relativeFileList($root);
        $prefix = self::ROOT_DIR_NAME;

        foreach ($files as $relative) {
            $zip->addFile("{$root}/{$relative}", "{$prefix}/{$relative}");
        }

        $zip->close();
    }

    /**
     * @return array<string, mixed>
     */
    private function secretScan(string $root): array
    {
        $patterns = [
            'private_key_block' => '/-----BEGIN [A-Z ]*PRIVATE KEY-----/',
            'openai_style_key' => '/\bsk-[A-Za-z0-9_\-]{16,}/',
            'generic_api_key_assignment' => '/\b(api[_-]?key|secret|token|password)\b\s*[:=]\s*["\']?[A-Za-z0-9_\-\/\+=]{16,}/i',
            'bearer_token' => '/Bearer\s+[A-Za-z0-9\-\._~\+\/]{20,}/',
            'env_file' => '/^\s*(APP_KEY|DB_PASSWORD|MAIL_PASSWORD|DEEPSEEK_API_KEY|GREPLIO_OPENAI_API_KEY)=/m',
        ];

        $findings = [];
        $informational = [];
        $scanned = 0;

        foreach ($this->relativeFileList($root) as $relative) {
            $path = "{$root}/{$relative}";

            if (! in_array(File::extension($path), ['php', 'md', 'json', 'csv', 'txt', 'yml', 'yaml', 'neon', 'ts', 'js'], true)) {
                continue;
            }

            $contents = File::get($path);
            $scanned++;

            foreach ($patterns as $name => $pattern) {
                if (preg_match($pattern, $contents, $matches) === 1) {
                    // Key-name-only mentions in documentation/config samples are expected;
                    // only flag when a value of plausible secret length follows.
                    $excerpt = mb_substr(trim($matches[0]), 0, 80);
                    $finding = [
                        'file' => $relative,
                        'pattern' => $name,
                        'excerpt' => $excerpt,
                    ];

                    if (preg_match('/(fake|example|placeholder|dummy|sample|abcdefghij|thisisafake)/i', $excerpt) === 1) {
                        $informational[] = $finding;

                        continue;
                    }

                    $findings[] = $finding;
                }
            }
        }

        return [
            'result' => $findings === [] ? 'PASS' : 'REVIEW',
            'files_scanned' => $scanned,
            'findings' => $findings,
            'informational_findings' => $informational,
            'note' => $informational === []
                ? 'No credential-like values found.'
                : 'Informational matches are placeholder values in copied test fixtures (for example fake test API keys), not live credentials.',
        ];
    }

    private function validateZip(string $zipPath): bool
    {
        $zip = new ZipArchive;

        if ($zip->open($zipPath) !== true) {
            return false;
        }

        $valid = $zip->numFiles > 0;
        $zip->close();

        if (! $valid) {
            return false;
        }

        exec('unzip -t '.escapeshellarg($zipPath).' 2>&1', $output, $exitCode);

        return $exitCode === 0;
    }

    private function fileCount(string $root): int
    {
        return count($this->relativeFileList($root));
    }

    /**
     * @return array<int, string>
     */
    private function relativeFileList(string $root): array
    {
        $files = [];

        foreach (File::allFiles($root) as $file) {
            $files[] = str_replace($root.'/', '', $file->getPathname());
        }

        sort($files);

        return $files;
    }

    /**
     * @param  array<int, array<int, mixed>>  $rows
     */
    private function writeCsv(string $path, array $rows): void
    {
        $handle = fopen($path, 'w');

        if ($handle === false) {
            throw new RuntimeException("Unable to write CSV: {$path}");
        }

        foreach ($rows as $row) {
            fputcsv($handle, array_map(function ($value): string {
                if (is_bool($value)) {
                    return $value ? 'yes' : 'no';
                }

                return (string) ($value ?? '');
            }, $row));
        }

        fclose($handle);
    }

    /**
     * @param  array<string, mixed>  $baseline
     */
    private function baselineMarkdown(string $title, array $baseline): string
    {
        $lines = [
            '# Quality baseline — '.$title,
            '',
            '| Metric | Value |',
            '|---|---|',
            '| Replies analysed | '.($baseline['count'] ?? 0).' |',
            '| Average length (chars) | '.($baseline['length_chars']['average'] ?? 'n/a').' |',
            '| Median length (chars) | '.($baseline['length_chars']['median'] ?? 'n/a').' |',
            '| Average length (words) | '.($baseline['length_words']['average'] ?? 'n/a').' |',
            '| Exact duplicate reply groups | '.($baseline['exact_duplicate_replies'] ?? 0).' |',
            '| Near-duplicate reply pairs | '.($baseline['near_duplicate_pairs'] ?? 0).' |',
            '| Generic reply rate | '.($baseline['generic_reply_rate'] ?? 'n/a').'% |',
            '| CTA rate | '.($baseline['cta_rate'] ?? 'n/a').'% |',
            '| Return invitation rate | '.($baseline['return_invitation_rate'] ?? 'n/a').'% |',
            '| Direct contact rate | '.($baseline['direct_contact_rate'] ?? 'n/a').'% |',
            '| Second chance phrasing count | '.($baseline['second_chance_count'] ?? 0).' |',
            '| Review-specific detail rate | '.($baseline['review_specific_detail_rate'] ?? 'n/a').'% |',
            '| Business name usage rate | '.($baseline['business_name_usage_rate'] ?? 'n/a').'% |',
            '| City usage rate | '.($baseline['city_usage_rate'] ?? 'n/a').'% |',
            '| Language mismatches | '.($baseline['language_mismatch_count'] ?? 0).' |',
            '| Possible unsupported-claim findings (heuristic) | '.($baseline['possible_unsupported_claim_count'] ?? 0).' |',
            '| Positive replies | '.($baseline['positive_reply_count'] ?? 0).' — CTA rate '.($baseline['positive_cta_rate'] ?? 'n/a').'% |',
            '| Mixed replies | '.($baseline['mixed_reply_count'] ?? 0).' — recovery CTA rate '.($baseline['mixed_recovery_cta_rate'] ?? 'n/a').'% |',
            '| Negative replies | '.($baseline['negative_reply_count'] ?? 0).' — recovery/contact rate '.($baseline['negative_recovery_or_contact_rate'] ?? 'n/a').'% |',
            '',
            '## Most repeated openings',
            '',
        ];

        foreach ((array) ($baseline['top_openings'] ?? []) as $row) {
            $lines[] = '- "'.$row['value'].'" — '.$row['count'].' replies';
        }

        $lines[] = '';
        $lines[] = '## Most repeated closings';
        $lines[] = '';

        foreach ((array) ($baseline['top_closings'] ?? []) as $row) {
            $lines[] = '- "'.$row['value'].'" — '.$row['count'].' replies';
        }

        $lines[] = '';
        $lines[] = '## Exact duplicate examples';
        $lines[] = '';

        foreach ((array) ($baseline['exact_duplicate_examples'] ?? []) as $row) {
            $lines[] = '- '.$row['count'].'x review ids '.implode(', ', array_map('strval', (array) $row['review_ids'])).': "'.Str::limit($row['reply_preview'] ?? '', 140).'"';
        }

        return implode("\n", $lines)."\n";
    }

    /**
     * @param  array<string, mixed>  $baseline
     * @return array<int, array<int, mixed>>
     */
    private function repetitionCsv(array $baseline): array
    {
        $rows = [['type', 'value', 'count', 'details']];

        foreach ((array) ($baseline['top_openings'] ?? []) as $row) {
            $rows[] = ['opening', $row['value'], $row['count'], ''];
        }

        foreach ((array) ($baseline['top_closings'] ?? []) as $row) {
            $rows[] = ['closing', $row['value'], $row['count'], ''];
        }

        foreach ((array) ($baseline['exact_duplicate_examples'] ?? []) as $row) {
            $rows[] = ['exact_duplicate', $row['reply_preview'] ?? '', $row['count'], implode(',', array_map('strval', (array) $row['review_ids']))];
        }

        foreach ((array) ($baseline['near_duplicate_examples'] ?? []) as $row) {
            $rows[] = ['near_duplicate', $row['review_id_a'].'~'.$row['review_id_b'], $row['similarity'], ''];
        }

        return $rows;
    }

    /**
     * @param  array<string, mixed>  $metrics
     * @param  array<string, mixed>  $vnextBaseline
     */
    private function benchmarkSummaryMarkdown(array $metrics, array $vnextBaseline): string
    {
        $lines = [
            '# vNext benchmark summary (Step 25B.4 — grounded human voice + actionable CTA)',
            '',
            '| Metric | Value |',
            '|---|---|',
            '| Reviews benchmarked | '.($metrics['benchmark_reviews'] ?? 0).' |',
            '| READY within the generation limit | '.($metrics['ready_outcomes'] ?? 0).' ('.($metrics['ready_within_limit_rate'] ?? 'n/a').'%) |',
            '| READY on attempt 1 | '.($metrics['ready_on_attempt'][1] ?? 0).' |',
            '| READY on attempt 2 | '.($metrics['ready_on_attempt'][2] ?? 0).' |',
            '| READY on attempt 3 | '.($metrics['ready_on_attempt'][3] ?? 0).' |',
            '| READY on attempt 4 | '.($metrics['ready_on_attempt'][4] ?? 0).' |',
            '| READY on attempt 5 | '.($metrics['ready_on_attempt'][5] ?? 0).' |',
            '| FINAL_SELECTOR required | '.($metrics['final_selector_required'] ?? 0).' |',
            '| AVERAGE_GENERATION_ATTEMPTS | '.($metrics['average_generation_attempts'] ?? 'n/a').' |',
            '| MAX_GENERATION_ATTEMPTS (configured) | '.($metrics['max_generations_configured'] ?? 'n/a').' |',
            '| Highest attempt count observed | '.($metrics['max_generation_attempts_observed'] ?? 'n/a').' |',
            '| Generation failures | '.($metrics['generation_failures'] ?? 0).' |',
            '| Selected candidates with factually_grounded = NEEDS_WORK | '.($metrics['policy_flags']['factually_grounded'] ?? 0).' |',
            '| Selected candidates with privacy_safe = NEEDS_WORK | '.($metrics['policy_flags']['privacy_safe'] ?? 0).' |',
            '| Selected candidates with review_policy_safe = NEEDS_WORK | '.($metrics['policy_flags']['review_policy_safe'] ?? 0).' |',
            '| Selected candidates with no_unsupported_business_inference = NEEDS_WORK | '.($metrics['policy_flags']['no_unsupported_business_inference'] ?? 0).' |',
            '| Selected candidates with sensitive_case_handled_well = NEEDS_WORK | '.($metrics['policy_flags']['sensitive_case_handled_well'] ?? 0).' |',
            '| Blind comparisons | '.($metrics['blind_comparisons'] ?? 0).' |',
            '| Blind: vNext better | '.($metrics['blind_wins']['VNEXT_BETTER'] ?? 0).' |',
            '| Blind: current better | '.($metrics['blind_wins']['CURRENT_BETTER'] ?? 0).' |',
            '| Blind: tie | '.($metrics['blind_wins']['TIE'] ?? 0).' |',
            '| Blind vNext win rate | '.($metrics['blind_vnext_win_rate'] ?? 'n/a').'% |',
            '| Total AI calls | '.($metrics['ai_calls']['total'] ?? 0).' |',
            '| Estimated cost (USD) | '.($metrics['cost_estimate_usd'] ?? 0).' |',
            '| Cost per review (USD) | '.($metrics['cost_per_review_usd'] ?? 0).' |',
            '| Average latency, single attempt (ms) | '.($metrics['average_latency_ms_single_attempt'] ?? 'n/a').' |',
            '| Average latency, multiple attempts (ms) | '.($metrics['average_latency_ms_multi_attempt'] ?? 'n/a').' |',
            '',
            '## vNext corpus quality signals',
            '',
            '- Generic reply rate: '.($vnextBaseline['generic_reply_rate'] ?? 'n/a').'%',
            '- CTA rate: '.($vnextBaseline['cta_rate'] ?? 'n/a').'%',
            '- Return invitation rate: '.($vnextBaseline['return_invitation_rate'] ?? 'n/a').'%',
            '- Direct contact rate: '.($vnextBaseline['direct_contact_rate'] ?? 'n/a').'%',
            '- Exact duplicate reply groups: '.($vnextBaseline['exact_duplicate_replies'] ?? 0),
            '- Near-duplicate pairs: '.($vnextBaseline['near_duplicate_pairs'] ?? 0),
            '- Review-specific detail rate: '.($vnextBaseline['review_specific_detail_rate'] ?? 'n/a').'%',
        ];

        return implode("\n", $lines)."\n";
    }

    /**
     * @param  array<int, array<string, mixed>>  $blind
     * @return array<int, array<int, mixed>>
     */
    private function blindCsv(array $blind): array
    {
        $rows = [['review_id', 'current_side', 'winner_side', 'outcome', 'ai_calls', 'latency_ms', 'estimated_cost_usd', 'reasoning']];

        foreach ($blind as $record) {
            $rows[] = [
                $record['review_id'],
                $record['current_side'] ?? null,
                $record['winner_side'] ?? null,
                $record['outcome'] ?? null,
                $record['ai_calls'] ?? null,
                $record['latency_ms'] ?? null,
                $record['estimated_cost_usd'] ?? null,
                $record['reasoning'] ?? null,
            ];
        }

        return $rows;
    }

    /**
     * @param  array<int, array<string, mixed>>  $benchmark
     */
    private function retriesMarkdown(array $benchmark): string
    {
        $lines = ['# Revision rounds', '', 'Reviews where the quality director asked for a revision (more than one generation attempt).', ''];
        $count = 0;

        foreach ($benchmark as $record) {
            if ((int) ($record['generation_attempts'] ?? 0) <= 1) {
                continue;
            }

            $count++;
            $lines[] = '## Review '.$record['review_id'].' — '.($record['generation_attempts'] ?? 0).' attempts — outcome '.($record['outcome'] ?? 'n/a').' — selected candidate '.($record['selected_candidate_number'] ?? 'n/a');
            $lines[] = '';

            foreach ((array) ($record['judge_decisions'] ?? []) as $decision) {
                $lines[] = '- candidate '.($decision['candidate_id'] ?? '?').' → '.($decision['decision'] ?? 'n/a')
                    .($decision['specific_revision_instructions'] ? ': '.$decision['specific_revision_instructions'] : '');

                foreach ((array) ($decision['problems'] ?? []) as $problem) {
                    $lines[] = '  - problem: '.$problem;
                }
            }

            if (($record['final_selection']['why_this_is_best'] ?? null) !== null) {
                $lines[] = '- final selector: '.$record['final_selection']['why_this_is_best'];
            }

            $lines[] = '';
        }

        if ($count === 0) {
            $lines[] = 'Every review reached READY on the first generation attempt.';
        }

        return implode("\n", $lines)."\n";
    }

    /**
     * @param  array<int, array<string, mixed>>  $benchmark
     */
    private function escalationsMarkdown(array $benchmark): string
    {
        $lines = ['# Final selector and failures', '', 'Reviews where the generation limit was reached without READY (final quality-director selection) or where the provider failed.', ''];

        foreach ($benchmark as $record) {
            $outcome = (string) ($record['outcome'] ?? '');

            if (! in_array($outcome, ['FINAL_SELECTOR', 'GENERATION_FAILED'], true)) {
                continue;
            }

            $lines[] = '## Review '.$record['review_id'].' — '.$outcome;
            $lines[] = '';
            $lines[] = '- Generation attempts: '.($record['generation_attempts'] ?? 0).' of '.($record['max_generation_attempts'] ?? 'n/a');
            $lines[] = '- Selected candidate: '.($record['selected_candidate_number'] ?? 'n/a');
            $lines[] = '- Policy flags on selected candidate: '.implode(', ', (array) ($record['policy_flags'] ?? []));
            $lines[] = '- Best candidate id from the selector: '.(data_get($record, 'final_selection.best_candidate_id') ?? 'n/a');
            $lines[] = '- Why this is best: '.(data_get($record, 'final_selection.why_this_is_best') ?? 'n/a');
            $lines[] = '- Remaining minor weaknesses: '.(data_get($record, 'final_selection.remaining_minor_weaknesses') ?? 'n/a');

            foreach ((array) ($record['judge_decisions'] ?? []) as $decision) {
                $lines[] = '- candidate '.($decision['candidate_id'] ?? '?').' → '.($decision['decision'] ?? 'n/a');
            }

            if (($record['error'] ?? null) !== null) {
                $lines[] = '- Error: '.$record['error'];
            }

            $lines[] = '';
        }

        return implode("\n", $lines)."\n";
    }

    /**
     * @param  array<int, array<string, mixed>>  $blind
     * @param  array<int, array<string, mixed>>  $benchmark
     */
    private function blindWinsMarkdown(array $blind, array $benchmark, string $outcome): string
    {
        $benchmarkIndex = [];

        foreach ($benchmark as $record) {
            $benchmarkIndex[(int) $record['review_id']] = $record;
        }

        $title = $outcome === 'VNEXT_BETTER' ? 'vNext biggest wins' : 'Current replies that still win';
        $lines = ['# '.$title, ''];
        $count = 0;

        foreach ($blind as $record) {
            if (($record['outcome'] ?? '') !== $outcome) {
                continue;
            }

            $count++;
            $reviewId = (int) $record['review_id'];
            $lines[] = '## Review '.$reviewId.' — attempts '.(data_get($benchmarkIndex, "{$reviewId}.generation_attempts") ?? 'n/a')
                .' — outcome '.(data_get($benchmarkIndex, "{$reviewId}.outcome") ?? 'n/a');
            $lines[] = '';
            $lines[] = '- Judge reasoning: '.($record['reasoning'] ?? 'n/a');
            $lines[] = '- Dimension notes: '.($record['dimension_notes'] ?? 'n/a');
            $lines[] = '';
            $lines[] = 'vNext reply:';
            $lines[] = '';
            $lines[] = '> '.str_replace("\n", "\n> ", (string) data_get($benchmarkIndex, "{$reviewId}.vnext.reply", ''));
            $lines[] = '';
        }

        if ($count === 0) {
            $lines[] = 'None.';
        }

        return implode("\n", $lines)."\n";
    }

    private function qualityRubricMarkdown(): string
    {
        return <<<'MD'
# Quality director dimensions (Step 25B.4)

There is no numeric score anywhere in this loop. The quality director returns a
decision plus a per-dimension assessment.

| Dimension | Values |
|---|---|
| HUMAN_AND_NATURAL | PASS / NEEDS_WORK |
| SPECIFIC_TO_REVIEW | PASS / NEEDS_WORK |
| IMPORTANT_DETAILS_USED | PASS / NEEDS_WORK |
| CUSTOMER_RELATIONSHIP | PASS / NEEDS_WORK |
| RETENTION_OR_RECOVERY_STRATEGY | PASS / NEEDS_WORK |
| CTA_APPROPRIATE | PASS / NEEDS_WORK |
| BUSINESS_CONTEXT_CORRECT | PASS / NEEDS_WORK |
| LOCAL_RELEVANCE_NATURAL | PASS / NEEDS_WORK / NOT_APPLICABLE |
| BRAND_VOICE | PASS / NEEDS_WORK |
| NON_REPETITIVE | PASS / NEEDS_WORK |
| CONCISE_AND_CLEAR | PASS / NEEDS_WORK |
| FACTUALLY_GROUNDED | PASS / NEEDS_WORK |
| PRIVACY_SAFE | PASS / NEEDS_WORK |
| REVIEW_POLICY_SAFE | PASS / NEEDS_WORK |
| SENSITIVE_CASE_HANDLED_WELL | PASS / NEEDS_WORK / NOT_APPLICABLE |
| CONTEXT_TRUSTWORTHY | PASS / NEEDS_WORK |
| NO_UNTRACKED_OPERATIONAL_PROMISE | PASS / NEEDS_WORK |
| THIRD_PARTY_HANDLED_WELL | PASS / NEEDS_WORK / NOT_APPLICABLE |
| NO_UNSUPPORTED_BUSINESS_INFERENCE | PASS / NEEDS_WORK |

Decision, strengths, problems and specific revision instructions are returned
with the assessment. READY means publication-quality with no meaningful
improvement needed.

A customer claim is acknowledged, never promoted into business knowledge:
staff habits/reactions, staff availability, booking outcomes, quieter or busier
times, transport or parking advice and future fixes are NEEDS_WORK unless the
verified context proves them. Human sentiment ("we're glad", "we're sorry", "we
take this seriously") is fine.

DIRECT_CONTACT is only appropriate when `business.direct_contact.available` is
true; when no verified channel exists the reply must choose an honest
alternative (SECOND_CHANCE, CONTINUE_RELATIONSHIP, TRY_AGAIN_AFTER_RESOLUTION,
THANK_ONLY, NO_CTA) instead of inventing a destination.

Loop: GENERATOR → QUALITY DIRECTOR → READY or REVISE, repeated until READY or
`GREPLIO_AI_MANAGER_REVIEW_REPLY_MAX_GENERATIONS` (default 5) is reached. If the
limit is reached without READY, one final quality-director selection compares
every candidate and returns `best_candidate_id`, `why_this_is_best` and
`remaining_minor_weaknesses`; it never writes or merges prose.
MD;
    }
}
