<?php

namespace App\Console\Commands;

use App\Constants\CustomerIssueCode;
use App\Constants\CustomerIssuePriority;
use App\Constants\CustomerIssueStatus;
use App\Models\CustomerIssue;
use App\Models\CustomerIssueAnalysis;
use App\Models\Review;
use App\Models\Tenant;
use App\Services\Greplio\CustomerIssues\CustomerIssueAnalysisStore;
use App\Services\Greplio\CustomerIssues\CustomerIssueCalibrationAudit;
use App\Services\Greplio\CustomerIssues\CustomerIssueContextFingerprint;
use App\Services\Greplio\CustomerIssues\CustomerIssueIntelligenceEngine;
use App\Services\Greplio\CustomerIssues\CustomerIssueIntelligenceResult;
use App\Services\Greplio\CustomerIssues\CustomerIssueMaterializer;
use App\Services\Greplio\CustomerIssues\CustomerIssueRecurrenceService;
use App\Services\Greplio\CustomerIssues\CustomerRecoveryPlaybookService;
use App\Support\Greplio\CustomerIssues\CustomerIssueLabel;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\File;

/**
 * Step 26B.2 — recalibrate the Customer Issue intelligence against every
 * currently visible issue, in comparison/shadow mode first.
 *
 * Shadow (default): 0 rows change. Each visible issue is re-analyzed with the
 * current engine and the before/after comparison plus review flags is written
 * to a readable artifact.
 *
 * --apply=<artifact>: persists ONLY the reviewed artifact's results (0 new AI
 * calls), re-materializes the Customer Issue rows and reports the counts.
 */
#[Signature('greplio:customer-issues:recalibrate
    {--tenant-id= : Tenant id to recalibrate}
    {--limit=0 : Max issues to re-analyze (0 = all visible issues)}
    {--review-id= : Comma-separated review ids to re-run (retries a failed subset)}
    {--output= : Artifact directory (defaults to storage/app/greplio/customer-issue-intelligence)}
    {--apply= : Path to a previously reviewed shadow artifact to persist}')]
#[Description('Shadow-compare (or apply) the calibrated Customer Issue intelligence for all visible issues.')]
class GreplioCustomerIssuesRecalibrateCommand extends Command
{
    public function handle(
        CustomerIssueIntelligenceEngine $engine,
        CustomerIssueCalibrationAudit $audit,
    ): int {
        $applyPath = (string) ($this->option('apply') ?? '');

        if ($applyPath !== '') {
            return $this->applyArtifact($applyPath);
        }

        return $this->shadowRun($engine, $audit);
    }

