<?php

namespace App\Console\Commands\Greplio;

use App\Services\Greplio\Forensics\ReviewReplyForensicArchiveMetadata;
use App\Services\Greplio\Forensics\ReviewReplyForensicDataService;
use App\Services\Greplio\Forensics\ReviewReplyVNextBenchmarkService;
use App\Services\Greplio\ReviewReplies\Intelligence\ReviewReplyContextBuilder;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;

#[Signature('greplio:review-reply-forensic-benchmark {--tenant= : Tenant id (required)} {--stage=benchmark : benchmark or blind} {--shard=0 : Shard index, zero based} {--shards=1 : Total shards} {--limit= : Maximum reviews in this shard} {--offset=0 : Skip the first N eligible reviews before sharding} {--rebuild : Ignore previously written shard output}')]
#[Description('Step 25A.2 vNext DeepSeek benchmark for one tenant. Real AI calls through GreplioAiRouter (task review_reply), shardable, resumable, read-only for production data.')]
class GreplioReviewReplyForensicBenchmarkCommand extends Command
{
    public function handle(
        ReviewReplyForensicDataService $data,
        ReviewReplyContextBuilder $contextBuilder,
        ReviewReplyVNextBenchmarkService $benchmark,
        ReviewReplyForensicArchiveMetadata $archiveMetadata,
    ): int {
        $tenantId = (int) $this->option('tenant');

        if ($tenantId <= 0) {
            $this->error('--tenant is required.');

            return self::INVALID;
        }

        $stage = (string) $this->option('stage');

        if (! in_array($stage, ['benchmark', 'blind'], true)) {
            $this->error('--stage must be benchmark or blind.');

            return self::INVALID;
        }

        $reviews = $data->reviews($tenantId);
        $settings = $data->aiReplySettings($tenantId);
        $profileContext = $data->profileContextByLocation($tenantId);

        // Step 25A.2 eligibility: every review of the tenant is eligible,
        // including rating-only reviews. No review is excluded from the
        // benchmark; the exclusions record stays in the forensic archive.
        $eligible = array_values($reviews);

        $offset = max(0, (int) $this->option('offset'));

        if ($offset > 0) {
            $eligible = array_slice($eligible, $offset);
        }

        $shards = max(1, (int) $this->option('shards'));
        $shard = max(0, min($shards - 1, (int) $this->option('shard')));
        $perShard = (int) ceil(count($eligible) / $shards);
        $slice = array_slice($eligible, $shard * $perShard, $perShard);

        $limit = $this->option('limit');

        if (filled($limit)) {
            $slice = array_slice($slice, 0, max(1, (int) $limit));
        }

        $directory = storage_path('app/greplio/review/private/forensic-step25a2');
        File::ensureDirectoryExists($directory, 0755, true);

        // Step 25C — record which code produced these shards, so a forensic
        // package built later can state BENCHMARK_CODE_HEAD separately from
        // ARCHIVE_GENERATED_AT_HEAD instead of reporting one ambiguous HEAD.
        File::put(
            "{$directory}/".ReviewReplyForensicArchiveMetadata::BENCHMARK_CODE_STATE_FILE,
            json_encode($archiveMetadata->benchmarkCodeStatePayload(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n",
        );

        $path = $stage === 'benchmark'
            ? "{$directory}/benchmark-shard-{$shard}of{$shards}.jsonl"
            : "{$directory}/blind-shard-{$shard}of{$shards}.jsonl";

        if ($this->option('rebuild') && File::exists($path)) {
            File::delete($path);
        }

        $done = $this->completedReviewIds($path);
        $recentByLocation = $this->recentRepliesByLocation($reviews);
        $handle = fopen($path, 'a');

        if ($handle === false) {
            $this->error("Unable to open {$path} for writing.");

            return self::FAILURE;
        }

        $processed = 0;
        $skipped = 0;
        $failed = 0;
        $calls = 0;
        $cost = 0.0;
        $latency = 0.0;

        foreach ($slice as $review) {
            $reviewId = (int) $review['review_id'];

            if (isset($done[$reviewId])) {
                $skipped++;

                continue;
            }

            $recentReplies = array_values(array_map(
                fn (array $entry): string => $entry['text'],
                array_filter(
                    $recentByLocation[(int) data_get($review, 'location.id')] ?? [],
                    fn (array $entry): bool => (int) $entry['review_id'] !== $reviewId,
                ),
            ));

            $context = $contextBuilder->build(
                $review,
                $settings,
                $recentReplies,
                $profileContext[(int) data_get($review, 'location.id')] ?? null,
            );

            if ($stage === 'benchmark') {
                $record = $benchmark->benchmark($context);
            } else {
                $record = $this->blindRecord($benchmark, $context, $review);

                if ($record === null) {
                    $skipped++;

                    continue;
                }
            }

            fwrite($handle, json_encode($record, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n");
            fflush($handle);

            $processed++;
            $calls += (int) ($record['ai_calls'] ?? 0);
            $cost += (float) ($record['estimated_cost_usd'] ?? 0);
            $latency += (float) ($record['latency_ms'] ?? 0);

            if (($record['error'] ?? null) !== null || ($record['outcome'] ?? null) === 'GENERATION_FAILED') {
                $failed++;
            }

            $this->line(sprintf(
                '[shard %d/%d %s] review %d outcome=%s ready_on=%s selector=%s selected=%s attempts=%d calls=%d',
                $shard,
                $shards,
                $stage,
                $reviewId,
                (string) ($record['outcome'] ?? 'n/a'),
                (string) ($record['ready_on_attempt'] ?? 'n/a'),
                ($record['final_selector_required'] ?? false) ? 'yes' : 'no',
                (string) ($record['selected_candidate_number'] ?? 'n/a'),
                (int) ($record['generation_attempts'] ?? 0),
                (int) ($record['ai_calls'] ?? 0),
            ));
        }

        fclose($handle);

        $this->info(sprintf(
            '%s done: processed=%d skipped=%d failed=%d ai_calls=%d est_cost_usd=%.4f total_latency_s=%.1f output=%s',
            $stage,
            $processed,
            $skipped,
            $failed,
            $calls,
            $cost,
            $latency / 1000,
            $path,
        ));

        return self::SUCCESS;
    }

    /**
     * @param  array<string, mixed>  $context
     * @param  array<string, mixed>  $review
     * @return array<string, mixed>|null
     */
    private function blindRecord(ReviewReplyVNextBenchmarkService $benchmark, array $context, array $review): ?array
    {
        $currentReply = trim((string) data_get($review, 'draft.draft_text', ''));
        $vnextReply = trim((string) $this->lookupVNextReply((int) $review['review_id']));

        if ($currentReply === '' || $vnextReply === '') {
            return null;
        }

        // Deterministic randomization: the side of the current reply alternates
        // with the review id so the judge cannot infer provenance from position.
        $currentIsA = ((int) $review['review_id'] % 2) === 0;
        $replyA = $currentIsA ? $currentReply : $vnextReply;
        $replyB = $currentIsA ? $vnextReply : $currentReply;

        $calls = [];
        $started = microtime(true);
        $blind = $benchmark->blindCompare($context, $replyA, $replyB, $calls);
        $latency = microtime(true) - $started;

        $winner = strtoupper((string) ($blind['parsed']['winner'] ?? 'TIE'));

        $outcome = match ($winner) {
            'A' => $currentIsA ? 'CURRENT_BETTER' : 'VNEXT_BETTER',
            'B' => $currentIsA ? 'VNEXT_BETTER' : 'CURRENT_BETTER',
            default => 'TIE',
        };

        return [
            'review_id' => (int) $review['review_id'],
            'location_id' => data_get($review, 'location.id'),
            'current_side' => $currentIsA ? 'A' : 'B',
            'winner_side' => $winner,
            'outcome' => $outcome,
            'reasoning' => $blind['parsed']['reasoning'] ?? null,
            'dimension_notes' => $blind['parsed']['dimension_notes'] ?? null,
            'error' => $blind['error'] ?? null,
            'calls' => $calls,
            'ai_calls' => count($calls),
            'latency_ms' => round($latency * 1000, 1),
            'estimated_cost_usd' => round(array_sum(array_map(
                fn (array $call): float => (((int) ($call['input_tokens'] ?? 0)) / 1_000_000 * ReviewReplyVNextBenchmarkService::DEFAULT_INPUT_PRICE_PER_MILLION)
                    + (((int) ($call['output_tokens'] ?? 0)) / 1_000_000 * ReviewReplyVNextBenchmarkService::DEFAULT_OUTPUT_PRICE_PER_MILLION),
                $calls,
            )), 6),
        ];
    }

    private function lookupVNextReply(int $reviewId): ?string
    {
        if ($this->vnextReplies === null) {
            $this->vnextReplies = [];
            $directory = storage_path('app/greplio/review/private/forensic-step25a2');

            foreach (File::glob("{$directory}/benchmark-shard-*.jsonl") as $file) {
                foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
                    $row = json_decode($line, true);

                    if (is_array($row) && isset($row['review_id'], $row['vnext']['reply'])) {
                        $this->vnextReplies[(int) $row['review_id']] = (string) $row['vnext']['reply'];
                    }
                }
            }
        }

        return $this->vnextReplies[$reviewId] ?? null;
    }

    /** @var array<int, string>|null */
    private ?array $vnextReplies = null;

    /**
     * @return array<int, true>
     */
    private function completedReviewIds(string $path): array
    {
        if (! File::exists($path)) {
            return [];
        }

        $ids = [];

        foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            $row = json_decode($line, true);

            if (is_array($row) && isset($row['review_id'])) {
                // Failed records do not count as completed: the run is
                // resumable and failed reviews are retried on the next pass.
                if (($row['error'] ?? null) !== null
                    || ($row['retryable'] ?? false) === true
                    || ! in_array($row['outcome'] ?? null, [ReviewReplyVNextBenchmarkService::OUTCOME_READY, ReviewReplyVNextBenchmarkService::OUTCOME_FINAL_SELECTOR], true)
                ) {
                    continue;
                }

                $ids[(int) $row['review_id']] = true;
            }
        }

        return $ids;
    }

    /**
     * @param  array<int, array<string, mixed>>  $reviews
     * @return array<int, array<int, array{review_id: int, text: string}>>
     */
    private function recentRepliesByLocation(array $reviews): array
    {
        $byLocation = [];

        foreach ($reviews as $review) {
            $draftText = trim((string) data_get($review, 'draft.draft_text', ''));

            if ($draftText === '') {
                continue;
            }

            $byLocation[(int) data_get($review, 'location.id')][] = [
                'review_id' => (int) $review['review_id'],
                'text' => $draftText,
            ];
        }

        return $byLocation;
    }
}
