<?php

namespace App\Console\Commands\Greplio;

use App\Services\Greplio\Forensics\ReviewReplyForensicDataService;
use App\Services\Greplio\Forensics\ReviewReplyVNextBenchmarkService;
use App\Services\Greplio\ReviewReplies\Intelligence\ReviewReplyContextBuilder;
use App\Services\Greplio\ReviewReplies\Intelligence\ReviewReplyContextTrustService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;

#[Signature('greplio:review-reply-vnext-smoke {--tenant= : Tenant id (required)} {--review-id=* : Force specific review ids} {--limit=4 : Maximum reviews to run} {--type=* : Force sample buckets (detailed_positive, mixed, negative, rating_only)} {--challenge : Run the Step 25B.3 challenge set (rating-only cluster, conflicting context, promise cases, third-party)} {--dry-run : Show the selected sample and context only; makes no AI call} {--no-write : Do not write the step artifact file}')]
#[Description('Step 25B — small controlled real-DeepSeek smoke test of the vNext review-reply engine (generator + quality director + optional final selector). Read-only for production data; no Google writes.')]
class GreplioReviewReplyVNextSmokeCommand extends Command
{
    private const ARTIFACT = 'app/greplio/review/review-reply-vnext-step25b-latest.txt';

    public function handle(
        ReviewReplyForensicDataService $data,
        ReviewReplyContextBuilder $contextBuilder,
        ReviewReplyVNextBenchmarkService $benchmark,
    ): int {
        $tenantId = (int) $this->option('tenant');

        if ($tenantId <= 0) {
            $this->error('--tenant is required.');

            return self::INVALID;
        }

        $reviews = $data->reviews($tenantId);

        if ($reviews === []) {
            $this->error("No reviews found for tenant {$tenantId}.");

            return self::FAILURE;
        }

        $settings = $data->aiReplySettings($tenantId);
        $profileContext = $data->profileContextByLocation($tenantId);
        $recentByLocation = $this->recentRepliesByLocation($reviews);
        $sample = $this->option('challenge')
            ? $this->challengeSample($data, $tenantId, $reviews, $profileContext)
            : $this->sample($reviews);

        $lines = [
            'GREPLIO STEP 25B — vNext REVIEW REPLY SMOKE TEST',
            'generated_utc: '.gmdate('Y-m-d\TH:i:s\Z'),
            'tenant_id: '.$tenantId,
            'provider: '.(string) config('services.greplio.ai_manager.provider'),
            'model: '.(string) config('services.greplio.ai_manager.providers.deepseek.model'),
            'protocol: '.(string) config('services.greplio.ai_manager.providers.deepseek.protocol'),
            'max_generations: '.$benchmark->maxGenerations(),
            'dry_run: '.($this->option('dry-run') ? 'yes' : 'no'),
            '',
        ];

        $this->line($lines[0]);
        $this->line('sample: '.implode(', ', array_map(
            fn (array $entry): string => (int) $entry['review']['review_id'].' ('.$entry['bucket'].')',
            $sample,
        )));

        $totalCalls = 0;
        $totalCost = 0.0;
        $totalLatency = 0.0;

        foreach ($sample as $entry) {
            $review = $entry['review'];
            $reviewId = (int) $review['review_id'];
            $context = $contextBuilder->build(
                $review,
                $settings,
                $this->recentRepliesFor($recentByLocation, (int) data_get($review, 'location.id'), $reviewId),
                $profileContext[(int) data_get($review, 'location.id')] ?? null,
            );

            if ($this->option('dry-run')) {
                $block = $this->dryRunBlock($entry['bucket'], $review, $context);
            } else {
                $record = $benchmark->benchmark($context);
                $totalCalls += (int) ($record['ai_calls'] ?? 0);
                $totalCost += (float) ($record['estimated_cost_usd'] ?? 0);
                $totalLatency += (float) ($record['latency_ms'] ?? 0);
                $block = $this->resultBlock($entry['bucket'], $review, $record);
            }

            $lines[] = $block;
            $this->line($block);
        }

        if (! $this->option('dry-run')) {
            $summary = [
                'SMOKE SUMMARY',
                'reviews_run: '.count($sample),
                'ai_calls: '.$totalCalls,
                'estimated_cost_usd: '.round($totalCost, 4),
                'total_latency_s: '.round($totalLatency / 1000, 1),
                'artifact: storage/'.self::ARTIFACT,
            ];
            $lines[] = implode("\n", $summary);
            $this->line(implode("\n", $summary));
        }

        if (! $this->option('no-write')) {
            File::ensureDirectoryExists(dirname(storage_path(self::ARTIFACT)), 0755, true);
            File::put(storage_path(self::ARTIFACT), implode("\n\n", $lines)."\n");
        }

        return self::SUCCESS;
    }

