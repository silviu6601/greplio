<?php

namespace App\Console\Commands;

use App\Models\ReviewReplyDraft;
use App\Services\Greplio\ReviewReplyDraftService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

#[Signature('greplio:audit-review-reply-quality {--tenant=} {--limit=} {--json}')]
#[Description('Audit AI review reply draft quality without modifying any data.')]
class GreplioAuditReviewReplyQualityCommand extends Command
{
    public function handle(ReviewReplyDraftService $reviewReplyDraftService): int
    {
        if (! filled($this->option('tenant'))) {
            $this->error('The --tenant option is required.');

            return self::INVALID;
        }

        $limit = filled($this->option('limit')) ? max(1, (int) $this->option('limit')) : null;
        $query = ReviewReplyDraft::query()
            ->with(['review.location', 'analysisResult'])
            ->where('tenant_id', (int) $this->option('tenant'))
            ->orderByDesc('id');

        if ($limit !== null) {
            $query->limit($limit);
        }

        $drafts = $query->get();
        $reasonCounts = [];
        $rows = [];
        $passed = 0;
        $failed = 0;
        $scoreTotal = 0;
        $sourceCounts = [
            'ai' => 0,
            'fallback' => 0,
            'manual' => 0,
            'unknown' => 0,
        ];
        $sourceLabelCounts = [
            'A' => 0,
            'F' => 0,
            'M' => 0,
            'U' => 0,
        ];
        $fallbackReasonCounts = [];
        $providerErrorCounts = [];
        $providerAttemptedFalse = 0;
        $providerSucceededFalse = 0;

        foreach ($drafts as $draft) {
            $source = $draft->resolvedGenerationSource();
            $sourceCounts[$source] = ($sourceCounts[$source] ?? 0) + 1;
            $sourceLabelCounts[$draft->generation_source_label] = ($sourceLabelCounts[$draft->generation_source_label] ?? 0) + 1;

            if (filled(data_get($draft->metadata, 'fallback_reason'))) {
                $reason = (string) data_get($draft->metadata, 'fallback_reason');
                $fallbackReasonCounts[$reason] = ($fallbackReasonCounts[$reason] ?? 0) + 1;
            }

            if (filled(data_get($draft->metadata, 'provider_error_type'))) {
                $reason = (string) data_get($draft->metadata, 'provider_error_type');
                $providerErrorCounts[$reason] = ($providerErrorCounts[$reason] ?? 0) + 1;
            }

            $providerAttemptedFalse += (bool) data_get($draft->metadata, 'provider_attempted', false) ? 0 : 1;
            $providerSucceededFalse += (bool) data_get($draft->metadata, 'provider_succeeded', false) ? 0 : 1;
            $evaluation = $reviewReplyDraftService->qualityEvaluationForDraft($draft);

            if ($evaluation === null) {
                continue;
            }

            $scoreTotal += $evaluation->score;

            $issueLabels = $this->issueLabels($draft, $evaluation->reasons);

            if ($issueLabels === [] && $evaluation->passed) {
                $passed++;
            } else {
                $failed++;

                foreach ($issueLabels === [] ? $evaluation->reasons : $issueLabels as $reason) {
                    $reasonCounts[$reason] = ($reasonCounts[$reason] ?? 0) + 1;
                }

                $rows[] = [
                    'review_id' => $draft->review_id,
                    'rating' => $draft->review?->rating,
                    'review_preview' => Str::limit((string) ($draft->review?->review_text ?: $draft->review?->original_review_text ?: '[rating only]'), 160),
                    'suggested_reply_preview' => Str::limit((string) $draft->draft_text, 180),
                    'issue_labels' => $issueLabels === [] ? $evaluation->reasons : $issueLabels,
                    'recommended_regeneration_command' => sprintf('php artisan greplio:regenerate-review-replies --tenant=%d --all-eligible --location=%d', $draft->tenant_id, $draft->location_id),
                ];
            }
        }

        arsort($reasonCounts);

        $report = [
            'total_checked' => $passed + $failed,
            'passed' => $passed,
            'failed' => $failed,
            'average_score' => ($passed + $failed) > 0 ? (int) round($scoreTotal / ($passed + $failed)) : 0,
            'generation_source_counts' => $sourceCounts,
            'generation_source_label_counts' => $sourceLabelCounts,
            'fallback_reason_counts' => $fallbackReasonCounts,
            'provider_error_counts' => $providerErrorCounts,
            'provider_attempted_false_count' => $providerAttemptedFalse,
            'provider_succeeded_false_count' => $providerSucceededFalse,
            'common_reasons' => $reasonCounts,
            'issues' => $rows,
        ];

        if ((bool) $this->option('json')) {
            $this->line(json_encode($report, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));

            return self::SUCCESS;
        }

        $this->info('Total checked: '.$report['total_checked']);
        $this->info('Passed: '.$report['passed']);
        $this->info('Failed: '.$report['failed']);
        $this->info('Average score: '.$report['average_score']);
        $this->line('Generation source counts: '.json_encode($sourceCounts, JSON_THROW_ON_ERROR));
        $this->line('Generation source label counts: '.json_encode($sourceLabelCounts, JSON_THROW_ON_ERROR));
        $this->line('Fallback reasons: '.($fallbackReasonCounts === [] ? 'none' : json_encode($fallbackReasonCounts, JSON_THROW_ON_ERROR)));
        $this->line('Provider errors: '.($providerErrorCounts === [] ? 'none' : json_encode($providerErrorCounts, JSON_THROW_ON_ERROR)));
        $this->line('provider_attempted_false_count: '.$providerAttemptedFalse);
        $this->line('provider_succeeded_false_count: '.$providerSucceededFalse);
        $this->line('Common reasons: '.($reasonCounts === [] ? 'none' : json_encode($reasonCounts, JSON_THROW_ON_ERROR)));

        foreach (array_slice($rows, 0, 20) as $row) {
            $this->line(sprintf(
                'review_id=%d | rating=%s | review="%s" | suggested_reply="%s" | issue_labels=%s | recommended="%s"',
                $row['review_id'],
                $row['rating'] ?? 'n/a',
                $row['review_preview'],
                $row['suggested_reply_preview'],
                implode(',', $row['issue_labels']),
                $row['recommended_regeneration_command'],
            ));
        }

        return self::SUCCESS;
    }

