<?php

namespace App\Filament\Admin\Pages\Marketing;

use App\Constants\MarketingPostStatus;
use App\Filament\Admin\Resources\MarketingPosts\MarketingPostResource;
use App\Models\BlogPost;
use App\Models\MarketingPost;
use App\Models\MarketingSetting;
use App\Models\MarketingSocialAccount;
use App\Services\Greplio\Marketing\MarketingAutomationPlanner;
use App\Services\Greplio\Marketing\MarketingBundleSocialService;
use App\Services\Greplio\Marketing\MarketingCostGuard;
use Filament\Pages\Page;

/**
 * Admin → Marketing → Overview.
 *
 * Read-only and cache-friendly: rendering this page never calls an AI provider
 * and never calls bundle.social.
 */
class Overview extends Page
{
    protected string $view = 'filament.admin.pages.marketing.overview';

    protected static ?int $navigationSort = 1;

    protected static ?string $slug = 'marketing/overview';

    public static function getNavigationLabel(): string
    {
        return __('Overview');
    }

    public static function getNavigationGroup(): ?string
    {
        return __('Marketing');
    }

    public static function canAccess(): bool
    {
        return (bool) auth()->user()?->isAdmin();
    }

    public function getSubheading(): ?string
    {
        return __('Greplio marketing runs from this panel. Draft for review is the recommended starting mode.');
    }

    /**
     * @return array<string, mixed>
     */
    public function snapshot(): array
    {
        $planner = app(MarketingAutomationPlanner::class);
        $settings = MarketingSetting::current();
        $monthStart = now()->startOfMonth();

        return [
            'settings' => $settings,
            'connected_channels' => MarketingSocialAccount::query()
                ->publishing()
                ->orderBy('platform')
                ->get(),
            'next_social' => MarketingPost::query()
                ->whereIn('status', MarketingPostStatus::occupyingFutureSlot())
                ->whereNotNull('scheduled_at')
                ->orderBy('scheduled_at')
                ->first(),
            'next_social_due' => $planner->socialDueAt($settings),
            'next_blog' => BlogPost::query()
                ->where('is_published', true)
                ->orderByDesc('published_at')
                ->first(),
            'next_blog_due' => $planner->blogDueAt($settings),
            'draft_count' => MarketingPost::query()->where('status', MarketingPostStatus::DRAFT->value)->count(),
            'scheduled_count' => MarketingPost::query()->whereIn('status', MarketingPostStatus::occupyingFutureSlot())->count(),
            'published_this_month' => MarketingPost::query()
                ->where('status', MarketingPostStatus::PUBLISHED->value)
                ->where('published_at', '>=', $monthStart)
                ->count(),
            'failed_count' => MarketingPost::query()
                ->whereIn('status', [MarketingPostStatus::FAILED->value, MarketingPostStatus::NEEDS_ATTENTION->value])
                ->count(),
            'recent_activity' => MarketingPost::query()->orderByDesc('updated_at')->limit(8)->get(),
            'recent_blog' => BlogPost::query()->orderByDesc('id')->limit(5)->get(),
            'recent_performance' => MarketingPost::query()
                ->where('status', MarketingPostStatus::PUBLISHED->value)
                ->with(['analyticsSnapshots', 'variants'])
                ->orderByDesc('published_at')
                ->limit(5)
                ->get(),
            'cost_usage' => app(MarketingCostGuard::class)->usage(),
            'social_automation' => $settings->social_automation_enabled && ! $settings->automation_paused,
            'blog_automation' => $settings->blog_automation_enabled && ! $settings->automation_paused,
        ];
    }

    /**
     * Cached/explicit provider health — no paid calls on render.
     *
     * @return array<int, array{label: string, ok: bool, detail: string}>
     */
    public function providerHealth(): array
    {
        $bundle = app(MarketingBundleSocialService::class);
        $textProvider = (string) (config('services.greplio.marketing.text.provider')
            ?: config('services.greplio.ai_manager.provider'));
        $fallback = (string) config('services.greplio.marketing.text.fallback_provider');
        $imageProvider = (string) config('services.greplio.marketing.image.provider');

        return [
            [
                'label' => __('Text AI provider'),
                'ok' => $this->providerConfigured($textProvider),
                'detail' => $textProvider,
            ],
            [
                'label' => __('Fallback text provider'),
                'ok' => $fallback !== '' && $this->providerConfigured($fallback),
                'detail' => $fallback !== '' ? $fallback : __('none'),
            ],
            [
                'label' => __('Image provider'),
                'ok' => $this->providerConfigured($imageProvider),
                'detail' => $imageProvider,
            ],
            [
                'label' => __('bundle.social'),
                'ok' => $bundle->isConfigured(),
                'detail' => $bundle->isConfigured()
                    ? __('team + API key configured')
                    : __('team or API key missing'),
            ],
            [
                'label' => __('Connected accounts'),
                'ok' => MarketingSocialAccount::query()->publishing()->exists(),
                'detail' => (string) MarketingSocialAccount::query()->publishing()->count().' '.__('publishing'),
            ],
        ];
    }

    private function providerConfigured(string $provider): bool
    {
        if ($provider === '') {
            return false;
        }

        return filled(config("services.greplio.ai_manager.providers.{$provider}.api_key"));
    }

    public function createPostUrl(): string
    {
        return MarketingPostResource::getUrl('create');
    }

    public function postsUrl(): string
    {
        return MarketingPostResource::getUrl('index');
    }
}