    /**
     * Small controlled sample: one review per requested bucket, rating-only
     * included, spread across locations when possible.
     *
     * @param  array<int, array<string, mixed>>  $reviews
     * @return array<int, array{bucket: string, review: array<string, mixed>}>
     */
    private function sample(array $reviews): array
    {
        $forcedIds = array_values(array_filter(array_map('intval', (array) $this->option('review-id'))));

        if ($forcedIds !== []) {
            $byId = [];

            foreach ($reviews as $review) {
                $byId[(int) $review['review_id']] = $review;
            }

            $sample = [];

            foreach ($forcedIds as $id) {
                if (isset($byId[$id])) {
                    $sample[] = ['bucket' => $this->bucket($byId[$id]), 'review' => $byId[$id]];
                }
            }

            return $sample;
        }

        $wanted = array_values(array_filter(array_map('strval', (array) $this->option('type'))));

        if ($wanted === []) {
            $wanted = ['detailed_positive', 'mixed', 'negative', 'rating_only'];
        }

        $limit = max(1, (int) $this->option('limit'));
        $sample = [];
        $usedLocations = [];

        foreach ($wanted as $bucket) {
            $picked = null;

            // Prefer a location that has not been used yet, but never skip a
            // requested bucket just because every candidate shares a location.
            foreach ($reviews as $review) {
                if ($this->bucket($review) !== $bucket) {
                    continue;
                }

                $locationId = (int) data_get($review, 'location.id');

                if (in_array($locationId, $usedLocations, true)) {
                    $picked ??= $review;

                    continue;
                }

                $picked = $review;

                break;
            }

            if ($picked !== null) {
                $sample[] = ['bucket' => $bucket, 'review' => $picked];
                $usedLocations[] = (int) data_get($picked, 'location.id');
            }
        }

        return array_slice($sample, 0, $limit);
    }

