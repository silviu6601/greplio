<?php

namespace App\Filament\Admin\Pages\Marketing;

use App\Constants\MarketingPostStatus;
use App\Filament\Admin\Resources\BlogPosts\BlogPostResource;
use App\Filament\Admin\Resources\MarketingPosts\MarketingPostResource;
use App\Models\BlogPost;
use App\Models\MarketingPost;
use Filament\Pages\Page;
use Illuminate\Support\Carbon;

/**
 * Admin → Marketing → Content calendar (month view, operational).
 */
class ContentCalendar extends Page
{
    protected string $view = 'filament.admin.pages.marketing.content-calendar';

    protected static ?int $navigationSort = 3;

    protected static ?string $slug = 'marketing/content-calendar';

    public string $month = '';

    public static function getNavigationLabel(): string
    {
        return __('Content calendar');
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
        return __('Social posts and blog articles in one operational view. Click a record to open it.');
    }

    public function mount(): void
    {
        $this->month = now()->format('Y-m');
    }

    public function previousMonth(): void
    {
        $this->month = Carbon::parse($this->month.'-01')->subMonthNoOverflow()->format('Y-m');
    }

    public function nextMonth(): void
    {
        $this->month = Carbon::parse($this->month.'-01')->addMonthNoOverflow()->format('Y-m');
    }

    /**
     * @return array{start: Carbon, end: Carbon, label: string}
     */
    public function range(): array
    {
        $start = Carbon::parse(($this->month ?: now()->format('Y-m')).'-01')->startOfMonth();

        return [
            'start' => $start,
            'end' => $start->clone()->endOfMonth(),
            'label' => $start->translatedFormat('F Y'),
        ];
    }

    /**
     * @return array<string, array<int, array<string, mixed>>>
     */
    public function events(): array
    {
        $range = $this->range();
        $events = [];

        $social = MarketingPost::query()
            ->where(function ($query) use ($range): void {
                $query->whereBetween('scheduled_at', [$range['start'], $range['end']])
                    ->orWhereBetween('published_at', [$range['start'], $range['end']])
                    ->orWhereBetween('created_at', [$range['start'], $range['end']]);
            })
            ->with('pillar')
            ->get();

        foreach ($social as $post) {
            $date = ($post->scheduled_at ?? $post->published_at ?? $post->created_at)?->format('Y-m-d');

            if ($date === null) {
                continue;
            }

            $events[$date][] = [
                'type' => 'social',
                'title' => $post->internal_title,
                'status' => $post->statusEnum()->label(),
                'url' => MarketingPostResource::getUrl('edit', ['record' => $post]),
            ];
        }

        $articles = BlogPost::query()
            ->whereBetween('created_at', [$range['start'], $range['end']])
            ->get();

        foreach ($articles as $article) {
            $events[$article->created_at->format('Y-m-d')][] = [
                'type' => 'blog',
                'title' => $article->title,
                'status' => $article->is_published ? __('Published') : __('Draft'),
                'url' => BlogPostResource::getUrl('edit', ['record' => $article]),
            ];
        }

        return $events;
    }

    /**
     * @return array<int, Carbon>
     */
    public function days(): array
    {
        $range = $this->range();
        $days = [];
        $cursor = $range['start']->clone();

        while ($cursor->lessThanOrEqualTo($range['end'])) {
            $days[] = $cursor->clone();
            $cursor->addDay();
        }

        return $days;
    }

    public function statusColour(string $status): string
    {
        return match ($status) {
            MarketingPostStatus::PUBLISHED->label(), 'Published' => 'success',
            MarketingPostStatus::FAILED->label(), MarketingPostStatus::NEEDS_ATTENTION->label() => 'danger',
            MarketingPostStatus::SCHEDULED->label(), MarketingPostStatus::PUBLISHING->label() => 'warning',
            default => 'gray',
        };
    }
}