    private function shadowRun(CustomerIssueIntelligenceEngine $engine, CustomerIssueCalibrationAudit $audit): int
    {
        $tenantId = (int) $this->option('tenant-id');

        if ($tenantId <= 0) {
            $this->error('--tenant-id is required (or pass --apply=<artifact>).');

            return self::FAILURE;
        }

        $tenant = Tenant::query()->find($tenantId);

        if ($tenant === null) {
            $this->error('Tenant not found: '.$tenantId);

            return self::FAILURE;
        }

        $limit = (int) $this->option('limit');
        $reviewIds = array_values(array_filter(array_map(
            fn (string $id): int => (int) trim($id),
            explode(',', (string) ($this->option('review-id') ?? '')),
        )));
        $rows = $this->visibleIssueRows($tenantId, $limit, $reviewIds);
        $total = $rows->count();

        $this->info("Shadow-recalibrating {$total} visible issues for tenant {$tenantId} (".CustomerIssueIntelligenceEngine::PROMPT_VERSION.').');

        $entries = [];
        $primaryChanged = 0;
        $failures = 0;
        $bar = $this->output->createProgressBar($total);

        foreach ($rows as $issue) {
            $review = Review::query()->find($issue->review_id);
            $current = CustomerIssueAnalysis::query()->find($issue->analysis_id);

            if ($review === null || $current === null) {
                $failures++;
                $bar->advance();

                continue;
            }

            $result = $engine->analyze($review, persist: false);

            if (! $result->contractValid) {
                $failures++;
            }

            if ($result->primaryIssueCode !== $current->primary_issue_code) {
                $primaryChanged++;
            }

            $entries[] = [
                'issue_id' => $issue->id,
                'review_id' => $review->id,
                'location_id' => $review->location_id,
                'reviewer' => (string) $review->reviewer_name,
                'rating' => (int) $review->rating,
                'review_text' => mb_substr(trim((string) $review->review_text), 0, 400),
                'before' => $this->snapshot($current),
                'before_flags' => $audit->flagsFor(
                    (string) $review->review_text,
                    $current->primary_issue_code,
                    (string) $current->recommended_next_step,
                    is_array($current->things_to_check) ? $current->things_to_check : [],
                ),
                'after' => [
                    'needs_business_action' => $result->needsBusinessAction,
                    'priority' => $result->priority,
                    'primary_issue' => $result->primaryIssue,
                    'primary_issue_code' => $result->primaryIssueCode,
                    'issue_codes' => $result->issueCodes,
                    'what_happened' => $result->whatHappened,
                    'recommended_next_step' => $result->recommendedNextStep,
                    'reply_timing' => $result->replyTiming,
                    'customer_recovery_goal' => $result->customerRecoveryGoal,
                    'things_to_check' => $result->thingsToCheck,
                    'policy_review_needed' => $result->policyReviewNeeded,
                    'policy_reason' => $result->policyReason,
                    'sensitive' => $result->sensitive,
                    'contract_valid' => $result->contractValid,
                    'failure_reason' => $result->failureReason,
                ],
                'after_flags' => $audit->flagsFor(
                    (string) $review->review_text,
                    $result->primaryIssueCode,
                    $result->recommendedNextStep,
                    $result->thingsToCheck,
                ),
                'meta' => $result->meta,
            ];

            $bar->advance();
        }

        $bar->finish();
        $this->newLine(2);

        $summary = [
            'generated_at' => now()->toIso8601String(),
            'tenant_id' => $tenantId,
            'prompt_version' => CustomerIssueIntelligenceEngine::PROMPT_VERSION,
            'issues_reviewed' => count($entries),
            'contract_failures' => $failures,
            'primary_issues_changed' => $primaryChanged,
            'flag_counts' => $this->flagCounts($entries),
            'entries' => $entries,
        ];

        $outputDir = filled($this->option('output'))
            ? (string) $this->option('output')
            : storage_path('app/greplio/customer-issue-intelligence');

        File::ensureDirectoryExists($outputDir);

        $stamp = Carbon::now()->format('Ymd-His');
        $jsonPath = $outputDir.'/step26b2-recalibration-'.$stamp.'.json';
        $mdPath = $outputDir.'/step26b2-recalibration-'.$stamp.'.md';

        File::put($jsonPath, (string) json_encode($summary, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        File::put($mdPath, $this->markdown($summary));

        $this->table(['Key', 'Value'], [
            ['issues reviewed', (string) $summary['issues_reviewed']],
            ['primary issues changed', (string) $primaryChanged],
            ['contract failures', (string) $failures],
            ['wrong primary before', (string) ($summary['flag_counts']['before'][CustomerIssueCalibrationAudit::WRONG_PRIMARY_ISSUE] ?? 0)],
            ['wrong primary after', (string) ($summary['flag_counts']['after'][CustomerIssueCalibrationAudit::WRONG_PRIMARY_ISSUE] ?? 0)],
            ['unsupported systems before', (string) ($summary['flag_counts']['before'][CustomerIssueCalibrationAudit::UNSUPPORTED_INTERNAL_SYSTEM] ?? 0)],
            ['unsupported systems after', (string) ($summary['flag_counts']['after'][CustomerIssueCalibrationAudit::UNSUPPORTED_INTERNAL_SYSTEM] ?? 0)],
            ['overcomplex before', (string) ($summary['flag_counts']['before'][CustomerIssueCalibrationAudit::OVERLY_COMPLEX_ACTION] ?? 0)],
            ['overcomplex after', (string) ($summary['flag_counts']['after'][CustomerIssueCalibrationAudit::OVERLY_COMPLEX_ACTION] ?? 0)],
            ['vague before', (string) ($summary['flag_counts']['before'][CustomerIssueCalibrationAudit::TOO_VAGUE] ?? 0)],
            ['vague after', (string) ($summary['flag_counts']['after'][CustomerIssueCalibrationAudit::TOO_VAGUE] ?? 0)],
            ['artifact json', $jsonPath],
            ['artifact md', $mdPath],
        ]);

        $this->newLine();
        $this->line('No rows changed. Review the artifact, then apply it with:');
        $this->line('  php artisan greplio:customer-issues:recalibrate --apply='.$jsonPath);

        return self::SUCCESS;
    }

    private function applyArtifact(string $path): int
    {
        if (! File::exists($path)) {
            $this->error('Artifact not found: '.$path);

            return self::FAILURE;
        }

        /** @var array<string, mixed> $artifact */
        $artifact = json_decode((string) File::get($path), true) ?: [];
        $entries = is_array($artifact['entries'] ?? null) ? $artifact['entries'] : [];

        if ($entries === []) {
            $this->error('Artifact contains no entries: '.$path);

            return self::FAILURE;
        }

        $store = app(CustomerIssueAnalysisStore::class);
        $recurrence = app(CustomerIssueRecurrenceService::class);
        $materializer = app(CustomerIssueMaterializer::class);
        $fingerprint = app(CustomerIssueContextFingerprint::class);
        $playbookVersion = app(CustomerRecoveryPlaybookService::class)->current()['version'] ?? null;

        $applied = 0;
        $issuesRemoved = 0;
        $skipped = 0;

        foreach ($entries as $entry) {
            $review = Review::query()->find($entry['review_id'] ?? 0);
            $structured = $entry['after'] ?? null;

            if ($review === null || ! is_array($structured)) {
                $skipped++;

                continue;
            }

            if (($structured['contract_valid'] ?? false) !== true) {
                $skipped++;

                continue;
            }

            $result = CustomerIssueIntelligenceResult::fromStructured($structured, [
                'prompt_version' => CustomerIssueIntelligenceEngine::PROMPT_VERSION,
                'playbook_version' => $entry['meta']['playbook_version'] ?? $playbookVersion,
                'provider' => $entry['meta']['provider'] ?? null,
                'model' => $entry['meta']['model'] ?? null,
                'input_tokens' => $entry['meta']['input_tokens'] ?? null,
                'output_tokens' => $entry['meta']['output_tokens'] ?? null,
                'latency_ms' => $entry['meta']['latency_ms'] ?? null,
            ]);

            $persisted = $store->persist(
                $review,
                $result,
                $recurrence->facts($review, $result->primaryIssueCode),
                CustomerIssueIntelligenceEngine::PROMPT_VERSION,
            );

            $persisted->forceFill([
                'context_fingerprint' => $fingerprint->for($review, $persisted->playbook_version),
            ])->save();

            $issue = $materializer->materialize($review);

            if ($issue === null) {
                /*
                 * The calibrated engine no longer sees a real issue here. The
                 * issue row is kept as history but stops being counted, because
                 * the customer-facing query requires the review's newest valid
                 * analysis to be an issue.
                 */
                CustomerIssue::query()
                    ->where('review_id', $review->id)
                    ->whereNotIn('status', ['resolved', 'dismissed'])
                    ->update(['updated_at' => now()]);
                $issuesRemoved++;
            }

            $applied++;
        }

        $this->table(['Key', 'Value'], [
            ['artifact', $path],
            ['prompt version', CustomerIssueIntelligenceEngine::PROMPT_VERSION],
            ['analyses applied', (string) $applied],
            ['reviews no longer an issue', (string) $issuesRemoved],
            ['skipped', (string) $skipped],
            ['ai calls', '0'],
        ]);

        return self::SUCCESS;
    }

    /**
     * The issues a manager can see right now: the newest valid analysis of each
     * review carries a real issue code.
     *
     * @return Collection<int, CustomerIssue>
     */
    private function visibleIssueRows(int $tenantId, int $limit, array $reviewIds = [])
    {
        $query = CustomerIssue::query()
            ->where('customer_issues.tenant_id', $tenantId)
            ->where('customer_issues.status', '!=', CustomerIssueStatus::DISMISSED)
            ->join('customer_issue_analyses as newest', 'newest.id', '=', 'customer_issues.analysis_id')
            ->where('newest.contract_valid', true)
            ->where('newest.primary_issue_code', '!=', CustomerIssueCode::NO_SPECIFIC_ISSUE)
            ->orderByRaw("CASE newest.priority WHEN '".CustomerIssuePriority::ACT_NOW."' THEN 0 WHEN '"
                .CustomerIssuePriority::NEEDS_ATTENTION."' THEN 1 ELSE 2 END")
            ->orderByDesc('customer_issues.id')
            ->select('customer_issues.*');

        if ($reviewIds !== []) {
            $query->whereIn('customer_issues.review_id', $reviewIds);
        }

        if ($limit > 0) {
            $query->limit($limit);
        }

        return $query->get();
    }

    /**
     * @return array<string, mixed>
     */
    private function snapshot(CustomerIssueAnalysis $analysis): array
    {
        return [
            'primary_issue' => (string) $analysis->primary_issue,
            'primary_issue_code' => (string) $analysis->primary_issue_code,
            'issue_codes' => is_array($analysis->issue_codes) ? $analysis->issue_codes : [],
            'what_happened' => (string) $analysis->what_happened,
            'recommended_next_step' => (string) $analysis->recommended_next_step,
            'things_to_check' => is_array($analysis->things_to_check) ? $analysis->things_to_check : [],
            'priority' => (string) $analysis->priority,
            'reply_timing' => (string) $analysis->reply_timing,
            'prompt_version' => (string) $analysis->prompt_version,
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $entries
     * @return array{before: array<string, int>, after: array<string, int>}
     */
    private function flagCounts(array $entries): array
    {
        $before = [];
        $after = [];

        foreach ($entries as $entry) {
            foreach ((array) ($entry['before_flags'] ?? []) as $flag) {
                $before[$flag] = ($before[$flag] ?? 0) + 1;
            }

            foreach ((array) ($entry['after_flags'] ?? []) as $flag) {
                $after[$flag] = ($after[$flag] ?? 0) + 1;
            }
        }

        ksort($before);
        ksort($after);

        return ['before' => $before, 'after' => $after];
    }

    /**
     * @param  array<string, mixed>  $summary
     */
    private function markdown(array $summary): string
    {
        $lines = [
            '# Step 26B.2 — Customer Issues recalibration (shadow)',
            '',
            '- generated_at: '.$summary['generated_at'],
            '- prompt version: '.$summary['prompt_version'],
            '- issues reviewed: '.$summary['issues_reviewed'],
            '- primary issues changed: '.$summary['primary_issues_changed'],
            '- contract failures: '.$summary['contract_failures'],
            '',
            '## Flags',
            '',
            '| Flag | Before | After |',
            '| --- | --- | --- |',
        ];

        $flags = array_unique(array_merge(
            array_keys((array) $summary['flag_counts']['before']),
            array_keys((array) $summary['flag_counts']['after']),
        ));
        sort($flags);

        foreach ($flags as $flag) {
            $lines[] = '| '.$flag.' | '.((int) ($summary['flag_counts']['before'][$flag] ?? 0))
                .' | '.((int) ($summary['flag_counts']['after'][$flag] ?? 0)).' |';
        }

        foreach ($summary['entries'] as $entry) {
            $lines[] = '';
            $lines[] = '## Review '.$entry['review_id'].' · issue '.$entry['issue_id'].' · '
                .$entry['rating'].'★ · '.$entry['reviewer'];
            $lines[] = '';
            $lines[] = 'Review: '.$entry['review_text'];
            $lines[] = '';
            $lines[] = '- CURRENT PRIMARY: '.$entry['before']['primary_issue_code']
                .' ('.CustomerIssueLabel::for($entry['before']['primary_issue_code']).') · codes: '
                .implode(', ', (array) $entry['before']['issue_codes']);
            $lines[] = '- CURRENT NEXT STEP: '.$entry['before']['recommended_next_step'];
            $lines[] = '- CURRENT CHECKS: '.implode(' · ', (array) $entry['before']['things_to_check']);
            $lines[] = '- CURRENT FLAGS: '.implode(', ', (array) $entry['before_flags']);
            $lines[] = '- NEW PRIMARY: '.$entry['after']['primary_issue_code']
                .' ('.CustomerIssueLabel::for($entry['after']['primary_issue_code']).') · codes: '
                .implode(', ', (array) $entry['after']['issue_codes']);
            $lines[] = '- NEW NEXT STEP: '.$entry['after']['recommended_next_step'];
            $lines[] = '- NEW CHECKS: '.implode(' · ', (array) $entry['after']['things_to_check']);
            $lines[] = '- NEW FLAGS: '.implode(', ', (array) $entry['after_flags']);
        }

        return implode("\n", $lines)."\n";
    }
}
