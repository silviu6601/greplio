<?php

namespace App\Services\Greplio\Forensics;

use Illuminate\Support\Facades\File;
use RuntimeException;
use ZipArchive;

/**
 * Step 25C.0 — live full-tenant regeneration archive.
 *
 * A controlled DEV QA batch replaces the visible AI suggested replies of one
 * tenant, so the exact before/after state has to be reviewable by a human and by
 * an independent reviewer: every review with its reply before, the same review
 * with the regenerated reply, the per-review comparison, the runtime facts and
 * the captured UI screenshots, in one downloadable package.
 *
 * The package reads existing production data only; it never generates a reply,
 * never publishes anything and contains no credentials.
 */
final class ReviewReplyLiveArchiveService
{
    public const ARCHIVE_NAME = 'greplio-review-reply-live-step25c0.zip';

    public const ROOT_DIR_NAME = 'greplio-review-reply-live-step25c0';

    public const STAGE_BEFORE = 'before';

    public const STAGE_AFTER = 'after';

    /** Generation trigger recorded on every draft written by the live batch. */
    public const LIVE_TRIGGER = 'step25c0_live_regeneration';

    public function __construct(
        private readonly ReviewReplyForensicDataService $data,
        private readonly ReviewReplyForensicArchiveMetadata $metadata = new ReviewReplyForensicArchiveMetadata,
    ) {}

    public function archivePath(): string
    {
        $configured = config('services.greplio.review_reply_live_archive_path');

        return is_string($configured) && $configured !== ''
            ? $configured
            : $this->baseDir().'/'.self::ARCHIVE_NAME;
    }

    public function baseDir(): string
    {
        $configured = config('services.greplio.review_reply_live_archive_dir');

        return is_string($configured) && $configured !== ''
            ? $configured
            : storage_path('app/greplio/review/private/live-step25c0');
    }

