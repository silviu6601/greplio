<?php

namespace App\Filament\Dashboard\Resources\Reviews\Pages;

use App\Filament\Dashboard\Resources\ReviewReplyApprovals\ReviewReplyApprovalResource;
use App\Filament\Dashboard\Resources\Reviews\ReviewResource;
use App\Filament\Dashboard\Support\HasPageHelp;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Support\Enums\Width;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;

class ListReviews extends ListRecords
{
    use HasPageHelp;

    protected string $pageHelpKey = 'reviews_list';

    protected static string $resource = ReviewResource::class;

    protected Width|string|null $maxContentWidth = Width::Full;

    public function getTitle(): string
    {
        return __('Reviews & A.I. Suggested Replies');
    }

    public function getSubheading(): string|Htmlable|null
    {
        return $this->subheadingWithHelp(__('Review imported Google reviews, use the suggested reply A.I. prepared, and post it to Google yourself.'));
    }

    /**
     * One status workflow for this page: Needs attention, Reply ready,
     * Published, All. Every tab is defined from persisted review state in
     * ReviewResource::scopeStatusTab() — never by a second overlapping
     * filter, and never by provider, model or engine metadata.
     *
     * @return array<string, Tab>
     */
    public function getTabs(): array
    {
        $counts = ReviewResource::tabCounts();

        return [
            'needs_attention' => Tab::make(__('Needs attention'))
                ->badge($counts['needs_attention'])
                ->modifyQueryUsing(fn (Builder $query): Builder => ReviewResource::scopeStatusTab($query, 'needs_attention')),
            'reply_ready' => Tab::make(__('Reply ready'))
                ->badge($counts['reply_ready'])
                ->modifyQueryUsing(fn (Builder $query): Builder => ReviewResource::scopeStatusTab($query, 'reply_ready')),
            'published' => Tab::make(__('Published'))
                ->badge($counts['published'])
                ->modifyQueryUsing(fn (Builder $query): Builder => ReviewResource::scopeStatusTab($query, 'published')),
            'all' => Tab::make(__('All'))
                ->badge($counts['all']),
        ];
    }

    /**
     * Open on the queue a manager can work right now: prepared replies when the
     * workspace has any, otherwise the reviews that still need attention.
     */
    public function getDefaultActiveTab(): string|int|null
    {
        $counts = ReviewResource::tabCounts();

        return $counts['reply_ready'] > 0 ? 'reply_ready' : 'needs_attention';
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('reviewReplyApprovals')
                ->label(__('Review reply approvals'))
                ->icon('heroicon-o-check-badge')
                ->tooltip(__('View pending Google review reply approvals.'))
                ->color('gray')
                ->url(ReviewReplyApprovalResource::getUrl('index', [], true, 'dashboard', tenant: Filament::getTenant()))
                ->visible(fn (): bool => ReviewReplyApprovalResource::canAccess()),
        ];
    }
}