    /**
     * @param  array<int, string>  $evaluationReasons
     * @return array<int, string>
     */
    private function issueLabels(ReviewReplyDraft $draft, array $evaluationReasons): array
    {
        $reviewText = Str::lower((string) ($draft->review?->review_text ?: $draft->review?->original_review_text ?: ''));
        $reply = Str::lower((string) $draft->draft_text);
        $labels = $evaluationReasons;
        $source = $draft->resolvedGenerationSource();
        $prefix = $source === 'fallback' ? 'fallback_' : '';

        foreach ([
            'wait time' => $prefix.'invented_wait_time',
            'wait' => $prefix.'invented_wait_time',
            'price' => $prefix.'invented_price',
            'prices' => $prefix.'invented_price',
            'service' => $prefix.'invented_service',
        ] as $term => $label) {
            if (str_contains($reply, $term) && ! str_contains($reviewText, $term)) {
                $labels[] = $label;
            }
        }

        foreach (['wait_time', 'service_issue', 'price_value', 'food_quality'] as $internalLabel) {
            if (str_contains($reply, $internalLabel)) {
                $labels[] = $source === 'fallback' ? 'fallback_internal_topic_label' : 'internal_topic_label';
            }
        }

        if ($source === 'fallback' && str_contains($reply, 'already responded')) {
            $labels[] = 'fallback_claims_team_already_responded';
        }

        if ($source === 'fallback' && preg_match('/\b(service|wait time|price)\b/i', (string) $draft->draft_text) === 1 && preg_match('/[ăâîșț]/iu', (string) $draft->draft_text) === 1) {
            $labels[] = 'fallback_mixed_language';
        }

        if (str_contains($reply, 'service stood out')) {
            $labels[] = 'service_stood_out_without_service';
        }

        if (str_contains($reply, 'the general')) {
            $labels[] = 'the_general';
        }

        if (str_contains($reply, 'ber ria veche')) {
            $labels[] = 'broken_diacritics';
        }

        if ($draft->review !== null && ! filled($reviewText) && preg_match('/\b(service|wait|price|food|drink|atmosphere)\b/i', (string) $draft->draft_text) === 1) {
            $labels[] = 'rating_only_with_specific_detail';
        }

        if ((int) ($draft->review?->rating ?? 0) >= 4 && preg_match('/\b(sorry|apologize|ne pare rău)\b/i', (string) $draft->draft_text) === 1) {
            $labels[] = 'positive_review_with_apology';
        }

        if ($draft->review?->location?->city !== null && str_contains($reply, Str::lower($draft->review->location->city)) && ! str_contains($reviewText, Str::lower($draft->review->location->city))) {
            $labels[] = 'forced_city';
        }

        if ($draft->review?->location?->name !== null && substr_count($reply, Str::lower($draft->review->location->name)) > 1) {
            $labels[] = 'forced_business_name';
        }

        return array_values(array_unique($labels));
    }
}