    /**
     * Writes one immutable snapshot of every review of the tenant.
     *
     * @return array<string, mixed>
     */
    public function snapshot(int $tenantId, string $stage): array
    {
        $this->assertStage($stage);

        $reviews = $this->data->reviews($tenantId);
        $rows = array_map(fn (array $review): array => $this->flatRow($review), $reviews);
        $directory = $this->baseDir()."/{$stage}";
        File::ensureDirectoryExists($directory, 0755, true);

        File::put("{$directory}/all-reviews-{$stage}.json", json_encode([
            'stage' => $stage,
            'generated_at_utc' => gmdate('Y-m-d\TH:i:s\Z'),
            'tenant_id' => $tenantId,
            'total_reviews' => count($reviews),
            'counts' => $this->data->counts($reviews),
            'reviews' => $reviews,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n");

        File::put("{$directory}/all-reviews-{$stage}.csv", $this->csv($rows));

        return [
            'stage' => $stage,
            'directory' => $directory,
            'total_reviews' => count($rows),
            'rows' => $rows,
        ];
    }

    /**
     * Builds the downloadable package from the stored snapshots plus the current
     * runtime facts and the captured UI screenshots.
     *
     * @param  array<string, mixed>  $runtime
     * @param  array<int, string>  $screenshots  absolute file paths
     * @return array<string, mixed>
     */
    public function build(int $tenantId, string $userEmail, array $runtime = [], array $screenshots = []): array
    {
        $beforeFile = $this->baseDir().'/'.self::STAGE_BEFORE.'/all-reviews-before.json';
        $afterFile = $this->baseDir().'/'.self::STAGE_AFTER.'/all-reviews-after.json';

        if (! File::exists($beforeFile) || ! File::exists($afterFile)) {
            throw new RuntimeException('Both the before and after snapshots are required before the live archive can be built.');
        }

        $before = $this->decodeSnapshot($beforeFile);
        $after = $this->decodeSnapshot($afterFile);
        $beforeRows = array_map(fn (array $review): array => $this->flatRow($review), $before['reviews']);
        $afterRows = array_map(fn (array $review): array => $this->flatRow($review), $after['reviews']);
        $summary = $this->summary($beforeRows, $afterRows, $runtime);
        $truth = $this->metadata->truth([
            'head' => trim((string) shell_exec('cd '.escapeshellarg(base_path()).' && git rev-parse HEAD 2>/dev/null')),
            'branch' => trim((string) shell_exec('cd '.escapeshellarg(base_path()).' && git branch --show-current 2>/dev/null')),
            'git_status' => (string) shell_exec('cd '.escapeshellarg(base_path()).' && git status --short 2>/dev/null'),
        ]);
        $this->metadata->assertTruthful($truth);

        $root = $this->baseDir().'/'.self::ROOT_DIR_NAME;

        if (File::isDirectory($root)) {
            File::deleteDirectory($root);
        }

        foreach (['before', 'after', 'comparison', 'runtime', 'ui'] as $folder) {
            File::ensureDirectoryExists("{$root}/{$folder}", 0755, true);
        }

        File::copy($beforeFile, "{$root}/before/all-reviews-before.json");
        File::copy($this->baseDir().'/'.self::STAGE_BEFORE.'/all-reviews-before.csv', "{$root}/before/all-reviews-before.csv");
        File::copy($afterFile, "{$root}/after/all-reviews-after.json");
        File::copy($this->baseDir().'/'.self::STAGE_AFTER.'/all-reviews-after.csv', "{$root}/after/all-reviews-after.csv");

        File::put("{$root}/after/readable-after-replies.md", $this->readableReplies($after['reviews']));
        File::put("{$root}/comparison/before-vs-after.csv", $this->csv($this->comparisonRows($beforeRows, $afterRows), [
            'review_id', 'location_name', 'rating', 'review_language', 'review_text',
            'reply_changed', 'before_source', 'before_engine', 'before_goal', 'before_cta', 'before_reply',
            'after_source', 'after_engine', 'after_provider', 'after_model', 'after_goal', 'after_cta',
            'after_attempts', 'after_ready_on_attempt', 'after_decision', 'after_policy_flags', 'after_reply',
        ]));
        File::put("{$root}/comparison/regeneration-summary.md", $this->summaryMarkdown($summary, $truth, $userEmail, $tenantId));
        File::put("{$root}/comparison/failures-skips-retries.md", $this->skipsMarkdown($summary, $afterRows));

        File::put("{$root}/runtime/engine-config-sanitized.md", $this->engineConfigMarkdown($runtime));
        File::put("{$root}/runtime/horizon-status.txt", (string) ($runtime['horizon_status'] ?? 'not captured')."\n");
        File::put("{$root}/runtime/queue-summary.txt", (string) ($runtime['queue_summary'] ?? 'not captured')."\n");
        File::put("{$root}/runtime/repository-state.txt", (string) ($runtime['repository_state'] ?? 'not captured')."\n");

        $captured = 0;

        foreach ($screenshots as $screenshot) {
            if (File::exists($screenshot)) {
                File::copy($screenshot, "{$root}/ui/".basename($screenshot));
                $captured++;
            }
        }

        $secretScan = $this->secretScan($root);
        File::put("{$root}/secret-scan.json", json_encode($secretScan, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");

        $readme = $this->readme($tenantId, $userEmail, $truth, $summary);
        File::put("{$root}/README.md", $readme);

        $manifest = [
            'archive' => self::ARCHIVE_NAME,
            'created_at_utc' => gmdate('Y-m-d\TH:i:s\Z'),
            'step' => $truth['step'],
            'purpose' => 'Live full-tenant regeneration of DEV AI suggested replies through the production review-reply intelligence engine.',
            'target' => [
                'user_email' => $userEmail,
                'tenant_id' => $tenantId,
            ],
            'repository_truth' => $truth,
            'engine' => [
                'engine' => $runtime['engine'] ?? null,
                'provider' => $runtime['provider'] ?? null,
                'model' => $runtime['model'] ?? null,
                'protocol' => $runtime['protocol'] ?? null,
                'max_generations' => $runtime['max_generations'] ?? null,
                'reasoning_effort' => $runtime['reasoning_effort'] ?? null,
                'queue' => $runtime['queue'] ?? null,
                'retry_after_seconds' => $runtime['retry_after'] ?? null,
                'job_timeout_seconds' => $runtime['job_timeout'] ?? null,
                'horizon_supervisor_timeout_seconds' => $runtime['horizon_timeout'] ?? null,
                'concurrent_workers' => $runtime['workers'] ?? null,
            ],
            'regeneration' => $summary['status'],
            'reviews' => $summary['totals'],
            'attempts' => $summary['attempts'],
            'quality' => $summary['quality'],
            'cost' => $summary['cost'],
            'files' => $this->relativeFileList($root),
            'file_count' => count($this->relativeFileList($root)),
            'ui_screenshots' => $captured,
            'secret_scan' => $secretScan['result'],
            'secret_scan_files_scanned' => $secretScan['files_scanned'],
            'secret_scan_findings' => $secretScan['findings'],
            'external_writes' => [
                'google_review_reply_publication' => false,
                'bundle_social_reply_write' => false,
                'review_request_sends' => false,
                'email_or_sms_sends' => false,
                'billing_changes' => false,
            ],
        ];

        File::put("{$root}/MANIFEST.json", json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n");
        $this->writeChecksums($root);

        $zipPath = $this->archivePath();

        if (File::exists($zipPath)) {
            File::delete($zipPath);
        }

        $this->zip($root, $zipPath);

        return [
            'archive_path' => $zipPath,
            'archive_root' => $root,
            'file_count' => count($this->relativeFileList($root)),
            'size_bytes' => File::size($zipPath),
            'sha256' => hash_file('sha256', $zipPath),
            'valid' => $this->validateZip($zipPath),
            'secret_scan' => $secretScan,
            'manifest' => $manifest,
            'summary' => $summary,
            'screenshots_captured' => $captured,
        ];
    }

    /**
     * Flat, CSV-friendly view of one review row (readable by a human reviewer).
     *
     * @param  array<string, mixed>  $review
     * @return array<string, mixed>
     */
    public function flatRow(array $review, string $prefix = ''): array
    {
        $draft = $review['draft'] ?? null;
        $intelligence = data_get($draft, 'metadata.review_reply_intelligence') ?? data_get($review, 'draft.review_reply_intelligence');

        return [
            $prefix.'review_id' => $review['review_id'] ?? null,
            $prefix.'location_name' => data_get($review, 'location.name'),
            $prefix.'location_city' => data_get($review, 'location.city'),
            $prefix.'rating' => $review['rating'] ?? null,
            $prefix.'review_language' => $review['original_language'] ?? null,
            $prefix.'review_text_present' => filled($review['review_text'] ?? null),
            $prefix.'review_text' => $review['review_text'] ?? null,
            $prefix.'reviewed_at' => $review['reviewed_at'] ?? null,
            $prefix.'draft_id' => data_get($draft, 'draft_id'),
            $prefix.'draft_status' => data_get($draft, 'status'),
            $prefix.'draft_text' => data_get($draft, 'draft_text'),
            $prefix.'publish_status' => data_get($draft, 'publish_status'),
            $prefix.'published_at' => data_get($draft, 'published_at'),
            $prefix.'approved_at' => data_get($draft, 'approved_at'),
            $prefix.'manually_edited' => (bool) data_get($draft, 'manually_edited', false),
            $prefix.'generation_source' => data_get($draft, 'generation_source'),
            $prefix.'generation_trigger' => data_get($draft, 'generation_trigger'),
            $prefix.'generator_slug' => data_get($draft, 'generator_slug'),
            $prefix.'source' => data_get($draft, 'source'),
            $prefix.'provider' => data_get($intelligence, 'provider') ?? data_get($draft, 'provider'),
            $prefix.'model' => data_get($intelligence, 'model') ?? data_get($draft, 'model'),
            $prefix.'engine' => data_get($intelligence, 'engine'),
            $prefix.'engine_version' => data_get($intelligence, 'engine_version'),
            $prefix.'prompt_version' => data_get($draft, 'prompt_version'),
            $prefix.'relationship_goal' => data_get($intelligence, 'relationship_goal'),
            $prefix.'cta_strategy' => data_get($intelligence, 'cta_strategy'),
            $prefix.'generation_attempts' => data_get($intelligence, 'generation_attempts'),
            $prefix.'ready_on_attempt' => data_get($intelligence, 'ready_on_attempt'),
            $prefix.'selected_candidate_number' => data_get($intelligence, 'selected_candidate_number'),
            $prefix.'final_selector_required' => data_get($intelligence, 'final_selector_required'),
            $prefix.'quality_director_decision' => data_get($intelligence, 'quality_director_decision'),
            $prefix.'policy_flags' => data_get($intelligence, 'policy_flags') === null ? null : implode('|', (array) data_get($intelligence, 'policy_flags')),
            $prefix.'context_warnings' => data_get($intelligence, 'context_warnings') === null ? null : implode('|', (array) data_get($intelligence, 'context_warnings')),
            $prefix.'ai_calls' => data_get($intelligence, 'ai_calls'),
            $prefix.'latency_ms' => data_get($intelligence, 'latency_ms'),
            $prefix.'estimated_cost_usd' => data_get($intelligence, 'estimated_cost_usd'),
            $prefix.'generated_at' => data_get($intelligence, 'generated_at'),
            $prefix.'review_language_code' => data_get($draft, 'review_language_code'),
            $prefix.'reply_strategy' => data_get($draft, 'reply_strategy'),
            $prefix.'draft_updated_at' => data_get($draft, 'updated_at'),
            $prefix.'owner_reply_present' => filled(data_get($review, 'owner_answer')) || filled(data_get($review, 'owner_reply_text')),
            $prefix.'owner_replied_at' => $review['owner_replied_at'] ?? null,
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $beforeRows
     * @param  array<int, array<string, mixed>>  $afterRows
     * @return array<int, array<string, mixed>>
     */
    private function comparisonRows(array $beforeRows, array $afterRows): array
    {
        $after = [];

        foreach ($afterRows as $row) {
            $after[(int) $row['review_id']] = $row;
        }

        $rows = [];

        foreach ($beforeRows as $beforeRow) {
            $reviewId = (int) $beforeRow['review_id'];
            $afterRow = $after[$reviewId] ?? [];

            $rows[] = [
                'review_id' => $reviewId,
                'location_name' => $beforeRow['location_name'],
                'rating' => $beforeRow['rating'],
                'review_language' => $beforeRow['review_language'],
                'review_text' => $beforeRow['review_text'],
                'reply_changed' => ($beforeRow['draft_text'] ?? null) !== ($afterRow['draft_text'] ?? null) ? 'yes' : 'no',
                'before_source' => $beforeRow['source'],
                'before_engine' => $beforeRow['engine'],
                'before_goal' => $beforeRow['relationship_goal'],
                'before_cta' => $beforeRow['cta_strategy'],
                'before_reply' => $beforeRow['draft_text'],
                'after_source' => $afterRow['source'] ?? null,
                'after_engine' => $afterRow['engine'] ?? null,
                'after_provider' => $afterRow['provider'] ?? null,
                'after_model' => $afterRow['model'] ?? null,
                'after_goal' => $afterRow['relationship_goal'] ?? null,
                'after_cta' => $afterRow['cta_strategy'] ?? null,
                'after_attempts' => $afterRow['generation_attempts'] ?? null,
                'after_ready_on_attempt' => $afterRow['ready_on_attempt'] ?? null,
                'after_decision' => $afterRow['quality_director_decision'] ?? null,
                'after_policy_flags' => $afterRow['policy_flags'] ?? null,
                'after_reply' => $afterRow['draft_text'] ?? null,
            ];
        }

        return $rows;
    }

    /**
     * @param  array<int, array<string, mixed>>  $beforeRows
     * @param  array<int, array<string, mixed>>  $afterRows
     * @param  array<string, mixed>  $runtime
     * @return array<string, mixed>
     */
    private function summary(array $beforeRows, array $afterRows, array $runtime): array
    {
        $beforeByReview = [];

        foreach ($beforeRows as $row) {
            $beforeByReview[(int) $row['review_id']] = $row;
        }

        $intelligence = 0;
        $liveFallbacks = 0;
        $legacy = 0;
        $unknown = 0;
        $changed = 0;
        $publishedState = 0;
        $failed = 0;
        $attempts = [];
        $selectorRequired = 0;
        $goals = [];
        $ctas = [];
        $policyFlagged = [];
        $callTotal = 0;
        $costTotal = 0.0;
        $latencyTotal = 0.0;
        $languageDistribution = [];
        $locationDistribution = [];
        $failures = [];

        foreach ($afterRows as $row) {
            $reviewId = (int) $row['review_id'];
            $engine = $row['engine'];
            $source = $row['source'];

            $ranInThisBatch = ($row['generation_trigger'] ?? null) === self::LIVE_TRIGGER;
            $hasDraft = filled($row['draft_id']);

            if ($hasDraft) {
                if ($engine === 'review_reply_intelligence') {
                    $intelligence++;
                } elseif (in_array($source, ['openai', 'openai_v2'], true)) {
                    $legacy++;
                } else {
                    $unknown++;
                }
            }

            if ($hasDraft && $ranInThisBatch && $engine !== 'review_reply_intelligence') {
                $liveFallbacks++;
            }

            if (in_array($row['publish_status'], ['published'], true) || filled($row['published_at'])) {
                $publishedState++;
            }

            $before = $beforeByReview[$reviewId] ?? null;

            if ($before !== null && ($before['draft_text'] ?? null) !== ($row['draft_text'] ?? null)) {
                $changed++;
            }

            if ($engine === 'review_reply_intelligence') {
                $attempt = $row['generation_attempts'] === null ? 'unknown' : (string) $row['generation_attempts'];
                $attempts[$attempt] = ($attempts[$attempt] ?? 0) + 1;
                $goals[(string) $row['relationship_goal']] = ($goals[(string) $row['relationship_goal']] ?? 0) + 1;
                $ctas[(string) $row['cta_strategy']] = ($ctas[(string) $row['cta_strategy']] ?? 0) + 1;
                $selectorRequired += $row['final_selector_required'] ? 1 : 0;
                $callTotal += (int) ($row['ai_calls'] ?? 0);
                $costTotal += (float) ($row['estimated_cost_usd'] ?? 0);
                $latencyTotal += (float) ($row['latency_ms'] ?? 0);
                $language = (string) ($row['review_language_code'] ?? 'en');
                $languageDistribution[$language] = ($languageDistribution[$language] ?? 0) + 1;
                $location = (string) ($row['location_name'] ?? 'unknown');
                $locationDistribution[$location] = ($locationDistribution[$location] ?? 0) + 1;

                foreach (explode('|', (string) $row['policy_flags']) as $flag) {
                    if ($flag !== '') {
                        $policyFlagged[$flag] = ($policyFlagged[$flag] ?? 0) + 1;
                    }
                }
            }

            $failedReason = data_get($row, 'fallback_reason') ?? null;

            if ($row['generation_source'] === 'fallback' || filled($failedReason)) {
                $failed++;
                $failures[] = [
                    'review_id' => $reviewId,
                    'fallback_reason' => $failedReason,
                    'draft_status' => $row['draft_status'],
                ];
            }
        }

        $attemptTotal = 0;
        $attemptCount = 0;

        foreach ($attempts as $attempt => $count) {
            if ($attempt !== 'unknown') {
                $attemptTotal += ((int) $attempt) * $count;
                $attemptCount += $count;
            }
        }

        ksort($attempts);
        arsort($goals);
        arsort($ctas);
        arsort($languageDistribution);
        arsort($locationDistribution);

        return [
            'totals' => [
                'total_reviews' => count($afterRows),
                'total_eligible' => (int) ($runtime['total_eligible'] ?? count($afterRows)),
                'queued' => (int) ($runtime['queued'] ?? 0),
                // Completed = eligible reviews that carry an intelligence reply
                // from this batch; failed = eligible reviews left on a safe
                // fallback reply after the retry waves.
                'completed' => $intelligence,
                'failed' => $liveFallbacks,
                'skipped' => (int) ($runtime['skipped'] ?? $publishedState),
                'skipped_published_state' => (int) ($runtime['skipped_published_state'] ?? $publishedState),
                'skipped_domain_rule' => (int) ($runtime['skipped_domain_rule'] ?? 0),
                'retried' => (int) ($runtime['retried'] ?? 0),
                'replies_changed' => $changed,
            ],
            'status' => [
                'intelligence_draft_count' => $intelligence,
                'legacy_ai_draft_count' => $legacy,
                'rule_based_or_other_draft_count' => $unknown,
                'live_batch_fallback_count' => $liveFallbacks,
                'reviews_without_draft' => count(array_filter($afterRows, fn (array $row): bool => blank($row['draft_id']))),
                'published_state_reviews' => $publishedState,
                'total_reviews' => count($afterRows),
            ],
            'attempts' => [
                'ready_attempt_distribution' => $attempts,
                'average_generations' => $attemptCount === 0 ? null : round($attemptTotal / $attemptCount, 3),
                'final_selector_required' => $selectorRequired,
            ],
            'quality' => [
                'relationship_goals' => $goals,
                'cta_strategies' => $ctas,
                'policy_flags' => $policyFlagged,
                'reply_languages' => $languageDistribution,
                'replies_by_location' => $locationDistribution,
            ],
            'cost' => [
                'total_ai_calls' => $callTotal,
                'total_estimated_cost_usd' => round($costTotal, 4),
                'total_latency_seconds' => round($latencyTotal / 1000, 1),
                'average_latency_seconds' => $intelligence === 0 ? null : round($latencyTotal / 1000 / $intelligence, 1),
                'total_runtime_seconds' => $runtime['total_runtime_seconds'] ?? null,
                'workers' => $runtime['workers'] ?? null,
                /*
                 * The per-review provenance only holds the selected attempt, so
                 * the runner also reports the true totals for the whole batch
                 * (including retried and interrupted attempts).
                 */
                'total_ai_calls_all_attempts' => $runtime['ai_calls_total'] ?? null,
                'total_estimated_cost_usd_all_attempts' => $runtime['estimated_cost_total_usd'] ?? null,
                'queued_dispatch_attempts' => $runtime['queued_dispatch_attempts_total'] ?? null,
            ],
            'failures' => $failures,
            'provider_failures' => $runtime['provider_failures'] ?? [],
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $reviews
     */
    private function readableReplies(array $reviews): string
    {
        $lines = [
            '# Live regenerated suggested replies (after)',
            '',
            'Every reply below is the suggested draft shown in the Greplio Reviews table after the',
            'Step 25C.0 live regeneration. Nothing here was published to Google.',
            '',
        ];

        foreach ($reviews as $review) {
            $lines[] = '## Review '.$review['review_id'].' — '.data_get($review, 'location.name', 'unknown').' — '.($review['rating'] ?? '?').'/5 — '.($review['original_language'] ?: 'en');
            $lines[] = '';
            $lines[] = '**Customer review:**';
            $lines[] = '';
            $lines[] = trim((string) ($review['review_text'] ?? '')) === '' ? '_(rating only)_' : (string) $review['review_text'];
            $lines[] = '';
            $intelligence = data_get($review, 'draft.metadata.review_reply_intelligence');
            $lines[] = '**Suggested reply:**';
            $lines[] = '';
            $lines[] = trim((string) data_get($review, 'draft.draft_text', '')) === '' ? '_(none)_' : (string) data_get($review, 'draft.draft_text');
            $lines[] = '';
            $lines[] = '- source: `'.(data_get($review, 'draft.source') ?? 'none').'` · engine: `'.(data_get($intelligence, 'engine') ?? 'n/a').'` · model: `'.(data_get($intelligence, 'model') ?? 'n/a').'`';
            $lines[] = '- relationship goal: `'.(data_get($intelligence, 'relationship_goal') ?? 'n/a').'` · CTA: `'.(data_get($intelligence, 'cta_strategy') ?? 'n/a').'` · attempts: `'.(data_get($intelligence, 'generation_attempts') ?? 'n/a').'` · director: `'.(data_get($intelligence, 'quality_director_decision') ?? 'n/a').'`';
            $lines[] = '- publish status: `'.(data_get($review, 'draft.publish_status') ?? 'none').'` · owner reply present: `'.(filled($review['owner_answer'] ?? null) || filled($review['owner_reply_text'] ?? null) ? 'yes' : 'no').'`';
            $lines[] = '';
        }

        return implode("\n", $lines)."\n";
    }

    /**
     * @param  array<string, mixed>  $summary
     * @param  array<string, mixed>  $truth
     */
    private function summaryMarkdown(array $summary, array $truth, string $userEmail, int $tenantId): string
    {
        $lines = [
            '# Regeneration summary',
            '',
            '- Step: **'.$truth['step'].'**',
            '- ARCHIVE_GENERATED_AT_HEAD: `'.$truth['archive_generated_at_head'].'`',
            '- WORKTREE_STATE: '.($truth['worktree_state']['dirty'] ? 'dirty' : 'clean').' ('.$truth['worktree_state']['changed_files'].' changed files)',
            '- Target user: `'.$userEmail.'` · tenant id '.$tenantId,
            '',
            '## Status',
            '',
            '| Metric | Value |',
            '|---|---|',
        ];

        foreach ($summary['status'] as $key => $value) {
            $lines[] = '| '.$key.' | '.$this->scalar($value).' |';
        }

        $lines[] = '';
        $lines[] = '## Totals';
        $lines[] = '';
        $lines[] = '| Metric | Value |';
        $lines[] = '|---|---|';

        foreach ($summary['totals'] as $key => $value) {
            $lines[] = '| '.$key.' | '.$this->scalar($value).' |';
        }

        $lines[] = '';
        $lines[] = '## Attempts and selector';
        $lines[] = '';
        $lines[] = '| Metric | Value |';
        $lines[] = '|---|---|';

        foreach ($summary['attempts'] as $key => $value) {
            $lines[] = '| '.$key.' | '.$this->scalar($value).' |';
        }

        $lines[] = '';
        $lines[] = '## Cost and runtime';
        $lines[] = '';
        $lines[] = '| Metric | Value |';
        $lines[] = '|---|---|';

        foreach ($summary['cost'] as $key => $value) {
            $lines[] = '| '.$key.' | '.$this->scalar($value).' |';
        }

        $lines[] = '';
        $lines[] = '## Provider interruptions (retryable, never silently accepted)';
        $lines[] = '';
        $lines[] = '| Failure category | Calls |';
        $lines[] = '|---|---|';

        if (($summary['provider_failures'] ?? []) === []) {
            $lines[] = '| none | 0 |';
        } else {
            foreach ($summary['provider_failures'] as $category => $count) {
                $lines[] = '| '.$category.' | '.$count.' |';
            }
        }

        $lines[] = '';
        $lines[] = '## Relationship goals';
        $lines[] = '';
        $lines[] = '| Goal | Replies |';
        $lines[] = '|---|---|';

        foreach ($summary['quality']['relationship_goals'] as $goal => $count) {
            $lines[] = '| '.$goal.' | '.$count.' |';
        }

        $lines[] = '';
        $lines[] = '## CTA strategies';
        $lines[] = '';
        $lines[] = '| CTA | Replies |';
        $lines[] = '|---|---|';

        foreach ($summary['quality']['cta_strategies'] as $cta => $count) {
            $lines[] = '| '.$cta.' | '.$count.' |';
        }

        $lines[] = '';
        $lines[] = '## Reply languages';
        $lines[] = '';
        $lines[] = '| Language | Replies |';
        $lines[] = '|---|---|';

        foreach ($summary['quality']['reply_languages'] as $language => $count) {
            $lines[] = '| '.$language.' | '.$count.' |';
        }

        $lines[] = '';
        $lines[] = '## Replies by location';
        $lines[] = '';
        $lines[] = '| Location | Replies |';
        $lines[] = '|---|---|';

        foreach ($summary['quality']['replies_by_location'] as $location => $count) {
            $lines[] = '| '.$location.' | '.$count.' |';
        }

        return implode("\n", $lines)."\n";
    }

    /**
     * @param  array<string, mixed>  $summary
     * @param  array<int, array<string, mixed>>  $afterRows
     */
    private function skipsMarkdown(array $summary, array $afterRows): string
    {
        $lines = [
            '# Failures, skips and retries',
            '',
            '## Regeneration batch',
            '',
            '- QUEUED: '.$summary['totals']['queued'],
            '- COMPLETED: '.$summary['totals']['completed'],
            '- FAILED (replies left as a safe fallback): '.$summary['totals']['failed'],
            '- RETRIED (re-dispatched after a provider interruption): '.$summary['totals']['retried'],
            '- SKIPPED_PUBLISHED_STATE: '.$summary['totals']['skipped_published_state'],
            '- SKIPPED_DOMAIN_RULE: '.$summary['totals']['skipped_domain_rule'],
            '',
            '## Why a review can be skipped',
            '',
            '- **SKIPPED_PUBLISHED_STATE** — the suggested reply is already published for that review;',
            '  the canonical regeneration rules refuse to overwrite a published draft, and the external',
            '  Google owner reply is never touched by this step.',
            '- **SKIPPED_DOMAIN_RULE** — the review state does not allow a suggested reply under the',
            '  existing domain rules (for example an already answered review that needs no suggestion).',
            '',
            '## Reviews that ended on a fallback reply',
            '',
        ];

        if ($summary['failures'] === []) {
            $lines[] = 'None: every regenerated review carries a provider-generated intelligence reply.';
        } else {
            $lines[] = '| Review | Fallback reason | Draft status |';
            $lines[] = '|---|---|---|';

            foreach ($summary['failures'] as $failure) {
                $lines[] = '| '.$failure['review_id'].' | '.$this->scalar($failure['fallback_reason']).' | '.$this->scalar($failure['draft_status']).' |';
            }
        }

        $lines[] = '';
        $lines[] = '## Published-state reviews left untouched';
        $lines[] = '';
        $lines[] = '| Review | Location | Published at | Reply (unchanged) |';
        $lines[] = '|---|---|---|---|';

        foreach ($afterRows as $row) {
            if (in_array($row['publish_status'], ['published'], true) || filled($row['published_at'])) {
                $lines[] = '| '.$row['review_id'].' | '.$this->scalar($row['location_name']).' | '.$this->scalar($row['published_at']).' | '.$this->scalar($row['draft_text']).' |';
            }
        }

        return implode("\n", $lines)."\n";
    }

    /**
     * @param  array<string, mixed>  $runtime
     */
    private function engineConfigMarkdown(array $runtime): string
    {
        $lines = [
            '# Runtime engine configuration (sanitized)',
            '',
            'No API keys, tokens or credentials are included.',
            '',
            '| Setting | Value |',
            '|---|---|',
            '| production engine | '.(config('services.greplio.review_reply_engine') ?: 'legacy').' |',
            '| provider | '.(config('services.greplio.ai_manager.provider') ?: 'n/a').' |',
            '| model | '.(config('services.greplio.ai_manager.providers.deepseek.model') ?: 'n/a').' |',
            '| protocol | '.(config('services.greplio.ai_manager.providers.deepseek.protocol') ?: 'n/a').' |',
            '| max generations | '.(config('services.greplio.ai_manager.tasks.review_reply.max_generations') ?: 'n/a').' |',
            '| reasoning effort | '.(config('services.greplio.ai_manager.tasks.review_reply.reasoning_effort') ?: 'n/a').' |',
            '| generator budget (output tokens) | '.(config('services.greplio.ai_manager.tasks.review_reply.max_output_tokens') ?: 'n/a').' |',
            '| quality-director budget | '.(config('services.greplio.ai_manager.tasks.review_reply.judge_max_output_tokens') ?: 'n/a').' |',
            '| selector budget | '.(config('services.greplio.ai_manager.tasks.review_reply.selector_max_output_tokens') ?: 'n/a').' |',
            '| queue | '.(config('queue.connections.redis-intelligence.queue') ?: 'n/a').' |',
            '| retry_after (s) | '.(config('queue.connections.redis-intelligence.retry_after') ?: 'n/a').' |',
            '| job timeout (s) | '.(string) ($runtime['job_timeout'] ?? 'n/a').' |',
            '| horizon supervisor timeout (s) | '.(string) ($runtime['horizon_timeout'] ?? 'n/a').' |',
            '| concurrent workers | '.(string) ($runtime['workers'] ?? 'n/a').' |',
            '',
        ];

        return implode("\n", $lines);
    }

    /**
     * @param  array<string, mixed>  $truth
     * @param  array<string, mixed>  $summary
     */
    private function readme(int $tenantId, string $userEmail, array $truth, array $summary): string
    {
        return implode("\n", [
            '# Greplio live review-reply regeneration archive (Step 25C.0)',
            '',
            '- Step: **'.$truth['step'].'**',
            '- ARCHIVE_GENERATED_AT_HEAD: `'.$truth['archive_generated_at_head'].'`',
            '- WORKTREE_STATE: '.($truth['worktree_state']['dirty'] ? 'dirty' : 'clean').' ('.$truth['worktree_state']['changed_files'].' changed files, digest '.substr((string) $truth['worktree_state']['digest'], 0, 12).')',
            '- Target user: `'.$userEmail.'`',
            '- Target tenant id: '.$tenantId,
            '- Reviews in scope: '.$summary['totals']['total_reviews'].' · regenerated intelligence replies: '.$summary['status']['intelligence_draft_count'],
            '',
            'This package documents a controlled DEV QA regeneration of the AI suggested replies',
            'through the production review-reply intelligence engine (queued draft generation).',
            'Nothing in this package was published to Google.',
            '',
            '## Folder map',
            '',
            '| Folder | Contents |',
            '|---|---|',
            '| before | every review with the suggested reply that was visible before the regeneration (JSON/CSV) |',
            '| after | every review with the regenerated reply (JSON/CSV) plus a readable reply list |',
            '| comparison | per-review before-vs-after CSV, the regeneration summary and the failures/skips/retries report |',
            '| runtime | sanitized engine configuration, Horizon status, queue summary and repository state |',
            '| ui | captured screenshots of the live Reviews table and review workflow |',
            '',
            '## Reading the comparison',
            '',
            '`comparison/before-vs-after.csv` has one row per review: the review text, the reply before,',
            'the reply after, and the after-side provenance (engine, provider, model, relationship goal,',
            'CTA strategy, attempts, quality-director decision, policy flags). `reply_changed` is `yes`',
            'when the visible suggested reply changed.',
            '',
            '## External writes',
            '',
            'No Google reply publication, no Bundle.social reply write, no review-request send, no',
            'email/SMS send and no billing change was performed by this step.',
            '',
        ]);
    }

    /**
     * @return array{reviews: array<int, array<string, mixed>>}
     */
    private function decodeSnapshot(string $path): array
    {
        $decoded = json_decode((string) File::get($path), true);

        if (! is_array($decoded) || ! is_array($decoded['reviews'] ?? null)) {
            throw new RuntimeException("Snapshot {$path} is not readable.");
        }

        return ['reviews' => $decoded['reviews']];
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @param  array<int, string>|null  $columns
     */
    private function csv(array $rows, ?array $columns = null): string
    {
        if ($rows === []) {
            return '';
        }

        $columns ??= array_keys($rows[0]);
        $handle = fopen('php://temp', 'r+');

        if ($handle === false) {
            throw new RuntimeException('Unable to build CSV.');
        }

        fputcsv($handle, $columns);

        foreach ($rows as $row) {
            fputcsv($handle, array_map(fn (string $column): mixed => $this->csvValue($row[$column] ?? null), $columns));
        }

        rewind($handle);
        $content = (string) stream_get_contents($handle);
        fclose($handle);

        return $content;
    }

    private function csvValue(mixed $value): mixed
    {
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        if (is_array($value)) {
            return implode('|', array_map('strval', $value));
        }

        return $value;
    }

    private function scalar(mixed $value): string
    {
        if ($value === null) {
            return 'n/a';
        }

        if (is_bool($value)) {
            return $value ? 'yes' : 'no';
        }

        if (is_array($value)) {
            return json_encode($value, JSON_UNESCAPED_SLASHES) ?: 'n/a';
        }

        return (string) $value;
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

    /**
     * @return array{result: string, files_scanned: int, findings: array<int, string>}
     */
    private function secretScan(string $root): array
    {
        $patterns = [
            '/(?:sk|pk)-[A-Za-z0-9_\-]{20,}/',
            '/(?:DEEPSEEK|OPENAI|BUNDLE_SOCIAL|DATAFORSEO)_(?:API_KEY|PASSWORD|SECRET)\s*=\s*\S+/',
            '/\bBearer\s+[A-Za-z0-9_\-\.]{20,}/',
            '/-----BEGIN [A-Z ]*PRIVATE KEY-----/',
            '/APP_KEY=base64:[A-Za-z0-9+\/=]{20,}/',
        ];
        $findings = [];
        $scanned = 0;

        foreach (File::allFiles($root) as $file) {
            if (! in_array($file->getExtension(), ['md', 'json', 'csv', 'txt'], true)) {
                continue;
            }

            $scanned++;
            $content = (string) File::get($file->getPathname());

            foreach ($patterns as $pattern) {
                if (preg_match($pattern, $content) === 1) {
                    $findings[] = str_replace($root.'/', '', $file->getPathname());

                    break;
                }
            }
        }

        return [
            'result' => $findings === [] ? 'PASS' : 'FAIL',
            'files_scanned' => $scanned,
            'findings' => array_values(array_unique($findings)),
        ];
    }

    private function zip(string $root, string $zipPath): void
    {
        File::ensureDirectoryExists(dirname($zipPath), 0755, true);

        $zip = new ZipArchive;

        if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException("Unable to create {$zipPath}.");
        }

        foreach (File::allFiles($root) as $file) {
            $relative = str_replace($root.'/', '', $file->getPathname());
            $zip->addFile($file->getPathname(), self::ROOT_DIR_NAME.'/'.$relative);
        }

        $zip->close();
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

    private function assertStage(string $stage): void
    {
        if (! in_array($stage, [self::STAGE_BEFORE, self::STAGE_AFTER], true)) {
            throw new RuntimeException("Unknown snapshot stage '{$stage}'.");
        }
    }
}
