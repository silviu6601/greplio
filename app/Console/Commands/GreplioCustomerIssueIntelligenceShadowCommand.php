<?php

namespace App\Console\Commands;

use App\Constants\CustomerIssueCode;
use App\Constants\GreplioAiTask;
use App\Models\CustomerIssueAnalysis;
use App\Models\Review;
use App\Models\ReviewAnalysisResult;
use App\Models\ReviewRiskAlert;
use App\Models\Tenant;
use App\Services\Greplio\CustomerIssues\CustomerIssueIntelligenceEngine;
use App\Services\Greplio\CustomerIssues\CustomerIssueRecurrenceService;
use App\Services\Greplio\CustomerIssues\CustomerRecoveryPlaybookService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

/**
 * Step 26A — shadow run of Customer Issue Intelligence against real reviews.
 *
 * Read-only with respect to production behaviour: it never creates, updates or
 * deletes a review_risk_alert, never posts to Google and never changes the Risk
 * Alerts UI. It writes one comparison artifact (CURRENT vs VNEXT) that a human
 * or ChatGPT can review before Step 26B wires anything into production.
 */
#[Signature('greplio:customer-issue-intelligence:shadow
    {--tenant-id= : Tenant id to analyze}
    {--location-id= : Optional single location}
    {--location-ids= : Optional comma-separated location ids (parallel corpus workers)}
    {--shard= : Optional i/n id split for parallel corpus workers}
    {--review-id= : Optional single review}
    {--alert-limit=0 : Max existing-alert reviews to analyze (0 = all)}
    {--ordinary-limit=25 : Ordinary (non-alert) reviews to sample}
    {--challenge-limit=12 : Challenge-case reviews to add when available}
    {--all-reviews : Analyze every eligible review of the tenant (Step 26A.1 full corpus)}
    {--no-persist : Do not write shadow analysis rows}
    {--skip-analyzed : Reuse shadow rows that already match the current prompt version}
    {--from-store : Build the artifact from persisted shadow analyses only (0 AI calls)}
    {--normalize-recurrence : Recompute deterministic recurrence facts from the full corpus (0 AI calls)}
    {--refresh-recurrence : Alias for --normalize-recurrence}
    {--output= : Artifact directory (defaults to storage/app/greplio/customer-issue-intelligence)}')]
#[Description('Shadow-run Customer Issue Intelligence (Step 26A) and write a CURRENT vs VNEXT artifact.')]
class GreplioCustomerIssueIntelligenceShadowCommand extends Command
{
    /**
     * Real-world challenge coverage required by Step 26A §11.
     *
     * @var array<string, string>
     */
    private const CHALLENGE_PATTERNS = [
        'long_wait' => '/(40|45|50|60|90)[ -]?(min|minute)|waited (an hour|over an hour)|hour[ -]long wait/i',
        'reservation_failure' => '/reservation|booked|booking|walked in without|no table/i',
        'billing' => '/charged|charge|refund|overcharg|bill(ing)?|invoice|credit card/i',
        'rude_staff' => '/rude|unprofessional|disrespect|hostile|condescending/i',
        'food_or_drink' => '/food|meal|dish|pasta|cocktail|coffee|drink|undercooked|overcooked|cold (food|pizza)/i',
        'cleanliness' => '/dirty|filthy|unclean|hair in|hygiene|bathroom|smell/i',
        'discrimination' => '/discriminat|racist|sexist|homophobic|profiled/i',
        'policy_violation' => '/fake review|spam|not a customer|never been there|defam|threat/i',
    ];

