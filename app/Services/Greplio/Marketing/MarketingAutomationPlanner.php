<?php

namespace App\Services\Greplio\Marketing;

use App\Constants\MarketingApprovalMode;
use App\Constants\MarketingPostStatus;
use App\Jobs\Greplio\GenerateMarketingBlogPostJob;
use App\Jobs\Greplio\GenerateMarketingSocialPostJob;
use App\Models\BlogPost;
use App\Models\MarketingPost;
use App\Models\MarketingSetting;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * The single small planner behind Greplio marketing automation.
 *
 * It is idempotent (per-slot cache locks), queue-driven (it only dispatches
 * jobs) and never calls an AI provider inside the scheduler process.
 */
class MarketingAutomationPlanner
{
    /**
     * @return array{social: array<string, mixed>, blog: array<string, mixed>}
     */
    public function plan(?Carbon $now = null): array
    {
        $settings = MarketingSetting::current();
        $now = ($now ?? Carbon::now())->clone()->utc();

        return [
            'social' => $this->planSocial($settings, $now),
            'blog' => $this->planBlog($settings, $now),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function planSocial(MarketingSetting $settings, Carbon $now): array
    {
        $due = $this->socialDueAt($settings, $now);
        $settings->forceFill(['next_social_due_at' => $due])->save();

        if (! $this->automationAllowed($settings) || ! $settings->social_automation_enabled) {
            return ['status' => 'disabled', 'due_at' => $due->toIso8601String(), 'dispatched' => false];
        }

        if ($due->isFuture()) {
            return ['status' => 'not_due', 'due_at' => $due->toIso8601String(), 'dispatched' => false];
        }

        if ($this->slotOccupied($due)) {
            $settings->forceFill(['next_social_due_at' => $this->advance($settings, $due, 'social')])->save();

            return ['status' => 'slot_occupied', 'due_at' => $due->toIso8601String(), 'dispatched' => false];
        }

        $lock = Cache::lock('marketing:planner:social:'.$due->format('Y-m-d-H'), 600);

        if (! $lock->get()) {
            return ['status' => 'locked', 'due_at' => $due->toIso8601String(), 'dispatched' => false];
        }

        try {
            if ($this->slotOccupied($due)) {
                return ['status' => 'slot_occupied', 'due_at' => $due->toIso8601String(), 'dispatched' => false];
            }

            GenerateMarketingSocialPostJob::dispatch($settings->social_approval_mode);

            $settings->forceFill(['next_social_due_at' => $this->advance($settings, $due, 'social')])->save();
        } finally {
            $lock->release();
        }

        Log::info('greplio.marketing.planner_social_dispatched', ['due_at' => $due->toIso8601String()]);

        return ['status' => 'dispatched', 'due_at' => $due->toIso8601String(), 'dispatched' => true];
    }

    /**
     * @return array<string, mixed>
     */
    public function planBlog(MarketingSetting $settings, Carbon $now): array
    {
        $due = $this->blogDueAt($settings, $now);
        $settings->forceFill(['next_blog_due_at' => $due])->save();

        if (! $this->automationAllowed($settings) || ! $settings->blog_automation_enabled) {
            return ['status' => 'disabled', 'due_at' => $due->toIso8601String(), 'dispatched' => false];
        }

        if ($due->isFuture()) {
            return ['status' => 'not_due', 'due_at' => $due->toIso8601String(), 'dispatched' => false];
        }

        $lock = Cache::lock('marketing:planner:blog:'.$due->format('Y-m-d-H'), 600);

        if (! $lock->get()) {
            return ['status' => 'locked', 'due_at' => $due->toIso8601String(), 'dispatched' => false];
        }

        try {
            GenerateMarketingBlogPostJob::dispatch($settings->blog_approval_mode);

            $settings->forceFill(['next_blog_due_at' => $this->advance($settings, $due, 'blog')])->save();
        } finally {
            $lock->release();
        }

        Log::info('greplio.marketing.planner_blog_dispatched', ['due_at' => $due->toIso8601String()]);

        return ['status' => 'dispatched', 'due_at' => $due->toIso8601String(), 'dispatched' => true];
    }

    public function automationAllowed(MarketingSetting $settings): bool
    {
        return ! $settings->automation_paused;
    }

    public function isPaused(): bool
    {
        return (bool) MarketingSetting::current()->automation_paused;
    }

    /**
     * Next social slot: previous marketing post + configured frequency, at the
     * configured preferred local time, expressed in UTC.
     */
    public function socialDueAt(MarketingSetting $settings, ?Carbon $now = null): Carbon
    {
        $now = ($now ?? Carbon::now())->clone()->utc();
        $timezone = $settings->resolvedTimezone();

        $last = MarketingPost::query()
            ->whereNotIn('status', [MarketingPostStatus::CANCELLED->value])
            ->orderByDesc('id')
            ->first(['created_at', 'scheduled_at']);

        $base = $last?->scheduled_at ?? $last?->created_at;

        // No marketing history yet: the first slot is due immediately so the
        // machine starts working as soon as automation is enabled.
        if ($base === null) {
            return $now;
        }

        $baseUtc = Carbon::parse($base)->utc();

        $localBase = $baseUtc->clone()->setTimezone($timezone);
        $localDue = $localBase
            ->addDays(max(1, (int) $settings->social_frequency_days))
            ->setTimeFromTimeString((string) ($settings->social_preferred_time ?: '10:00'));

        $due = $localDue->utc();

        // Never plan a slot in the past by more than one window.
        return $due->lessThan($now->clone()->subDays(max(1, (int) $settings->social_frequency_days)))
            ? $now
            : $due;
    }

    public function blogDueAt(MarketingSetting $settings, ?Carbon $now = null): Carbon
    {
        $now = ($now ?? Carbon::now())->clone()->utc();
        $timezone = $settings->resolvedTimezone();

        $last = BlogPost::query()
            ->whereNotNull('published_at')
            ->orderByDesc('published_at')
            ->first(['published_at', 'created_at']);

        if ($last === null) {
            return $now;
        }

        $baseUtc = Carbon::parse($last->published_at ?? $last->created_at)->utc();

        $localDue = $baseUtc->clone()->setTimezone($timezone)
            ->addDays(max(1, (int) $settings->blog_frequency_days))
            ->setTimeFromTimeString((string) ($settings->blog_preferred_time ?: '11:00'));

        $due = $localDue->utc();

        return $due->lessThan($now->clone()->subDays(max(1, (int) $settings->blog_frequency_days)))
            ? $now
            : $due;
    }

    /**
     * A slot is occupied by any non-cancelled marketing post that is already
     * planned for (or created inside) the configured slot window.
     */
    public function slotOccupied(Carbon $due): bool
    {
        $window = 24;

        return MarketingPost::query()
            ->whereNotIn('status', [MarketingPostStatus::CANCELLED->value])
            ->where(function ($query) use ($due, $window): void {
                $query->whereBetween('scheduled_at', [$due->clone()->subHours($window), $due->clone()->addHours($window)])
                    ->orWhere(function ($inner) use ($due, $window): void {
                        $inner->whereNull('scheduled_at')
                            ->whereBetween('created_at', [$due->clone()->subHours($window), $due->clone()->addHours($window)]);
                    });
            })
            ->exists();
    }

    private function advance(MarketingSetting $settings, Carbon $from, string $kind): Carbon
    {
        $timezone = $settings->resolvedTimezone();
        $days = $kind === 'social'
            ? max(1, (int) $settings->social_frequency_days)
            : max(1, (int) $settings->blog_frequency_days);
        $time = $kind === 'social' ? $settings->social_preferred_time : $settings->blog_preferred_time;

        return $from->clone()->utc()->setTimezone($timezone)
            ->addDays($days)
            ->setTimeFromTimeString((string) ($time ?: '10:00'))
            ->utc();
    }

    public function approvalMode(MarketingSetting $settings): MarketingApprovalMode
    {
        return $settings->approvalMode();
    }
}
