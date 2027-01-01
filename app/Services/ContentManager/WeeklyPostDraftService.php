<?php

namespace App\Services\ContentManager;

use App\Models\BusinessContentGeneration;
use App\Models\Location;
use App\Services\AiBrain\AiBrainException;
use App\Services\BusinessTwin\BusinessTwinSchedule;
use App\Services\ProfileOptimization\SimulatedExecutionGuard;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Thin orchestration around the existing content and Business Twin services.
 * The unique location/week row is the durable idempotency boundary.
 */
class WeeklyPostDraftService
{
    public const MAX_ATTEMPTS = 3;

    public const STALE_PENDING_MINUTES = 20;

    public function __construct(
        private readonly BusinessTwinSchedule $schedule,
        private readonly ContentTopicSelector $topics,
        private readonly ContentManagerService $content,
        private readonly SimulatedExecutionGuard $deployment,
    ) {}

    public function period(Location $location, ?Carbon $at = null): array
    {
        $timezone = $this->schedule->timezone($location);
        $local = ($at ?? now())->copy()->setTimezone($timezone);
        $start = $local->copy()->startOfWeek(Carbon::MONDAY)->startOfDay();
        $end = $start->copy()->endOfWeek(Carbon::SUNDAY)->endOfDay();

        return [
            'period_key' => $start->format('o-\WW'),
            'week_start_date' => $start->toDateString(),
            'week_end_date' => $end->toDateString(),
            'timezone' => $timezone,
            'local' => $local,
        ];
    }

    public function due(Location $location, ?Carbon $at = null, bool $qa = false): bool
    {
        if (! $this->eligible($location, $qa)) {
            return false;
        }

        $period = $this->period($location, $at);
        $run = $location->businessContentGenerations()->where('period_key', $period['period_key'])->first();

        if ($run instanceof BusinessContentGeneration) {
            if ($run->status === 'completed') {
                return false;
            }
            if ($run->attempts >= self::MAX_ATTEMPTS) {
                return false;
            }
            if ($run->status === 'pending'
                && $run->started_at !== null
                && $run->started_at->isAfter(now()->subMinutes(self::STALE_PENDING_MINUTES))) {
                return false;
            }
            if ($run->status === 'failed' && $run->failed_at !== null) {
                $wait = [1 => 5, 2 => 30, 3 => 120][$run->attempts] ?? 120;
                if ($run->failed_at->isAfter(now()->subMinutes($wait))) {
                    return false;
                }
            }
        } else {
            $hasPreparedDraft = $location->businessContentItems()
                ->whereIn('content_type', ['gbp_post', 'educational_post'])
                ->whereIn('status', ['draft', 'ready_for_review', 'awaiting_approval', 'approved', 'scheduled', 'submitted', 'published', 'verified'])
                ->exists();
            if ($hasPreparedDraft
                && $period['local']->isMonday()
                && $period['local']->lt($period['local']->copy()->setTime(8, 0))) {
                return false;
            }
        }

        return $this->topics->select($location) !== null;
    }

    /**
     * @return array{period_key: string, status: string, content_item_id: ?int}
     */
    public function run(Location $location, string $periodKey, ?Carbon $at = null, bool $qa = false): array
    {
        if (! $this->eligible($location, $qa)) {
            throw new \RuntimeException('This business is not eligible for weekly post generation.');
        }

        $period = $this->period($location, $at);
        if (! hash_equals($period['period_key'], $periodKey)) {
            throw new \RuntimeException('The requested generation no longer belongs to the current location week.');
        }

        return Cache::lock('weekly-post-draft:location:'.$location->getKey(), 300)
            ->block(60, fn (): array => $this->runSerialized($location, $period, $qa));
    }