    public function handle(
        CustomerIssueIntelligenceEngine $engine,
    ): int {
        $tenantId = (int) $this->option('tenant-id');

        if ($tenantId <= 0) {
            $this->error('--tenant-id is required: Step 26A runs against one controlled tenant.');

            return self::FAILURE;
        }

        $tenant = Tenant::query()->find($tenantId);
        if ($tenant === null) {
            $this->error('Tenant not found: '.$tenantId);

            return self::FAILURE;
        }

        if ($this->wantsNormalizeRecurrence()) {
            $this->normalizeRecurrence($tenantId);

            if (! $this->option('from-store')) {
                return self::SUCCESS;
            }
        }

        if ($this->option('from-store')) {
            return $this->reportFromStore($tenantId);
        }

        $reviews = $this->selectReviews($tenantId);

        if ($this->option('skip-analyzed')) {
            $analyzed = CustomerIssueAnalysis::query()
                ->where('tenant_id', $tenantId)
                ->where('prompt_version', CustomerIssueIntelligenceEngine::PROMPT_VERSION)
                ->where('contract_valid', true)
                ->pluck('review_id')
                ->all();

            $reviews = $reviews->reject(fn (Review $review): bool => in_array($review->id, $analyzed, true))->values();
            $this->info('Reusing '.count($analyzed).' existing shadow analyses.');
        }

        if ($reviews->isEmpty()) {
            $this->warn('No reviews selected.');

            return self::SUCCESS;
        }

        $this->info("Analyzing {$reviews->count()} reviews for tenant {$tenantId} (shadow mode, ".CustomerIssueIntelligenceEngine::PROMPT_VERSION.').');
        $progress = $this->output->createProgressBar($reviews->count());
        $progress->start();

        $cases = [];
        $summary = [
            'needs_action' => 0,
            'monitor' => 0,
            'no_action' => 0,
            'policy_review_recommended' => 0,
            'ordinary_negative_escalated' => 0,
            'failures' => 0,
            'input_tokens' => 0,
            'output_tokens' => 0,
            'latency_ms' => 0.0,
            'recurring' => [],
        ];

        foreach ($reviews as $review) {
            $alerts = ReviewRiskAlert::query()
                ->where('tenant_id', $tenantId)
                ->where('review_id', $review->id)
                ->get();

            $analysis = $engine->analyze($review, persist: ! $this->option('no-persist'));
            $progress->advance();

            $current = $this->currentSnapshot($review, $alerts);
            $vnext = $this->vnextSnapshot($analysis);

            $recurrence = $analysis->meta['recurrence'] ?? [];
            $isRecurring = (bool) ($analysis->meta['recurrence']['last_90_days'] ?? 0) > 0;

            $cases[] = [
                'review_id' => $review->id,
                'location_id' => $review->location_id,
                'rating' => $review->rating,
                'review_text' => (string) $review->review_text,
                'current_alert_exists' => $alerts->isNotEmpty(),
                'current' => $current,
                'vnext' => $vnext,
                'recurrence' => $recurrence,
                'is_recurring' => $isRecurring,
            ];

            $summary['needs_action'] += $analysis->contractValid && $analysis->needsBusinessAction ? 1 : 0;
            $summary['monitor'] += $analysis->contractValid && ! $analysis->needsBusinessAction && $analysis->priority === 'MONITOR' ? 1 : 0;
            $summary['no_action'] += $analysis->contractValid && ! $analysis->needsBusinessAction ? 1 : 0;
            $summary['policy_review_recommended'] += $analysis->policyReviewNeeded ? 1 : 0;
            $summary['ordinary_negative_escalated'] += $this->ordinaryNegativeEscalated($alerts, $review, $analysis) ? 1 : 0;
            $summary['failures'] += $analysis->contractValid ? 0 : 1;
            $summary['input_tokens'] += (int) ($analysis->meta['input_tokens'] ?? 0);
            $summary['output_tokens'] += (int) ($analysis->meta['output_tokens'] ?? 0);
            $summary['latency_ms'] += (float) ($analysis->meta['latency_ms'] ?? 0.0);

            if ($isRecurring) {
                $code = $analysis->primaryIssueCode;
                $summary['recurring'][$code] = ($summary['recurring'][$code] ?? 0) + 1;
            }
        }

        $progress->finish();
        $this->newLine(2);

        $artifact = $this->writeArtifact($tenantId, $cases, $summary);

        $this->table(['Metric', 'Value'], [
            ['Reviews tested', count($cases)],
            ['Existing-alert reviews', collect($cases)->where('current_alert_exists', true)->count()],
            ['Ordinary reviews', collect($cases)->where('current_alert_exists', false)->count()],
            ['VNEXT needs business action', $summary['needs_action']],
            ['VNEXT no action', $summary['no_action']],
            ['Policy review recommended', $summary['policy_review_recommended']],
            ['Failures', $summary['failures']],
            ['Input tokens', $summary['input_tokens']],
            ['Output tokens', $summary['output_tokens']],
        ]);

        $this->info('Artifact: '.$artifact['markdown']);
        $this->info('Artifact: '.$artifact['json']);

        return self::SUCCESS;
    }

