<?php

namespace App\Console\Commands\Greplio\Marketing;

use App\Models\MarketingSetting;
use App\Models\MarketingSocialAccount;
use App\Services\Greplio\Marketing\MarketingAutomationPlanner;
use App\Services\Greplio\Marketing\MarketingBundleSocialService;
use App\Services\Greplio\Marketing\MarketingCostGuard;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Reports marketing readiness without ever printing a secret.
 */
class GreplioMarketingDoctorCommand extends Command
{
    protected $signature = 'greplio:marketing:doctor';

    protected $description = 'Report Greplio marketing configuration and automation readiness';

    public function handle(MarketingAutomationPlanner $planner, MarketingBundleSocialService $bundle, MarketingCostGuard $costGuard): int
    {
        $settings = MarketingSetting::current();
        $textProvider = (string) (config('services.greplio.marketing.text.provider') ?: config('services.greplio.ai_manager.provider'));
        $fallback = (string) config('services.greplio.marketing.text.fallback_provider');
        $imageProvider = (string) config('services.greplio.marketing.image.provider');
        $configured = $this->providerConfigured($textProvider);

        $rows = [
            ['AI provider', $textProvider.' — '.($configured ? 'configured ✓' : 'NOT configured')],
            ['Fallback provider', $fallback === '' ? 'none' : $fallback.' — '.($this->providerConfigured($fallback) ? 'configured ✓' : 'NOT configured')],
            ['Image provider', $imageProvider.' — '.($this->providerConfigured('openai') ? 'configured ✓' : 'NOT configured')],
            ['bundle.social API key', filled(config('services.bundle_social.api_key')) ? 'configured ✓' : 'NOT configured'],
            ['bundle.social team', $bundle->teamId() !== null ? 'configured ✓' : 'HUMAN SELECTION REQUIRED'],
            ['bundle.social webhook secret', filled(config('services.bundle_social.marketing_webhook_secret')) ? 'configured ✓' : 'NOT configured'],
            ['Connected accounts', (string) MarketingSocialAccount::query()->publishing()->count()],
            ['Social automation', $settings->social_automation_enabled ? 'ON' : 'OFF'],
            ['Blog automation', $settings->blog_automation_enabled ? 'ON' : 'OFF'],
            ['Global pause', $settings->automation_paused ? 'PAUSED' : 'active'],
            ['Next social due', $planner->socialDueAt($settings)->toIso8601ZuluString('millisecond')],
            ['Next blog due', $planner->blogDueAt($settings)->toIso8601ZuluString('millisecond')],
            ['Queue connection', (string) config('queue.default')],
            ['Scheduler entries', $this->scheduledEntries()],
        ];

        $this->table(['Check', 'Value'], $rows);

        $usage = $costGuard->usage();
        $this->line(sprintf(
            'Daily AI usage: social %d/%d, blog %d/%d, images %d/%d',
            $usage['social_used'], $usage['social_limit'],
            $usage['blog_used'], $usage['blog_limit'],
            $usage['image_used'], $usage['image_limit'],
        ));

        if ($bundle->teamId() === null) {
            $this->newLine();
            $this->line('bundle.social team: human selection required. Create or pick the dedicated Greplio marketing team, set BUNDLE_SOCIAL_TEAM_ID, set BUNDLE_SOCIAL_WEBHOOK_SECRET, register /webhooks/bundle-social, then connect the Greplio-owned accounts.');
        }

        return self::SUCCESS;
    }

    private function providerConfigured(string $provider): bool
    {
        if ($provider === '' || $provider === 'none') {
            return false;
        }

        $key = (string) config("services.greplio.ai_manager.providers.{$provider}.api_key");

        return $key !== '';
    }

    private function scheduledEntries(): string
    {
        try {
            return (string) DB::table('jobs')->count().' queued job(s)';
        } catch (\Throwable) {
            return 'unavailable';
        }
    }
}