    /** @param array<string, mixed> $period */
    private function runSerialized(Location $location, array $period, bool $qa): array
    {
        $periodKey = $period['period_key'];
        $run = $this->claim($location, $period);
        if ($run === null) {
            return $this->outcome($location, $periodKey);
        }

        $topic = $this->topics->select($location);
        if ($topic === null) {
            return $this->fail($run, 'no_confirmed_topic', 'No confirmed service has enough reliable information for a post.');
        }

        $intended = $period['local']->copy()->next(Carbon::MONDAY)->setTime(9, 0);
        $topic = [
            ...$topic,
            'generation_period' => $period['period_key'],
            'generation_attempt' => $run->attempts,
            'intended_publish_date' => $intended->toDateString(),
            'intended_publish_at' => $intended->toIso8601String(),
        ];
        $run->forceFill([
            'topic_snapshot' => $topic,
            'evidence_snapshot' => [
                'business_context_fingerprint' => $this->content->businessContext($location)['context_fingerprint'] ?? null,
                'topic_evidence' => $topic['evidence'] ?? [],
                'scheduler' => 'weekly_post_drafts',
                'attempt' => $run->attempts,
            ],
        ])->save();

        try {
            $item = $this->content->generateAutomaticDraft($location, $topic);
            $run->forceFill([
                'status' => 'completed',
                'business_content_item_id' => $item->getKey(),
                'completed_at' => now(),
                'failed_at' => null,
                'failure_code' => null,
                'failure_message' => null,
            ])->save();
            if ($qa && $location->businessContentGenerations()->where('status', 'completed')->count() >= 2) {
                $location->businessAiState?->forceFill(['status' => 'paused'])->save();
            }

            return $this->outcome($location, $periodKey);
        } catch (Throwable $exception) {
            $category = $exception instanceof AiBrainException ? $exception->category : 'generation_failed';

            return $this->fail($run, $category, $exception->getMessage());
        }
    }

    private function eligible(Location $location, bool $qa): bool
    {
        if (! $qa) {
            return $this->schedule->eligible($location);
        }
        if (! $this->deployment->isDevelopmentDeployment()) {
            return false;
        }

        return ! $location->businessAiState?->isPaused();
    }

    /** @param array<string, mixed> $period */
    private function claim(Location $location, array $period): ?BusinessContentGeneration
    {
        $now = now();
        $inserted = DB::table('business_content_generations')->insertOrIgnore([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => $location->tenant_id,
            'location_id' => $location->getKey(),
            'period_key' => $period['period_key'],
            'week_start_date' => $period['week_start_date'],
            'week_end_date' => $period['week_end_date'],
            'timezone' => $period['timezone'],
            'status' => 'pending',
            'attempts' => 1,
            'started_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        if ($inserted === 1) {
            return $location->businessContentGenerations()->where('period_key', $period['period_key'])->first();
        }

        $run = $location->businessContentGenerations()->where('period_key', $period['period_key'])->firstOrFail();
        if ($run->status === 'completed' || $run->attempts >= self::MAX_ATTEMPTS) {
            return null;
        }
        if ($run->status === 'pending'
            && $run->started_at !== null
            && $run->started_at->isAfter($now->copy()->subMinutes(self::STALE_PENDING_MINUTES))) {
            return null;
        }

        $claimed = DB::table('business_content_generations')
            ->where('id', $run->getKey())
            ->where('status', $run->status)
            ->where('attempts', $run->attempts)
            ->update([
                'status' => 'pending',
                'attempts' => $run->attempts + 1,
                'started_at' => $now,
                'failed_at' => null,
                'failure_code' => null,
                'failure_message' => null,
                'updated_at' => $now,
            ]);

        return $claimed === 1 ? $run->fresh() : null;
    }

    private function fail(BusinessContentGeneration $run, string $code, string $message): array
    {
        $safe = preg_replace('/\b(?:api[_ -]?key|token|authorization)\b.{0,100}/iu', '[redacted]', $message) ?? 'Generation failed.';
        $run->forceFill([
            'status' => 'failed',
            'failed_at' => now(),
            'failure_code' => Str::limit($code, 80, ''),
            'failure_message' => Str::limit($safe, 500),
        ])->save();

        return $this->outcome($run->location, $run->period_key);
    }

    private function outcome(Location $location, string $periodKey): array
    {
        $run = $location->businessContentGenerations()->where('period_key', $periodKey)->first();

        return [
            'period_key' => $periodKey,
            'status' => $run?->status ?? 'not_started',
            'content_item_id' => $run?->business_content_item_id,
        ];
    }
}