    /**
     * Rebuild the comparison artifact from the persisted shadow store.
     *
     * This makes no AI calls and mutates nothing: it is how a complete artifact
     * (every review analyzed in this step, across several runs) is produced for
     * human/ChatGPT review.
     */
    private function reportFromStore(int $tenantId): int
    {
        if ($this->wantsNormalizeRecurrence()) {
            $this->normalizeRecurrence($tenantId);
        }

        $rows = CustomerIssueAnalysis::query()
            ->where('tenant_id', $tenantId)
            ->where('prompt_version', CustomerIssueIntelligenceEngine::PROMPT_VERSION)
            ->orderByDesc('analyzed_at')
            ->get();

        if ($rows->isEmpty()) {
            $this->warn('No persisted shadow analyses for this tenant.');

            return self::SUCCESS;
        }

        $reviews = Review::query()
            ->whereIn('id', $rows->pluck('review_id')->all())
            ->get()
            ->keyBy('id');

        $alertsByReview = ReviewRiskAlert::query()
            ->where('tenant_id', $tenantId)
            ->whereIn('review_id', $rows->pluck('review_id')->all())
            ->get()
            ->groupBy('review_id');

        $cases = [];
        $summary = [
            'needs_action' => 0,
            'monitor' => 0,
            'no_action' => 0,
            'policy_review_recommended' => 0,
            'ordinary_negative_escalated' => 0,
            'failures' => 0,
            'input_tokens' => 0,
            'output_tokens' => 0,
            'latency_ms' => 0.0,
            'recurring' => [],
        ];

        foreach ($rows as $row) {
            $review = $reviews->get($row->review_id);
            if ($review === null) {
                continue;
            }

            $alerts = $alertsByReview->get($review->id, collect());
            $recurrence = $row->recurrence ?? [];
            $isRecurring = (bool) ($recurrence['last_90_days'] ?? 0) > 0;

            $cases[] = [
                'review_id' => $review->id,
                'location_id' => $review->location_id,
                'rating' => $review->rating,
                'review_text' => (string) $review->review_text,
                'current_alert_exists' => $alerts->isNotEmpty(),
                'current' => $this->currentSnapshot($review, $alerts),
                'vnext' => [
                    'needs_business_action' => (bool) $row->needs_business_action,
                    'priority' => $row->priority,
                    /*
                     * Rows written before the label column existed fall back to
                     * the taxonomy label for the stored code.
                     */
                    'primary_issue' => $row->primary_issue
                        ?: (CustomerIssueCode::labels()[$row->primary_issue_code] ?? $row->primary_issue_code),
                    'primary_issue_code' => $row->primary_issue_code,
                    'issue_codes' => $row->issue_codes ?? [],
                    'what_happened' => $row->what_happened,
                    'recommended_next_step' => $row->recommended_next_step,
                    'reply_timing' => $row->reply_timing,
                    'customer_recovery_goal' => $row->customer_recovery_goal,
                    'things_to_check' => $row->things_to_check ?? [],
                    'policy_review_needed' => (bool) $row->policy_review_needed,
                    'policy_reason' => $row->policy_reason,
                    'sensitive' => (bool) $row->sensitive,
                    'contract_valid' => (bool) $row->contract_valid,
                    'failure_reason' => $row->failure_reason,
                    'provider' => $row->provider,
                    'model' => $row->model,
                    'playbook_version' => $row->playbook_version,
                ],
                'recurrence' => $recurrence,
                'is_recurring' => $isRecurring,
            ];

            $summary['needs_action'] += $row->contract_valid && $row->needs_business_action ? 1 : 0;
            $summary['monitor'] += $row->contract_valid && ! $row->needs_business_action && $row->priority === 'MONITOR' ? 1 : 0;
            $summary['no_action'] += $row->contract_valid && ! $row->needs_business_action ? 1 : 0;
            $summary['policy_review_recommended'] += $row->policy_review_needed ? 1 : 0;
            $summary['failures'] += $row->contract_valid ? 0 : 1;
            $summary['input_tokens'] += (int) $row->input_tokens;
            $summary['output_tokens'] += (int) $row->output_tokens;
            $summary['latency_ms'] += (float) $row->latency_ms;
            $summary['ordinary_negative_escalated'] += $this->ordinaryNegativeEscalatedRecord($alerts, $review, $row) ? 1 : 0;

            if ($isRecurring) {
                $code = (string) $row->primary_issue_code;
                $summary['recurring'][$code] = ($summary['recurring'][$code] ?? 0) + 1;
            }
        }

        $artifact = $this->writeArtifact($tenantId, $cases, $summary);

        $this->table(['Metric', 'Value'], [
            ['Reviews in store', count($cases)],
            ['Existing-alert reviews', collect($cases)->where('current_alert_exists', true)->count()],
            ['Ordinary reviews', collect($cases)->where('current_alert_exists', false)->count()],
            ['VNEXT needs business action', $summary['needs_action']],
            ['VNEXT no action', $summary['no_action']],
            ['Policy review recommended', $summary['policy_review_recommended']],
            ['Failures', $summary['failures']],
            ['Total input tokens', $summary['input_tokens']],
            ['Total output tokens', $summary['output_tokens']],
        ]);

        $this->info('Artifact: '.$artifact['markdown']);

        return self::SUCCESS;
    }

