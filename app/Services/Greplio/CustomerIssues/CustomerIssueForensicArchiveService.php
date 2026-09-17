<?php

namespace App\Services\Greplio\CustomerIssues;

use App\Constants\CustomerIssueCode;
use App\Constants\CustomerIssuePriority;
use App\Constants\CustomerIssueReplyTiming;
use App\Constants\ReviewReportabilityStatus;
use App\Models\CustomerIssueAnalysis;
use App\Models\CustomerRecoveryPlaybook;
use App\Models\Review;
use App\Models\ReviewReportabilityAnalysis;
use App\Models\ReviewRiskAlert;
use App\Models\Tenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\File;
use RuntimeException;
use ZipArchive;

/**
 * Step 26A.1 — one self-contained forensic package of the Customer Issue
 * Intelligence corpus.
 *
 * Read-only: it reads the shadow store, the current Risk Alerts, the
 * reportability analyses and the active playbook, then writes a private,
 * checksummed ZIP for independent human/ChatGPT review. It never generates an
 * assessment, never touches production alert rows and contains no credentials.
 */
final class CustomerIssueForensicArchiveService
{
    public const ARCHIVE_NAME = 'greplio-customer-issues-step26a1.zip';

    public const ROOT_DIR_NAME = 'greplio-customer-issues-step26a1';

    public function __construct(
        private readonly CustomerIssueIntelligenceEngine $engine,
        private readonly CustomerIssueRecurrenceService $recurrence,
        private readonly CustomerRecoveryPlaybookService $playbook,
    ) {}

    public function archivePath(): string
    {
        $configured = config('services.greplio.customer_issue_archive_path');

        return is_string($configured) && $configured !== ''
            ? $configured
            : $this->baseDir().'/'.self::ARCHIVE_NAME;
    }

    public function baseDir(): string
    {
        $configured = config('services.greplio.customer_issue_archive_dir');

        return is_string($configured) && $configured !== ''
            ? $configured
            : storage_path('app/greplio/customer-issue-intelligence/private');
    }

    /**
     * @return array<string, mixed>
     */
    public function build(Tenant $tenant, ?Carbon $asOf = null): array
    {
        $asOf ??= now();
        $root = $this->baseDir().'/'.self::ROOT_DIR_NAME;

        if (File::exists($root)) {
            File::deleteDirectory($root);
        }

        File::ensureDirectoryExists($root, 0755, true);

        $corpus = $this->corpus($tenant);
        $metrics = $this->metrics($tenant, $corpus, $asOf);
        $playbook = $this->playbookSnapshot();

        $this->write($root.'/README.md', $this->readme($tenant, $metrics, $playbook));
        $this->writeCurrentSystem($root, $tenant);
        $this->writeVnext($root, $corpus, $metrics);
        $this->writeRecurrence($root, $corpus, $asOf);
        $this->writePlaybook($root, $playbook);
        $this->writeProductionCode($root);
        $this->writeMetrics($root, $metrics);

        $manifest = [
            'archive' => self::ARCHIVE_NAME,
            'step' => 'STEP26A.1_CUSTOMER_ISSUE_INTELLIGENCE_FULL_CORPUS',
            'generated_at' => now()->toISOString(),
            'tenant_id' => $tenant->id,
            'tenant_uuid' => $tenant->uuid,
            'prompt_version' => CustomerIssueIntelligenceEngine::PROMPT_VERSION,
            'playbook_version' => $playbook['version'],
            'provider' => config('services.greplio.ai_manager.provider'),
            'model' => config('services.greplio.ai_manager.providers.'.config('services.greplio.ai_manager.provider').'.model'),
            'as_of' => $asOf->toDateString(),
            'metrics' => $metrics,
            'files' => collect(File::allFiles($root))
                ->map(fn ($file): string => str_replace($root.'/', '', $file->getPathname()))
                ->sort()
                ->values()
                ->all(),
        ];

        $this->write($root.'/MANIFEST.json', $this->json($manifest));
        $this->writeChecksums($root);

        $secretScan = $this->secretScan($root);
        $this->write($root.'/secret-scan.json', $this->json($secretScan));
        $this->writeChecksums($root);

        $zipPath = $this->archivePath();
        $this->zip($root, $zipPath);

        return [
            'root' => $root,
            'zip' => $zipPath,
            'sha256' => hash_file('sha256', $zipPath),
            'size_bytes' => File::size($zipPath),
            'zip_valid' => $this->validateZip($zipPath),
            'secret_scan' => $secretScan,
            'metrics' => $metrics,
            'playbook_version' => $playbook['version'],
        ];
    }

    /**
     * @return array{rows: Collection<int, CustomerIssueAnalysis>, reviews: Collection<int, Review>, alerts: Collection<int, ReviewRiskAlert>, reportability: Collection<int, ReviewReportabilityAnalysis>}
     */
    private function corpus(Tenant $tenant): array
    {
        $rows = CustomerIssueAnalysis::query()
            ->where('tenant_id', $tenant->id)
            ->where('prompt_version', CustomerIssueIntelligenceEngine::PROMPT_VERSION)
            ->get();

        $reviewIds = $rows->pluck('review_id')->unique()->all();

        return [
            'rows' => $rows,
            'reviews' => Review::query()->whereIn('id', $reviewIds)->get()->keyBy('id'),
            'alerts' => ReviewRiskAlert::query()->where('tenant_id', $tenant->id)->whereIn('review_id', $reviewIds)->get(),
            'reportability' => ReviewReportabilityAnalysis::query()->where('tenant_id', $tenant->id)->whereIn('review_id', $reviewIds)->get(),
        ];
    }

