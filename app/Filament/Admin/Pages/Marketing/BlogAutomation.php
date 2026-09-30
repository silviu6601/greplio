<?php

namespace App\Filament\Admin\Pages\Marketing;

use App\Models\BlogPost;
use App\Models\MarketingContentPillar;
use App\Models\MarketingSetting;
use Filament\Notifications\Notification;
use Filament\Pages\Page;

/**
 * Admin → Marketing → Blog automation.
 *
 * Reuses the existing SaaSykit BlogPost model: generated articles appear in
 * Blog → Blog Posts like any other article.
 */
class BlogAutomation extends Page
{
    protected string $view = 'filament.admin.pages.marketing.blog-automation';

    protected static ?int $navigationSort = 5;

    protected static ?string $slug = 'marketing/blog-automation';

    /** @var array<string, mixed> */
    public array $data = [];

    public static function getNavigationLabel(): string
    {
        return __('Blog automation');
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
        return __('Need-driven articles around real reputation and local-business problems. Articles are saved into the existing Greplio blog.');
    }

    public function mount(): void
    {
        $settings = MarketingSetting::current();

        $this->data = [
            'blog_automation_enabled' => $settings->blog_automation_enabled,
            'blog_frequency_days' => $settings->blog_frequency_days,
            'blog_approval_mode' => $settings->blog_approval_mode,
            'blog_cover_image' => $settings->blog_cover_image,
            'blog_social_promotion' => $settings->blog_social_promotion,
            'blog_preferred_time' => $settings->blog_preferred_time,
            'automation_paused' => $settings->automation_paused,
        ];
    }

    public function save(): void
    {
        $settings = MarketingSetting::current();

        $settings->forceFill([
            'blog_automation_enabled' => (bool) ($this->data['blog_automation_enabled'] ?? false),
            'blog_frequency_days' => min(30, max(1, (int) ($this->data['blog_frequency_days'] ?? 7))),
            'blog_approval_mode' => in_array($this->data['blog_approval_mode'] ?? '', ['draft_for_review', 'auto_publish'], true)
                ? $this->data['blog_approval_mode']
                : 'draft_for_review',
            'blog_cover_image' => (bool) ($this->data['blog_cover_image'] ?? false),
            'blog_social_promotion' => (bool) ($this->data['blog_social_promotion'] ?? false),
            'blog_preferred_time' => (string) ($this->data['blog_preferred_time'] ?? '11:00'),
            'automation_paused' => (bool) ($this->data['automation_paused'] ?? false),
        ])->save();

        Notification::make()->title(__('Blog automation updated'))->success()->send();
    }

    /**
     * @return array<int, MarketingContentPillar>
     */
    public function pillars(): array
    {
        return MarketingContentPillar::query()->orderBy('sort')->get()->all();
    }

    /**
     * @return array<int, BlogPost>
     */
    public function recentArticles(): array
    {
        return BlogPost::query()->orderByDesc('id')->limit(8)->get()->all();
    }
}