    /**
     * Recompute recurrence for persisted shadow rows.
     *
     * Recurrence is a database fact, not a model output, so it can always be
     * recomputed deterministically — no AI call, no production mutation.
     */
    private function wantsNormalizeRecurrence(): bool
    {
        return (bool) $this->option('normalize-recurrence') || (bool) $this->option('refresh-recurrence');
    }

    /**
     * Optional location scope: one id, or a comma-separated list so the full
     * corpus can be analyzed by several parallel workers, each writing only its
     * own reviews.
     *
     * @return array<int, int>
     */
    private function locationIds(): array
    {
        $ids = [];

        if (filled($this->option('location-id'))) {
            $ids[] = (int) $this->option('location-id');
        }

        foreach (explode(',', (string) $this->option('location-ids')) as $candidate) {
            $candidate = trim($candidate);
            if ($candidate !== '' && ctype_digit($candidate)) {
                $ids[] = (int) $candidate;
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * Optional id shard, expressed as `i/n` (0-based index).
     *
     * @return array{0: int, 1: int}|null
     */
    private function shard(): ?array
    {
        $raw = trim((string) $this->option('shard'));
        if ($raw === '' || ! preg_match('/^(\d+)\/(\d+)$/', $raw, $matches) === 1) {
            return null;
        }

        $index = (int) $matches[1];
        $count = (int) $matches[2];

        if ($count < 2 || $index >= $count) {
            return null;
        }

        return [$index, $count];
    }

    /**
     * Recompute recurrence for persisted shadow rows from the FULL corpus.
     *
     * Recurrence is a database fact, not a model output, so it can always be
     * recomputed deterministically — no AI call, no production mutation. The
     * windows are anchored on each review's own date, which is what makes the
     * result independent of processing order.
     */
    private function normalizeRecurrence(int $tenantId): void
    {
        $recurrence = app(CustomerIssueRecurrenceService::class);

        $rows = CustomerIssueAnalysis::query()
            ->where('tenant_id', $tenantId)
            ->where('prompt_version', CustomerIssueIntelligenceEngine::PROMPT_VERSION)
            ->with('review')
            ->get();

        /* Backfill the corpus timestamp for rows written before Step 26A.1. */
        CustomerIssueAnalysis::query()
            ->where('tenant_id', $tenantId)
            ->whereNull('review_occurred_at')
            ->with('review')
            ->get()
            ->each(function (CustomerIssueAnalysis $row) use ($recurrence): void {
                if ($row->review === null) {
                    return;
                }

                CustomerIssueAnalysis::query()
                    ->whereKey($row->id)
                    ->update(['review_occurred_at' => $recurrence->reviewDate($row->review)]);
            });

        $updated = 0;
        foreach ($rows as $row) {
            if ($row->review === null) {
                continue;
            }

            CustomerIssueAnalysis::query()
                ->whereKey($row->id)
                ->update(['recurrence' => $recurrence->facts($row->review, (string) $row->primary_issue_code)]);
            $updated++;
        }

        $this->info("Recurrence facts normalized for {$updated} shadow rows from the full corpus (0 AI calls).");
    }

    /**
     * @param  Collection<int, ReviewRiskAlert>  $alerts
     */
    private function ordinaryNegativeEscalatedRecord(Collection $alerts, Review $review, CustomerIssueAnalysis $row): bool
    {
        return $alerts->isEmpty()
            && (int) $review->rating <= 3
            && $row->needs_business_action
            && in_array($row->priority, ['ACT_NOW', 'NEEDS_ATTENTION'], true)
            && $row->primary_issue_code === CustomerIssueCode::OTHER
            && ! $row->sensitive;
    }

    /**
     * @return Collection<int, Review>
     */
    private function selectReviews(int $tenantId): Collection
    {
        $reviewId = (int) $this->option('review-id');
        if ($reviewId > 0) {
            return Review::query()->where('tenant_id', $tenantId)->whereKey($reviewId)->get();
        }

        $base = Review::query()
            ->where('tenant_id', $tenantId)
            ->when($this->locationIds() !== [], fn ($query) => $query->whereIn('location_id', $this->locationIds()))
            ->when($this->shard() !== null, fn ($query) => $query->whereRaw('reviews.id % ? = ?', [$this->shard()[1], $this->shard()[0]]));

        if ($this->option('all-reviews')) {
            return (clone $base)->orderBy('id')->get();
        }

        $alertReviewIds = ReviewRiskAlert::query()
            ->where('tenant_id', $tenantId)
            ->when($this->locationIds() !== [], fn ($query) => $query->whereIn('location_id', $this->locationIds()))
            ->orderByDesc('id')
            ->pluck('review_id')
            ->unique()
            ->values();

        $alertLimit = (int) $this->option('alert-limit');
        if ($alertLimit > 0) {
            $alertReviewIds = $alertReviewIds->take($alertLimit);
        }

        $alertReviews = (clone $base)->whereIn('id', $alertReviewIds->all())->get();

        $ordinaryLimit = max(0, (int) $this->option('ordinary-limit'));
        $ordinary = (clone $base)
            ->whereNotIn('id', $alertReviewIds->all())
            ->whereNull('source_removed_at')
            ->orderBy('rating')
            ->orderByDesc('reviewed_at')
            ->limit($ordinaryLimit)
            ->get();

        $challenge = $this->challengeReviews($tenantId, $alertReviewIds);

        return $alertReviews
            ->concat($ordinary)
            ->concat($challenge)
            ->unique('id')
            ->values();
    }

    /**
     * Step 26A §11 — make sure the run actually contains real-world cases.
     *
     * @param  Collection<int, int>  $excludeIds
     * @return Collection<int, Review>
     */
    private function challengeReviews(int $tenantId, Collection $excludeIds): Collection
    {
        $limit = max(0, (int) $this->option('challenge-limit'));
        if ($limit === 0) {
            return collect();
        }

        $candidates = Review::query()
            ->where('tenant_id', $tenantId)
            ->whereNotIn('id', $excludeIds->all())
            ->whereNotNull('review_text')
            ->where('review_text', '!=', '')
            ->orderByDesc('reviewed_at')
            ->limit(400)
            ->get();

        $selected = collect();

        foreach (self::CHALLENGE_PATTERNS as $pattern) {
            $match = $candidates->first(fn (Review $review): bool => preg_match($pattern, (string) $review->review_text) === 1);
            if ($match !== null) {
                $selected->push($match);
            }
        }

        $mixed = $candidates->first(fn (Review $review): bool => (int) $review->rating === 3);
        if ($mixed !== null) {
            $selected->push($mixed);
        }

        $shortOneStar = $candidates->first(fn (Review $review): bool => (int) $review->rating === 1 && mb_strlen(trim((string) $review->review_text)) < 120);
        if ($shortOneStar !== null) {
            $selected->push($shortOneStar);
        }

        return $selected->unique('id')->take($limit)->values();
    }

    /**
     * @param  Collection<int, ReviewRiskAlert>  $alerts
     * @return array<string, mixed>
     */
    private function currentSnapshot(Review $review, Collection $alerts): array
    {
        $primary = $alerts->sortByDesc('risk_score')->first();
        $analysisResult = $primary?->review_analysis_result_id !== null
            ? ReviewAnalysisResult::query()->find($primary->review_analysis_result_id)
            : null;

        return [
            'alert_exists' => $alerts->isNotEmpty(),
            'alert_count' => $alerts->count(),
            'categories' => $alerts->pluck('category')->unique()->values()->all(),
            'priority' => $primary?->getCompositeSeverityAttribute(),
            'risk_type' => $primary?->getBiggestRiskAttribute(),
            'risk_level' => $primary?->risk_level ?? $analysisResult?->risk_level,
            'risk_score' => $primary?->risk_score,
            'status' => $primary?->status,
            'triage_summary' => $primary?->getManagerSummaryAttribute(),
            'why_it_matters' => $primary?->getBusinessImpactAttribute(),
            'manager_action' => $primary?->getOwnerActionLabelAttribute(),
            'recommended_action' => $primary?->recommended_action ?? $analysisResult?->recommended_action,
            'summary' => $primary?->summary ?? $analysisResult?->summary,
            'complaint_categories' => $primary?->complaint_categories ?? $analysisResult?->complaint_categories,
            'triage_source' => data_get($primary?->metadata, 'risk_alert_triage.source'),
            'triage_provider_attempted' => (bool) data_get($primary?->metadata, 'risk_alert_triage.provider_attempted'),
            'due_label' => $primary?->getDueLabelAttribute(),
            'assigned_team' => $primary?->getAssignedTeamLabelAttribute(),
            'review_text' => (string) $review->review_text,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function vnextSnapshot($analysis): array
    {
        return [
            'needs_business_action' => $analysis->needsBusinessAction,
            'priority' => $analysis->priority,
            'primary_issue' => $analysis->primaryIssue,
            'primary_issue_code' => $analysis->primaryIssueCode,
            'issue_codes' => $analysis->issueCodes,
            'what_happened' => $analysis->whatHappened,
            'recommended_next_step' => $analysis->recommendedNextStep,
            'reply_timing' => $analysis->replyTiming,
            'customer_recovery_goal' => $analysis->customerRecoveryGoal,
            'things_to_check' => $analysis->thingsToCheck,
            'policy_review_needed' => $analysis->policyReviewNeeded,
            'policy_reason' => $analysis->policyReason,
            'sensitive' => $analysis->sensitive,
            'contract_valid' => $analysis->contractValid,
            'failure_reason' => $analysis->failureReason,
            'provider' => $analysis->meta['provider'] ?? null,
            'model' => $analysis->meta['model'] ?? null,
            'playbook_version' => $analysis->meta['playbook_version'] ?? null,
        ];
    }

    /**
     * An ordinary negative review (no real issue, only a reply needed) that
     * VNext wrongly turns into business action is exactly the failure mode
     * Step 26A must avoid.
     *
     * @param  Collection<int, ReviewRiskAlert>  $alerts
     */
    private function ordinaryNegativeEscalated(Collection $alerts, Review $review, $analysis): bool
    {
        return $alerts->isEmpty()
            && (int) $review->rating <= 3
            && $analysis->needsBusinessAction
            && in_array($analysis->priority, ['ACT_NOW', 'NEEDS_ATTENTION'], true)
            && $analysis->primaryIssueCode === CustomerIssueCode::OTHER
            && ! $analysis->sensitive;
    }

    /**
     * @param  array<int, array<string, mixed>>  $cases
     * @param  array<string, mixed>  $summary
     * @return array{markdown: string, json: string}
     */
    private function writeArtifact(int $tenantId, array $cases, array $summary): array
    {
        $directory = (string) ($this->option('output') ?: storage_path('app/greplio/customer-issue-intelligence'));
        File::ensureDirectoryExists($directory);

        $stamp = now()->format('Ymd-His');
        $taskConfig = config('services.greplio.ai_manager.tasks.'.GreplioAiTask::CUSTOMER_ISSUE_INTELLIGENCE, []);
        $provider = config('services.greplio.ai_manager.provider');
        $model = config('services.greplio.ai_manager.providers.'.config('services.greplio.ai_manager.provider').'.model');
        $playbook = app(CustomerRecoveryPlaybookService::class)->current();

        $payload = [
            'step' => 'STEP26A_CUSTOMER_ISSUE_INTELLIGENCE_VNEXT',
            'generated_at' => now()->toISOString(),
            'tenant_id' => $tenantId,
            'provider' => $provider,
            'model' => $model,
            'prompt_version' => CustomerIssueIntelligenceEngine::PROMPT_VERSION,
            'task_config' => $taskConfig,
            'playbook' => $playbook,
            'issue_taxonomy' => CustomerIssueCode::labels(),
            'summary' => $summary,
            'cases' => $cases,
        ];

        $jsonPath = $directory.'/step26a-shadow-'.$stamp.'.json';
        File::put($jsonPath, json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

        $markdown = $this->markdown($payload);
        $markdownPath = $directory.'/step26a-shadow-'.$stamp.'.md';
        File::put($markdownPath, $markdown);

        File::put($directory.'/step26a-shadow-latest.md', $markdown);
        File::put($directory.'/step26a-shadow-latest.json', json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

        return ['markdown' => $markdownPath, 'json' => $jsonPath];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function markdown(array $payload): string
    {
        $cases = $payload['cases'];
        $summary = $payload['summary'];

        $lines = [];
        $lines[] = '# STEP26A — CUSTOMER ISSUE INTELLIGENCE VNEXT (SHADOW)';
        $lines[] = '';
        $lines[] = '- generated_at: '.$payload['generated_at'];
        $lines[] = '- tenant_id: '.$payload['tenant_id'];
        $lines[] = '- provider: '.$payload['provider'].' · model: '.$payload['model'];
        $lines[] = '- prompt_version: '.$payload['prompt_version'];
        $lines[] = '- playbook: '.$payload['playbook']['version'].' (baseline: '.($payload['playbook']['is_baseline'] ? 'yes' : 'no').')';
        $lines[] = '- reviews tested: '.count($cases);
        $lines[] = '- existing-alert reviews: '.collect($cases)->where('current_alert_exists', true)->count();
        $lines[] = '- ordinary reviews: '.collect($cases)->where('current_alert_exists', false)->count();
        $lines[] = '- VNEXT needs action: '.$summary['needs_action'].' · no action: '.$summary['no_action'].' · policy review: '.$summary['policy_review_recommended'];
        $lines[] = '- failures: '.$summary['failures'].' · input tokens: '.$summary['input_tokens'].' · output tokens: '.$summary['output_tokens'];
        $lines[] = '';
        $lines[] = '## Issue taxonomy';
        $lines[] = '';
        foreach ($payload['issue_taxonomy'] as $code => $label) {
            $lines[] = '- '.$code.': '.$label;
        }
        $lines[] = '';
        $lines[] = '## Recurrence facts (database counts)';
        $lines[] = '';
        if ($summary['recurring'] === []) {
            $lines[] = '- No recurring issue detected in this run.';
        } else {
            foreach ($summary['recurring'] as $code => $count) {
                $lines[] = '- '.$code.': '.$count.' reviews with prior occurrences.';
            }
        }
        $lines[] = '';
        $lines[] = '## Playbook guidance given to the engine';
        $lines[] = '';
        $lines[] = '```json';
        $lines[] = json_encode($payload['playbook']['guidance'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $lines[] = '```';
        $lines[] = '';
        $lines[] = '## Cases (CURRENT vs VNEXT)';

        foreach ($cases as $index => $case) {
            $lines[] = '';
            $lines[] = '### '.($index + 1).'. Review #'.$case['review_id'].' · '.$case['rating'].'★ · location '.$case['location_id'].($case['current_alert_exists'] ? ' · has alert' : ' · no alert');
            $lines[] = '';
            $lines[] = '**Review text**';
            $lines[] = '';
            $lines[] = '> '.(trim((string) $case['review_text']) === '' ? '(rating only, no written text)' : str_replace("\n", ' ', (string) $case['review_text']));
            $lines[] = '';
            $lines[] = '**CURRENT**';
            $lines[] = '';
            foreach ($case['current'] as $key => $value) {
                if (in_array($key, ['review_text'], true)) {
                    continue;
                }
                $lines[] = '- '.$key.': '.$this->value($value);
            }
            $lines[] = '';
            $lines[] = '**VNEXT**';
            $lines[] = '';
            foreach ($case['vnext'] as $key => $value) {
                $lines[] = '- '.$key.': '.$this->value($value);
            }
            $lines[] = '';
            $lines[] = '**Recurrence**';
            $lines[] = '';
            foreach ($case['recurrence'] as $key => $value) {
                $lines[] = '- '.$key.': '.$this->value($value);
            }
        }

        $lines[] = '';
        $lines[] = '## Failures';
        $lines[] = '';
        $failures = collect($cases)->filter(fn (array $case): bool => $case['vnext']['contract_valid'] === false);
        if ($failures->isEmpty()) {
            $lines[] = '- none';
        } else {
            foreach ($failures as $case) {
                $lines[] = '- review #'.$case['review_id'].': '.$this->value($case['vnext']['failure_reason']);
            }
        }

        return implode("\n", $lines)."\n";
    }

    private function value(mixed $value): string
    {
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        if ($value === null || $value === '') {
            return '—';
        }

        if (is_array($value)) {
            return $value === [] ? '—' : Str::limit(json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '', 400);
        }

        return Str::limit((string) $value, 400);
    }
}