    /**
     * Step 25B.3 challenge set: the cases the independent review flagged as
     * risk areas — a rating-only cluster from one location, reviews from
     * locations whose stored context conflicts with the verified profile,
     * reviews whose current production reply makes an operational promise,
     * a third-party style review, plus one review per bucket.
     *
     * @param  array<int, array<string, mixed>>  $reviews
     * @param  array<int, array<string, mixed>>  $profileContext
     * @return array<int, array{bucket: string, review: array<string, mixed>}>
     */
    private function challengeSample(
        ReviewReplyForensicDataService $data,
        int $tenantId,
        array $reviews,
        array $profileContext,
    ): array {
        $sample = [];
        $used = [];

        $add = function (array $review, string $bucket) use (&$sample, &$used): void {
            $id = (int) $review['review_id'];

            if (isset($used[$id])) {
                return;
            }

            $used[$id] = true;
            $sample[] = ['bucket' => $bucket, 'review' => $review];
        };

        // 1) Ten rating-only reviews from the location with the most rating-only reviews.
        $ratingOnlyByLocation = [];

        foreach ($reviews as $review) {
            if (blank($review['review_text'] ?? null)) {
                $ratingOnlyByLocation[(int) data_get($review, 'location.id')][] = $review;
            }
        }

        arsort($ratingOnlyByLocation);
        $clusterLocation = array_key_first($ratingOnlyByLocation);

        foreach (array_slice($ratingOnlyByLocation[$clusterLocation] ?? [], 0, 10) as $review) {
            $add($review, 'rating_only_cluster');
        }

        // 2) Reviews whose stored context conflicts with the verified profile.
        $trust = app(ReviewReplyContextTrustService::class);

        foreach ($reviews as $review) {
            $locationId = (int) data_get($review, 'location.id');
            $evaluation = $trust->evaluate(
                [
                    'name' => data_get($review, 'location.name'),
                    'city' => data_get($review, 'location.city'),
                    'state' => data_get($review, 'location.state'),
                    'country' => data_get($review, 'location.country'),
                ],
                $profileContext[$locationId] ?? null,
            );

            if ($evaluation['level'] === ReviewReplyContextTrustService::LEVEL_CONFLICTING && count($sample) < 16) {
                $add($review, 'conflicting_context');
            }
        }

        // 3) Current production replies with an operational promise.
        $promisePattern = '/\b(I will|I\'ll|we will|we\'ll|we are going to|we\'re going to)\b[^.]{0,80}\b(discuss|review|share|investigate|look into|make sure|follow up|fix|address)\b/i';
        $promises = 0;

        foreach ($reviews as $review) {
            if ($promises >= 3) {
                break;
            }

            $current = (string) data_get($review, 'draft.draft_text', '');

            if ($current !== '' && preg_match($promisePattern, $current) === 1) {
                $add($review, 'operational_promise_case');
                $promises++;
            }
        }

        // 4) One review per required case type.
        foreach (['detailed_positive', 'mixed', 'negative'] as $bucket) {
            foreach ($reviews as $review) {
                if ($this->bucket($review) === $bucket && filled($review['review_text'] ?? null)) {
                    $add($review, $bucket);

                    break;
                }
            }
        }

        foreach ($reviews as $review) {
            if (strtolower((string) data_get($review, 'risk.risk_level')) === 'high') {
                $add($review, 'sensitive');

                break;
            }
        }

        $thirdPartyPattern = '/\b(my (friend|wife|husband|son|daughter|colleague|mother|father|partner)|our (group|party)|we (were|had)|the (guest|visitor|customer))\b/i';

        foreach ($reviews as $review) {
            if (preg_match($thirdPartyPattern, (string) ($review['review_text'] ?? '')) === 1) {
                $add($review, 'third_party');

                break;
            }
        }

        return $sample;
    }

