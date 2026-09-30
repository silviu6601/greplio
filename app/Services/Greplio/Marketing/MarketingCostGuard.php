<?php

namespace App\Services\Greplio\Marketing;

use App\Constants\GreplioAiTask;
use App\Models\MarketingGenerationRun;
use App\Models\MarketingMedia;
use Illuminate\Support\Carbon;

/**
 * Daily safety ceilings for autonomous marketing.
 *
 * These are guard rails, not intended cadence. A ceiling of 0 disables that
 * task entirely for the day.
 */
class MarketingCostGuard
{
    public function allow(string $task): bool
    {
        $limit = $this->limitFor($task);

        if ($limit === null) {
            return true;
        }

        if ($limit <= 0) {
            return false;
        }

        return $this->runsToday($task) < $limit;
    }

    public function allowImage(): bool
    {
        $limit = (int) config('services.greplio.marketing.daily_limits.image', 10);

        if ($limit <= 0) {
            return false;
        }

        return $this->imagesToday() < $limit;
    }

    public function runsToday(string $task): int
    {
        return MarketingGenerationRun::query()
            ->where('task', $task)
            ->where('created_at', '>=', $this->startOfDay())
            ->count();
    }

    public function imagesToday(): int
    {
        return MarketingMedia::query()
            ->whereNotNull('provider')
            ->where('created_at', '>=', $this->startOfDay())
            ->count();
    }

    /**
     * @return array<string, int>
     */
    public function usage(): array
    {
        return [
            'social_used' => $this->runsToday(GreplioAiTask::MARKETING_SOCIAL),
            'social_limit' => (int) config('services.greplio.marketing.daily_limits.social', 5),
            'blog_used' => $this->runsToday(GreplioAiTask::MARKETING_BLOG),
            'blog_limit' => (int) config('services.greplio.marketing.daily_limits.blog', 2),
            'image_used' => $this->imagesToday(),
            'image_limit' => (int) config('services.greplio.marketing.daily_limits.image', 10),
        ];
    }

    private function limitFor(string $task): ?int
    {
        return match ($task) {
            GreplioAiTask::MARKETING_SOCIAL => (int) config('services.greplio.marketing.daily_limits.social', 5),
            GreplioAiTask::MARKETING_BLOG => (int) config('services.greplio.marketing.daily_limits.blog', 2),
            default => null,
        };
    }

    private function startOfDay(): Carbon
    {
        $timezone = (string) config('services.greplio.marketing.timezone', config('app.timezone', 'UTC'));

        return Carbon::now($timezone !== '' ? $timezone : 'UTC')->startOfDay();
    }
}