    /**
     * @param  array<string, mixed>  $corpus
     * @return array<string, mixed>
     */
    private function metrics(Tenant $tenant, array $corpus, Carbon $asOf): array
    {
        /** @var Collection<int, CustomerIssueAnalysis> $rows */
        $rows = $corpus['rows'];
        $reviews = $corpus['reviews'];
        $alertReviewIds = $corpus['alerts']->pluck('review_id')->unique();

        $valid = $rows->where('contract_valid', true);

        $byPriority = collect(CustomerIssuePriority::all())
            ->mapWithKeys(fn (string $priority): array => [$priority => $valid->where('priority', $priority)->count()]);
        $byTiming = collect(CustomerIssueReplyTiming::all())
            ->mapWithKeys(fn (string $timing): array => [$timing => $valid->where('reply_timing', $timing)->count()]);

        $codeDistribution = [];
        foreach ($valid as $row) {
            foreach ((array) $row->issue_codes as $code) {
                $codeDistribution[$code] = ($codeDistribution[$code] ?? 0) + 1;
            }
        }
        arsort($codeDistribution);

        $ratingDistribution = $reviews->map(fn (Review $review): int => (int) $review->rating)->countBy()->sortKeys()->all();

        $ratingOnly = $valid->filter(fn (CustomerIssueAnalysis $row): bool => blank($reviews[$row->review_id]?->review_text));
        $raised = $valid->filter(fn (CustomerIssueAnalysis $row): bool => $row->needs_business_action && ! $alertReviewIds->contains($row->review_id));
        $deScalated = $valid->filter(fn (CustomerIssueAnalysis $row): bool => ! $row->needs_business_action && $alertReviewIds->contains($row->review_id));

        $highRatingRaised = $raised->filter(fn (CustomerIssueAnalysis $row): bool => (int) ($reviews[$row->review_id]?->rating ?? 0) >= 4);

        $surfacedStatuses = [
            ReviewReportabilityStatus::LIKELY_REPORTABLE,
            ReviewReportabilityStatus::POSSIBLY_REPORTABLE,
            ReviewReportabilityStatus::NEEDS_HUMAN_REVIEW,
            ReviewReportabilityStatus::INSUFFICIENT_EVIDENCE,
        ];
        $surfaced = $corpus['reportability']->whereIn('status', $surfacedStatuses);
        $disagreements = $surfaced->filter(function (ReviewReportabilityAnalysis $analysis) use ($valid): bool {
            $row = $valid->firstWhere('review_id', $analysis->review_id);

            return $row !== null && ! $row->policy_review_needed;
        });

        $latencies = $valid->pluck('latency_ms')->filter()->map(fn ($value): int => (int) $value);

        return [
            'total_reviews' => Review::query()->where('tenant_id', $tenant->id)->count(),
            'total_analyzed' => $rows->count(),
            'contract_valid' => $valid->count(),
            'contract_invalid' => $rows->count() - $valid->count(),
            'needs_business_action' => $valid->where('needs_business_action', true)->count(),
            'no_business_action' => $valid->where('needs_business_action', false)->count(),
            'priority' => $byPriority->all(),
            'reply_timing' => $byTiming->all(),
            'issue_distribution_primary' => $valid->groupBy('primary_issue_code')->map->count()->sortDesc()->all(),
            'issue_distribution_all_codes' => $codeDistribution,
            'rating_distribution' => $ratingDistribution,
            'sensitive_count' => $valid->where('sensitive', true)->count(),
            'policy_review_count' => $valid->where('policy_review_needed', true)->count(),
            'current_alert_reviews' => $alertReviewIds->count(),
            'current_alert_reviews_deescalated' => $deScalated->count(),
            'current_non_alert_reviews_analyzed' => $valid->reject(fn (CustomerIssueAnalysis $row): bool => $alertReviewIds->contains($row->review_id))->count(),
            'current_non_alert_reviews_raised' => $raised->count(),
            'rating_only_reviews' => $ratingOnly->count(),
            'rating_only_raised' => $ratingOnly->where('needs_business_action', true)->count(),
            'high_rating_raised' => $highRatingRaised->count(),
            'reportability_surfaced' => $surfaced->count(),
            'reportability_disagreements' => $disagreements->count(),
            'reportability_status_counts' => $corpus['reportability']->groupBy('status')->map->count()->all(),
            'tokens' => ['input' => (int) $valid->sum('input_tokens'), 'output' => (int) $valid->sum('output_tokens')],
            'latency_ms' => [
                'mean' => $latencies->isEmpty() ? null : (int) round($latencies->avg()),
                'min' => $latencies->isEmpty() ? null : (int) $latencies->min(),
                'max' => $latencies->isEmpty() ? null : (int) $latencies->max(),
            ],
            'as_of' => $asOf->toDateString(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function playbookSnapshot(): array
    {
        $current = $this->playbook->current();
        $row = CustomerRecoveryPlaybook::query()
            ->where('status', CustomerRecoveryPlaybook::STATUS_ACTIVE)
            ->latest('id')
            ->first();

        return $current + [
            'notes' => $row?->notes,
            'source_digest' => $row?->source_digest,
            'stored_sources' => $row?->sources ?? [],
        ];
    }

    /**
     * @param  array<string, mixed>  $metrics
     * @param  array<string, mixed>  $playbook
     */
    private function readme(Tenant $tenant, array $metrics, array $playbook): string
    {
        $provider = (string) config('services.greplio.ai_manager.provider');
        $model = (string) config("services.greplio.ai_manager.providers.{$provider}.model");

        return implode("\n", [
            '# Greplio — Customer Issue Intelligence full-corpus forensic package (Step 26A.1)',
            '',
            'Self-contained evidence for independent review of the shadow Customer Issue Intelligence engine.',
            '',
            '| Fact | Value |',
            '| --- | --- |',
            '| Tenant | '.$tenant->id.' ('.$tenant->uuid.') |',
            '| Generated | '.now()->toISOString().' |',
            '| Prompt version | '.CustomerIssueIntelligenceEngine::PROMPT_VERSION.' |',
            '| Playbook version | '.$playbook['version'].' |',
            '| Provider / model | '.$provider.' / '.$model.' |',
            '| Reviews in tenant | '.$metrics['total_reviews'].' |',
            '| Reviews analyzed | '.$metrics['total_analyzed'].' |',
            '| Needs business action | '.$metrics['needs_business_action'].' |',
            '| No business action | '.$metrics['no_business_action'].' |',
            '| Policy review recommended | '.$metrics['policy_review_count'].' |',
            '| Sensitive | '.$metrics['sensitive_count'].' |',
            '',
            '## What this is',
            '',
            'Greplio is building a customer-recovery manager, not a compliance dashboard. For every review the',
            'engine answers WHAT HAPPENED? · DO I NEED TO ACT? · WHAT SHOULD I DO NEXT? · IS THIS HAPPENING',
            'REPEATEDLY? The AI classifies; every count and trend comes from the database.',
            '',
            '## Safety of this run',
            '',
            '- Shadow mode only: the engine writes to `customer_issue_analyses` and nothing else.',
            '- Production Risk Alert behaviour, rows and the Reviews/Reports UI are unchanged.',
            '- No Google write of any kind (no reply, post or report).',
            '- No credentials, tokens or `.env` values are included; `secret-scan.json` records the scan.',
            '',
            '## Sections',
            '',
            '- `current-system/` — how the current Risk Alert engine works today, plus its full alert dataset.',
            '- `vnext/` — every analyzed review with its VNext assessment (JSON + CSV), readable CURRENT vs VNEXT and the challenge sets.',
            '- `recurrence/` — normalized corpus counts, 30d vs previous 30d, 90d, and the methodology.',
            '- `playbook/` — the active structured playbook, its source manifest, refresh results and the prompt used.',
            '- `production-code/` — the CustomerIssues source, tests and schema summary actually shipped.',
            '- `metrics/` — full-corpus metrics plus latency, tokens and the cost situation.',
            '',
            '## Reading a disagreement',
            '',
            'Where VNext keeps `policy_review_needed = false` for a review the reportability analysis surfaced,',
            'the review entry explains the customer-recovery reasoning. A damaging review is not a policy case;',
            'a credible policy violation is still surfaced.',
            '',
            '## Integrity',
            '',
            '- `MANIFEST.json` lists every file and the headline metrics.',
            '- `SHA256SUMS` covers every file except itself; `secret-scan.json` records the credential scan.',
        ])."\n";
    }

    private function writeCurrentSystem(string $root, Tenant $tenant): void
    {
        $alerts = ReviewRiskAlert::query()->where('tenant_id', $tenant->id)->with('review')->get();
        $reviews = Review::query()->whereIn('id', $alerts->pluck('review_id')->unique()->all())->get()->keyBy('id');

        $rows = $alerts->map(fn (ReviewRiskAlert $alert): array => [
            'review_id' => $alert->review_id,
            'location_id' => $alert->location_id,
            'category' => $alert->category,
            'alert_key' => $alert->alert_key,
            'matched_keyword' => $alert->matched_keyword,
            'severity' => $alert->severity,
            'risk_score' => $alert->risk_score,
            'risk_level' => $alert->risk_level,
            'status' => $alert->status,
            'recommended_action' => $alert->recommended_action,
            'summary' => $alert->summary,
            'rating' => $reviews[$alert->review_id]?->rating,
            'review_text' => (string) ($reviews[$alert->review_id]?->review_text ?? ''),
        ]);

        $this->write($root.'/current-system/current-risk-alert-flow.md', $this->currentSystemDoc($tenant, $rows));
        $this->write($root.'/current-system/current-alerts.json', $this->json($rows->all()));
        $this->writeCsv($root.'/current-system/current-alerts.csv', $rows->all());
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $rows
     */
    private function currentSystemDoc(Tenant $tenant, Collection $rows): string
    {
        $lines = [
            '# Current Risk Alert system (unchanged by Step 26A / 26A.1)',
            '',
            '- Classifier A: `App\Services\Greplio\ReviewRiskClassifier` — keyword/rating rules invoked from',
            '  `ReviewSyncService`; categories `low_rating`, `risky_keyword`, `industry_keyword`.',
            '- Classifier B: `App\Services\Greplio\ReviewRiskAlertService::process(ReviewAnalysisResult)` —',
            '  converts the deterministic `ReviewIntelligenceService` v1 analysis into the `review_intelligence`',
            '  alert (`alert_key` = `analysis:v1`), a `ReputationTask` and a `GreplioAlert`.',
            '- UI priority is the composite severity; the manager brief (what happened / why it matters / owner',
            '  action / next steps / evidence / reply guidance / SLA) comes from `ReviewRiskTriageService` v2 —',
            '  deterministic by default, with an optional AI path that calls the OpenAI endpoint directly.',
            '- Reportability is a separate specialist workflow (`ReviewReportabilityAnalysis` +',
            '  `GoogleReviewPolicySourceService`).',
            '',
            '## Alert dataset for tenant '.$tenant->id,
            '',
            '| Metric | Value |',
            '| --- | --- |',
            '| Alerts | '.$rows->count().' |',
            '| Reviews with at least one alert | '.$rows->pluck('review_id')->unique()->count().' |',
            '| Open alerts | '.$rows->where('status', 'open')->count().' |',
            '',
            'By category:',
        ];

        foreach ($rows->groupBy('category')->map->count()->sortDesc() as $category => $count) {
            $lines[] = '- '.$category.': '.$count;
        }

        return implode("\n", $lines)."\n";
    }

    /**
     * @param  array<string, mixed>  $corpus
     * @param  array<string, mixed>  $metrics
     */
    private function writeVnext(string $root, array $corpus, array $metrics): void
    {
        /** @var Collection<int, CustomerIssueAnalysis> $rows */
        $rows = $corpus['rows'];
        $reviews = $corpus['reviews'];
        $alertsByReview = $corpus['alerts']->groupBy('review_id');

        $records = $rows
            ->map(fn (CustomerIssueAnalysis $row): array => $this->record($row, $reviews[$row->review_id] ?? null, $alertsByReview->get($row->review_id, collect())))
            ->sortBy(fn (array $record): string => sprintf('%010d', $record['review_id']))
            ->values();

        $this->write($root.'/vnext/reviews-vnext.json', $this->json($records->all()));
        $this->writeCsv($root.'/vnext/reviews-vnext.csv', $records->all());
        $this->write($root.'/vnext/current-vs-vnext.md', $this->comparisonDoc($records));
        $this->write($root.'/vnext/act-now.md', $this->section($records->where('vnext.priority', CustomerIssuePriority::ACT_NOW), 'Every ACT_NOW case'));
        $this->write($root.'/vnext/newly-raised.md', $this->section($this->raised($records), 'Every review VNext raises that has no current alert'));
        $this->write($root.'/vnext/de-escalated.md', $this->section($this->deescalated($records), 'Every existing alert VNext de-escalates'));
        $this->write($root.'/vnext/other-cases.md', $this->section($records->where('vnext.primary_issue_code', CustomerIssueCode::OTHER), 'Every OTHER case'));
        $this->write($root.'/vnext/sensitive-cases.md', $this->section($records->where('vnext.sensitive', true), 'Every sensitive case'));
        $this->write($root.'/vnext/policy-cases.md', $this->policyDoc($records));
        $this->write($root.'/vnext/internal-action-cases.md', $this->internalActionDoc($records));
        $this->write($root.'/vnext/metrics-summary.md', $this->metricsDoc($metrics));
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $records
     * @return Collection<int, array<string, mixed>>
     */
    private function raised(Collection $records): Collection
    {
        return $records->filter(fn (array $record): bool => ! $record['current']['alert_exists'] && $record['vnext']['needs_business_action']);
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $records
     * @return Collection<int, array<string, mixed>>
     */
    private function deescalated(Collection $records): Collection
    {
        return $records->filter(fn (array $record): bool => $record['current']['alert_exists'] && ! $record['vnext']['needs_business_action']);
    }

    /**
     * @param  Collection<int, ReviewRiskAlert>  $alerts
     * @return array<string, mixed>
     */
    private function record(CustomerIssueAnalysis $row, ?Review $review, Collection $alerts): array
    {
        $primary = $alerts->sortByDesc('risk_score')->first();

        return [
            'review_id' => (int) $row->review_id,
            'location_id' => (int) $row->location_id,
            'rating' => $review?->rating,
            'reviewed_at' => $review?->reviewed_at,
            'review_text' => (string) $review?->review_text,
            'current' => [
                'alert_exists' => $alerts->isNotEmpty(),
                'categories' => $alerts->pluck('category')->unique()->values()->all(),
                'priority' => $primary?->getCompositeSeverityAttribute(),
                'risk_type' => $primary?->getBiggestRiskAttribute(),
                'risk_level' => $primary?->risk_level,
                'risk_score' => $primary?->risk_score,
                'why_it_matters' => $primary?->getBusinessImpactAttribute(),
                'manager_action' => $primary?->getOwnerActionLabelAttribute(),
                'summary' => $primary?->summary,
            ],
            'vnext' => [
                'needs_business_action' => (bool) $row->needs_business_action,
                'priority' => $row->priority,
                'primary_issue' => $row->primary_issue,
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
                'recurrence' => $row->recurrence,
            ],
            'reportability' => $this->reportabilityFor((int) $row->review_id),
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function reportabilityFor(int $reviewId): ?array
    {
        $analysis = ReviewReportabilityAnalysis::query()->where('review_id', $reviewId)->first();

        if ($analysis === null) {
            return null;
        }

        return [
            'status' => $analysis->status,
            'confidence_level' => $analysis->confidence_level,
            'recommended_policy_category' => $analysis->recommended_policy_category,
            'report_status' => $analysis->report_status,
        ];
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $records
     */
    private function comparisonDoc(Collection $records): string
    {
        $lines = [
            '# CURRENT vs VNEXT (full corpus)',
            '',
            'CURRENT = what the production Risk Alert system surfaces today. VNEXT = the shadow Customer Issue',
            'Intelligence assessment produced by '.CustomerIssueIntelligenceEngine::PROMPT_VERSION.'.',
        ];

        foreach ($records as $record) {
            $vnext = $record['vnext'];
            $current = $record['current'];

            $currentLine = $current['alert_exists']
                ? 'priority '.$this->text($current['priority']).' · risk type '.$this->text($current['risk_type'])
                    .' · why '.$this->text($current['why_it_matters']).' · action '.$this->text($current['manager_action'])
                : 'no alert in the current system';

            $lines[] = '';
            $lines[] = '## Review '.$record['review_id'].' · '.$record['rating'].'★ · '.($current['alert_exists'] ? 'existing alert' : 'no alert');
            $lines[] = '';
            $lines[] = '**Review:** '.($record['review_text'] === '' ? '(rating only, no written text)' : str_replace("\n", ' ', (string) $record['review_text']));
            $lines[] = '';
            $lines[] = '**CURRENT:** '.$currentLine;
            $lines[] = '';
            $lines[] = '**VNEXT:** '.($vnext['needs_business_action'] ? $vnext['priority'] : 'no business action').' · '.$vnext['primary_issue_code'].' · '.$vnext['reply_timing'];
            $lines[] = '';
            $lines[] = '- what happened: '.$this->text($vnext['what_happened']);
            $lines[] = '- next step: '.$this->text($vnext['recommended_next_step']);
            $lines[] = '- recovery goal: '.$this->text($vnext['customer_recovery_goal']);
            $lines[] = '- things to check: '.(empty($vnext['things_to_check']) ? '—' : implode(' | ', $vnext['things_to_check']));
            $lines[] = '- recurrence: '.$this->text($vnext['recurrence']['insight'] ?? null);
            $lines[] = '- policy review: '.($vnext['policy_review_needed'] ? 'yes — '.$this->text($vnext['policy_reason']) : 'no');
        }

        return implode("\n", $lines)."\n";
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $records
     */
    private function section(Collection $records, string $title): string
    {
        $lines = ['# '.$title, '', 'Records: '.$records->count()];

        foreach ($records as $record) {
            $vnext = $record['vnext'];
            $lines[] = '';
            $lines[] = '## Review '.$record['review_id'].' · '.$record['rating'].'★';
            $lines[] = '';
            $lines[] = 'Review: '.($record['review_text'] === '' ? '(rating only)' : str_replace("\n", ' ', (string) $record['review_text']));
            $lines[] = '';
            $lines[] = '- priority: '.$vnext['priority'].' · needs action: '.($vnext['needs_business_action'] ? 'yes' : 'no');
            $lines[] = '- issue: '.$this->text($vnext['primary_issue']).' ('.$vnext['primary_issue_code'].')';
            $lines[] = '- what happened: '.$this->text($vnext['what_happened']);
            $lines[] = '- next step: '.$this->text($vnext['recommended_next_step']);
            $lines[] = '- reply timing: '.$vnext['reply_timing'].' · sensitive: '.($vnext['sensitive'] ? 'yes' : 'no');
            $lines[] = '- recurrence: '.$this->text($vnext['recurrence']['insight'] ?? null);
        }

        return implode("\n", $lines)."\n";
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $records
     */
    private function policyDoc(Collection $records): string
    {
        $lines = [
            '# Policy / reportability comparison',
            '',
            'VNEXT recommends a policy review only for a credible Google policy issue. Reportable Reviews',
            'surfaces candidates at statuses likely_reportable, possibly_reportable, needs_human_review and',
            'insufficient_evidence. Every disagreement is listed for human review.',
            '',
            '| Review | Rating | Reportability status | VNext policy review | VNext reason | Agreement |',
            '| --- | --- | --- | --- | --- | --- |',
        ];

        foreach ($records as $record) {
            $reportability = $record['reportability'];
            $surfaced = $reportability !== null && $reportability['status'] !== ReviewReportabilityStatus::NOT_REPORTABLE;

            if ($reportability === null && ! $record['vnext']['policy_review_needed']) {
                continue;
            }

            $agreement = (bool) $record['vnext']['policy_review_needed'] === $surfaced;
            $status = $reportability['status'] ?? 'not analyzed';
            $reason = $this->text($record['vnext']['policy_reason']);

            $lines[] = '| '.$record['review_id'].' | '.$record['rating'].' | '.$status.' | '
                .($record['vnext']['policy_review_needed'] ? 'yes' : 'no').' | '.$reason.' | '
                .($agreement ? 'agree' : 'REVIEW').' |';
        }

        return implode("\n", $lines)."\n";
    }

    /**
     * Reviews whose recommendation touches refunds, payments, staffing,
     * cleaning, reservations or other internal operations: the grounding spot
     * check required by Step 26A.1 §3.
     *
     * @param  Collection<int, array<string, mixed>>  $records
     */
    private function internalActionDoc(Collection $records): string
    {
        $pattern = '/refund|charge|billing|payment|invoice|staff|roster|shift|clean|hygiene|reservation|booking|log/i';

        // Naming a concrete internal system is allowed, but only the review may
        // make the subject clear; the recommendation must stay verifiable when
        // Greplio has no proof that the system or record exists.
        $namedRecordPattern = '/(cleaning log|cleaning schedule|order ticket|kitchen display|kitchen ticket|'
            .'bar ticket|security footage|camera footage|footage|pos system|point of sale|register tape|rota|'
            .'inventory system|booking system|reservation system|staffing plan|shift log|maintenance log|checklist)/i';

        $matches = $records->filter(fn (array $record): bool => preg_match($pattern, (string) $record['vnext']['recommended_next_step']) === 1);

        $lines = [
            '# Recommendations touching internal operations (grounding spot check)',
            '',
            'Records: '.$matches->count(),
            '',
            'Each recommendation must separate KNOWN FACT from CUSTOMER CLAIM and recommend VERIFY → possible',
            'action. Unconditional instructions about internal records are grounding failures and are flagged.',
            '',
        ];

        $flagged = 0;
        $namedRecords = 0;
        $namedRecordIds = [];

        foreach ($matches as $record) {
            $step = (string) $record['vnext']['recommended_next_step'];
            $suspicious = preg_match('/^\s*(reverse|refund|fix|replace|change|contact the)/i', $step) === 1
                || preg_match('/\b(without (checking|verifying)|regardless of)\b/i', $step) === 1;

            if ($suspicious) {
                $flagged++;
            }

            $namesRecord = preg_match($namedRecordPattern, $step) === 1;

            if ($namesRecord) {
                $namedRecords++;
                $namedRecordIds[] = $record['review_id'];
            }

            $lines[] = '- review '.$record['review_id'].' ('.$record['rating'].'★)'
                .($suspicious ? ' — **GROUNDING REVIEW**' : '')
                .($namesRecord ? ' — names an internal record' : '');
            $lines[] = '  - '.$this->text($step);
        }

        $lines[] = '';
        $lines[] = 'Unconditional internal instructions flagged: '.$flagged.'.';
        $lines[] = 'Recommendations naming a concrete internal record/system that was not part of the supplied '
            .'context (verify-first wording, but the system is assumed to exist): '.$namedRecords.'.';

        if ($namedRecordIds !== []) {
            $lines[] = 'Named-record review ids: '.implode(', ', $namedRecordIds).'.';
        }

        return implode("\n", $lines)."\n";
    }

    private function text(mixed $value): string
    {
        $text = trim((string) ($value ?? ''));

        return $text === '' ? '—' : $text;
    }

    /**
     * @param  array<string, mixed>  $corpus
     */
    private function writeRecurrence(string $root, array $corpus, Carbon $asOf): void
    {
        /** @var Collection<int, CustomerIssueAnalysis> $rows */
        $rows = $corpus['rows'];

        $byLocation = [];
        $totals = [];
        foreach ($rows->pluck('location_id')->unique()->values() as $locationId) {
            $summary = $this->recurrence->corpusSummary((int) $locationId, $asOf);
            $byLocation[(string) $locationId] = $summary;

            foreach ($summary['counts'] as $code => $counts) {
                $totals[$code] ??= ['last_30_days' => 0, 'previous_30_days' => 0, 'last_90_days' => 0];
                $totals[$code]['last_30_days'] += (int) $counts['last_30_days'];
                $totals[$code]['previous_30_days'] += (int) $counts['previous_30_days'];
                $totals[$code]['last_90_days'] += (int) $counts['last_90_days'];
            }
        }

        $this->write($root.'/recurrence/normalized-issue-counts.json', $this->json([
            'as_of' => $asOf->toDateString(),
            'prompt_version' => CustomerIssueIntelligenceEngine::PROMPT_VERSION,
            'totals_by_issue_code' => $totals,
            'by_location' => $byLocation,
        ]));

        $windows = ['# 30-day vs previous-30-day recurrence (corpus window ending '.$asOf->toDateString().')', '', '| Issue | Last 30d | Previous 30d | Delta | Trend | Last 90d |', '| --- | --- | --- | --- | --- | --- |'];
        $ninety = ['# 90-day recurrence counts', '', '| Issue | Last 90d | Last 30d |', '| --- | --- | --- |'];

        foreach ($totals as $code => $counts) {
            $delta = (int) $counts['last_30_days'] - (int) $counts['previous_30_days'];
            $trend = $delta > 0 ? 'rising' : ($delta < 0 ? 'falling' : 'flat');

            $windows[] = '| '.$code.' | '.$counts['last_30_days'].' | '.$counts['previous_30_days'].' | '.($delta > 0 ? '+' : '').$delta.' | '.$trend.' | '.$counts['last_90_days'].' |';
            $ninety[] = '| '.$code.' | '.$counts['last_90_days'].' | '.$counts['last_30_days'].' |';
        }

        $this->write($root.'/recurrence/windows-30d-vs-prev30d.md', implode("\n", $windows)."\n");
        $this->write($root.'/recurrence/90d-counts.md', implode("\n", $ninety)."\n");

        $this->write($root.'/recurrence/methodology.md', implode("\n", [
            '# Recurrence methodology (Step 26A.1)',
            '',
            'The AI classifies; the database counts. No count in this package was produced by the model.',
            '',
            '1. Every analyzed review stores its normalized `primary_issue_code` and `issue_codes` in',
            '   `customer_issue_analyses`, together with `review_occurred_at` — the date the REVIEW happened',
            '   (`reviews.reviewed_at`, falling back to first-seen/created).',
            '2. Windows are computed over `review_occurred_at`, anchored on the corpus date shown in each file',
            '   (per review: that review\'s own date; corpus report: the stated as-of date).',
            '3. `last_30_days` = (anchor − 30d, anchor]; `previous_30_days` = (anchor − 60d, anchor − 30d];',
            '   `last_90_days` = (anchor − 90d, anchor].',
            '4. Trend = sign(last_30_days − previous_30_days).',
            '5. Only the current prompt version counts, so earlier shadow runs cannot double-count a review.',
            '6. The same corpus therefore produces identical numbers no matter which review was analyzed first,',
            '   which removes the Step 26A sequential-order artefact.',
        ])."\n");
    }

    /**
     * @param  array<string, mixed>  $playbook
     */
    private function writePlaybook(string $root, array $playbook): void
    {
        $provider = (string) config('services.greplio.ai_manager.provider');
        $model = (string) config("services.greplio.ai_manager.providers.{$provider}.model");
        $task = (array) config('services.greplio.ai_manager.tasks.customer_issue_intelligence', []);

        $this->write($root.'/playbook/active-playbook.json', $this->json([
            'version' => $playbook['version'],
            'refreshed_at' => $playbook['refreshed_at'],
            'is_baseline' => $playbook['is_baseline'],
            'research_provider' => $playbook['research_provider'],
            'source_digest' => $playbook['source_digest'],
            'notes' => $playbook['notes'],
            'guidance' => $playbook['guidance'],
        ]));

        $this->write($root.'/playbook/source-manifest.json', $this->json($playbook['stored_sources'] ?? []));

        $lines = ['# Playbook refresh results', '', 'Active version: '.$playbook['version'], '', '| Source | URL | HTTP | Fetched at | Digest |', '| --- | --- | --- | --- | --- |'];
        foreach (($playbook['stored_sources'] ?? []) as $source) {
            $lines[] = '| '.$this->text($source['title'] ?? null).' | '.$this->text($source['url'] ?? null).' | '
                .$this->text($source['http_status'] ?? null).' | '.$this->text($source['checked_at'] ?? null).' | '
                .substr($this->text($source['digest'] ?? null), 0, 16).' |';
        }

        if (($playbook['notes'] ?? null) !== null) {
            $lines[] = '';
            $lines[] = 'Recorded gaps: '.$playbook['notes'];
        }

        $this->write($root.'/playbook/refresh-results.md', implode("\n", $lines)."\n");

        $this->write($root.'/playbook/prompt-used.md', implode("\n", [
            '# Prompt used for the full-corpus run',
            '',
            '- Prompt version: `'.CustomerIssueIntelligenceEngine::PROMPT_VERSION.'`',
            '- Provider / model: `'.$provider.'` / `'.$model.'`',
            '- Output budget: '.($task['max_output_tokens'] ?? '—').' tokens · reasoning effort '.($task['reasoning_effort'] ?? '—'),
            '',
            'The runtime receives the review, the verified business context, the persisted issue history and the',
            'structured active playbook only. Raw research pages are never part of a production prompt; they are',
            'digested into the guidance stored with this package.',
            '',
            '## Role',
            '',
            '"You are Greplio\'s Customer Recovery Manager…" — practical, specific, concise; customer recovery',
            'and business improvement first; evidence only; no invented internal facts; not a lawyer; one best',
            'practical next step; Google policy/reportability only for a credible policy issue; never invent',
            'counts or trends; separate KNOWN FACT from CUSTOMER CLAIM; treat unsupplied internals as THINGS TO',
            'VERIFY and only then suggest the possible action.',
        ])."\n");
    }

    private function writeProductionCode(string $root): void
    {
        foreach (File::allFiles(app_path('Services/Greplio/CustomerIssues')) as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }

            $relative = str_replace(app_path().'/', '', $file->getPathname());
            $this->write($root.'/production-code/'.$relative, (string) File::get($file->getPathname()));
        }

        foreach (File::files(app_path('Console/Commands')) as $file) {
            if (! str_contains($file->getFilename(), 'CustomerIssue') && ! str_contains($file->getFilename(), 'CustomerRecovery')) {
                continue;
            }

            $this->write($root.'/production-code/Console/Commands/'.$file->getFilename(), (string) File::get($file->getPathname()));
        }

        $testFile = base_path('tests/Feature/CustomerIssueIntelligenceStep26ATest.php');
        if (File::exists($testFile)) {
            $this->write($root.'/production-code/tests/CustomerIssueIntelligenceStep26ATest.php', (string) File::get($testFile));
        }

        $lines = ['# Schema summary', '', 'Additive and isolated from production Risk Alerts.', '', '| Migration | Bytes |', '| --- | --- |'];

        foreach (File::files(database_path('migrations')) as $migration) {
            if (! str_contains($migration->getFilename(), 'customer_issue') && ! str_contains($migration->getFilename(), 'customer_recovery')) {
                continue;
            }

            $lines[] = '| '.$migration->getFilename().' | '.$migration->getSize().' |';
            $this->write($root.'/production-code/migrations/'.$migration->getFilename(), (string) File::get($migration->getPathname()));
        }

        $lines[] = '';
        $lines[] = 'Tables: `customer_issue_analyses` (shadow assessments, normalized issue metadata and';
        $lines[] = 'deterministic recurrence facts) and `customer_recovery_playbooks` (versioned playbook).';
        $lines[] = 'Neither table is read by any production Risk Alert, Reviews or Reports surface.';

        $this->write($root.'/production-code/schema-summary.md', implode("\n", $lines)."\n");
    }

    /**
     * @param  array<string, mixed>  $metrics
     */
    private function writeMetrics(string $root, array $metrics): void
    {
        $this->write($root.'/metrics/full-corpus-metrics.json', $this->json($metrics));
        $this->write($root.'/metrics/full-corpus-metrics.md', $this->metricsDoc($metrics));

        $this->write($root.'/metrics/latency-tokens-cost.md', implode("\n", [
            '# Latency, tokens and cost',
            '',
            '| Metric | Value |',
            '| --- | --- |',
            '| Analyses | '.$metrics['contract_valid'].' valid of '.$metrics['total_analyzed'].' |',
            '| Input tokens | '.$metrics['tokens']['input'].' |',
            '| Output tokens | '.$metrics['tokens']['output'].' |',
            '| Mean latency | '.$this->text($metrics['latency_ms']['mean']).' ms |',
            '| Min / max latency | '.$this->text($metrics['latency_ms']['min']).' / '.$this->text($metrics['latency_ms']['max']).' ms |',
            '',
            'No USD figure is reported: Greplio\'s AI router has no price table for the configured DeepSeek model,',
            'so the router records `estimated_cost_usd` as null. Token counts are the measured facts.',
        ])."\n");
    }

    /**
     * @param  array<string, mixed>  $metrics
     */
    private function metricsDoc(array $metrics): string
    {
        $lines = [
            '# Full-corpus metrics',
            '',
            '| Metric | Value |',
            '| --- | --- |',
            '| Reviews in tenant | '.$metrics['total_reviews'].' |',
            '| Reviews analyzed | '.$metrics['total_analyzed'].' |',
            '| Contract valid | '.$metrics['contract_valid'].' |',
            '| Contract invalid | '.$metrics['contract_invalid'].' |',
            '| Needs business action | '.$metrics['needs_business_action'].' |',
            '| No business action | '.$metrics['no_business_action'].' |',
            '| ACT_NOW | '.($metrics['priority'][CustomerIssuePriority::ACT_NOW] ?? 0).' |',
            '| NEEDS_ATTENTION | '.($metrics['priority'][CustomerIssuePriority::NEEDS_ATTENTION] ?? 0).' |',
            '| MONITOR | '.($metrics['priority'][CustomerIssuePriority::MONITOR] ?? 0).' |',
            '| Reply now | '.($metrics['reply_timing'][CustomerIssueReplyTiming::REPLY_NOW] ?? 0).' |',
            '| Check then reply | '.($metrics['reply_timing'][CustomerIssueReplyTiming::CHECK_THEN_REPLY] ?? 0).' |',
            '| Resolve privately first | '.($metrics['reply_timing'][CustomerIssueReplyTiming::RESOLVE_PRIVATELY_FIRST] ?? 0).' |',
            '| Sensitive | '.$metrics['sensitive_count'].' |',
            '| Policy review recommended | '.$metrics['policy_review_count'].' |',
            '| Current alert reviews de-escalated | '.$metrics['current_alert_reviews_deescalated'].' |',
            '| Non-alert reviews raised | '.$metrics['current_non_alert_reviews_raised'].' |',
            '| Rating-only reviews raised | '.$metrics['rating_only_raised'].' of '.$metrics['rating_only_reviews'].' |',
            '| 4-5★ reviews raised | '.$metrics['high_rating_raised'].' |',
            '| Reportability surfaced | '.$metrics['reportability_surfaced'].' |',
            '| Reportability disagreements | '.$metrics['reportability_disagreements'].' |',
            '',
            '## Issue distribution (primary issue)',
            '',
        ];

        foreach ($metrics['issue_distribution_primary'] as $code => $count) {
            $lines[] = '- '.$code.': '.$count;
        }

        $lines[] = '';
        $lines[] = '## Rating distribution';
        $lines[] = '';

        foreach ($metrics['rating_distribution'] as $rating => $count) {
            $lines[] = '- '.$rating.'★: '.$count;
        }

        return implode("\n", $lines)."\n";
    }

    private function writeChecksums(string $root): void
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
        $this->write($root.'/SHA256SUMS', implode("\n", $lines)."\n");
    }

    /**
     * @return array{result: string, files_scanned: int, findings: array<int, string>}
     */
    public function secretScan(string $root): array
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
            if (! in_array($file->getExtension(), ['md', 'json', 'csv', 'txt', 'php'], true)) {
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

    public function validateZip(string $zipPath): bool
    {
        $zip = new ZipArchive;

        if ($zip->open($zipPath) !== true) {
            return false;
        }

        $valid = $zip->numFiles > 0;
        $zip->close();

        return $valid;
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

    /**
     * @param  array<int, array<string, mixed>>  $rows
     */
    private function writeCsv(string $path, array $rows): void
    {
        if ($rows === []) {
            $this->write($path, '');

            return;
        }

        $handle = fopen('php://temp', 'r+');
        if ($handle === false) {
            throw new RuntimeException('Unable to build CSV.');
        }

        $flatRows = array_map(fn (array $row): array => $this->flatten($row), $rows);
        $headers = array_keys($flatRows[0]);

        fputcsv($handle, $headers);
        foreach ($flatRows as $flat) {
            fputcsv($handle, array_map(fn (string $header): mixed => $flat[$header] ?? null, $headers));
        }

        rewind($handle);
        $contents = stream_get_contents($handle);
        fclose($handle);

        $this->write($path, $contents === false ? '' : $contents);
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function flatten(array $row, string $prefix = ''): array
    {
        $flat = [];

        foreach ($row as $key => $value) {
            $name = $prefix === '' ? (string) $key : $prefix.'.'.$key;

            if (is_array($value)) {
                $flat += $this->flatten($value, $name);

                continue;
            }

            $flat[$name] = $value;
        }

        return $flat;
    }

    private function write(string $path, string $contents): void
    {
        File::ensureDirectoryExists(dirname($path), 0755, true);
        File::put($path, $contents);
    }

    private function json(mixed $value): string
    {
        return json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n";
    }
}