    /**
     * @param  array<string, mixed>  $review
     */
    private function bucket(array $review): string
    {
        $text = trim((string) ($review['review_text'] ?? ''));
        $rating = (int) ($review['rating'] ?? 0);
        $sentiment = strtolower((string) (data_get($review, 'analysis.sentiment') ?? ''));

        if ($text === '') {
            return 'rating_only';
        }

        if ($rating <= 2 || $sentiment === 'negative') {
            return 'negative';
        }

        if ($rating === 3 || $sentiment === 'mixed' || $sentiment === 'neutral') {
            return 'mixed';
        }

        return strlen($text) >= 80 ? 'detailed_positive' : 'short_positive';
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function dryRunBlock(string $bucket, array $review, array $context): string
    {
        return implode("\n", [
            '### Review '.$review['review_id'].' — '.$bucket.' — '.data_get($review, 'location.name').' — '.($review['rating'] ?? '?').'/5',
            'ORIGINAL REVIEW: '.(string) ($review['review_text'] ?: '(rating only)'),
            'CURRENT GREPLIO REPLY: '.(string) (data_get($review, 'draft.draft_text') ?: '(none)'),
            'BUSINESS CATEGORY: '.(data_get($context, 'business.primary_category') ?? 'unknown')
                .' '.json_encode(data_get($context, 'business.additional_categories', []), JSON_UNESCAPED_UNICODE),
            'RECENT REPLIES PROVIDED: '.count((array) (data_get($context, 'recent_replies_to_avoid_repeating') ?? [])),
            'RISK LEVEL: '.(data_get($context, 'sensitivity.risk_level') ?? 'none'),
            '[dry run: no AI call was made]',
        ]);
    }

    /**
     * @param  array<string, mixed>  $review
     * @param  array<string, mixed>  $record
     */
    private function resultBlock(string $bucket, array $review, array $record): string
    {
        $decisions = [];

        foreach ((array) ($record['judge_decisions'] ?? []) as $decision) {
            $decisions[] = 'candidate '.$decision['candidate_id'].' → '.($decision['decision'] ?? 'n/a')
                .($decision['problems'] ? ' ('.implode(' | ', array_map('strval', $decision['problems'])).')' : '');
        }

        return implode("\n", [
            '### Review '.$review['review_id'].' — '.$bucket.' — '.data_get($review, 'location.name').' — '.($review['rating'] ?? '?').'/5',
            'ORIGINAL REVIEW: '.(string) ($review['review_text'] ?: '(rating only)'),
            'CURRENT GREPLIO REPLY: '.(string) (data_get($review, 'draft.draft_text') ?: '(none)'),
            'VNEXT FINAL REPLY: '.(string) ($record['final_reply'] ?? '(none)'),
            'GENERATION ATTEMPTS: '.(int) ($record['generation_attempts'] ?? 0).' of '.(int) ($record['max_generation_attempts'] ?? 0),
            'READY_ON_ATTEMPT: '.(($record['ready_on_attempt'] ?? null) === null ? 'none' : $record['ready_on_attempt'])
                .' | FINAL_SELECTOR: '.(($record['final_selector_required'] ?? false) ? 'yes' : 'no')
                .' | SELECTED CANDIDATE: '.($record['selected_candidate_number'] ?? 'n/a'),
            'RELATIONSHIP GOAL: '.(string) (data_get($record, 'vnext.relationship_goal') ?? 'n/a'),
            'CTA: '.(string) (data_get($record, 'vnext.cta_strategy') ?? 'n/a')
                .' (present: '.(data_get($record, 'vnext.cta_present') ? 'yes' : 'no').')'
                .' — '.(string) (data_get($record, 'vnext.cta_reason') ?? ''),
            'SENSITIVE: '.(data_get($record, 'vnext.sensitive') ? 'yes' : 'no'),
            'IMPORTANT DETAILS USED: '.json_encode(data_get($record, 'vnext.review_highlights', []), JSON_UNESCAPED_UNICODE),
            'BUSINESS FACTS USED: '.json_encode(data_get($record, 'vnext.business_facts_used', []), JSON_UNESCAPED_UNICODE),
            'LOCAL RELEVANCE USED: '.json_encode(data_get($record, 'vnext.local_relevance_used', []), JSON_UNESCAPED_UNICODE),
            'JUDGE DECISIONS: '.($decisions === [] ? 'n/a' : implode(' ; ', $decisions)),
            'POLICY FLAGS: '.(($record['policy_flags'] ?? []) === [] ? 'none' : implode(', ', (array) $record['policy_flags'])),
            'AI CALLS: '.(int) ($record['ai_calls'] ?? 0)
                .' | LATENCY: '.round(((float) ($record['latency_ms'] ?? 0)) / 1000, 1).'s'
                .' | COST: $'.round((float) ($record['estimated_cost_usd'] ?? 0), 4),
        ]);
    }

    /**
     * @param  array<int, array<int, array{review_id: int, text: string}>>  $recentByLocation
     * @return array<int, string>
     */
    private function recentRepliesFor(array $recentByLocation, int $locationId, int $reviewId): array
    {
        return array_values(array_map(
            fn (array $entry): string => $entry['text'],
            array_filter(
                $recentByLocation[$locationId] ?? [],
                fn (array $entry): bool => (int) $entry['review_id'] !== $reviewId,
            ),
        ));
    }

    /**
     * @param  array<int, array<string, mixed>>  $reviews
     * @return array<int, array<int, array{review_id: int, text: string}>>
     */
    private function recentRepliesByLocation(array $reviews): array
    {
        $byLocation = [];

        foreach ($reviews as $review) {
            $text = trim((string) data_get($review, 'draft.draft_text', ''));

            if ($text === '') {
                continue;
            }

            $byLocation[(int) data_get($review, 'location.id')][] = [
                'review_id' => (int) $review['review_id'],
                'text' => $text,
            ];
        }

        return $byLocation;
    }
}
