<?php

namespace App\Filament\Dashboard\Resources\Reviews\Pages;

use App\Filament\Dashboard\Resources\Reviews\ReviewResource;
use App\Filament\Dashboard\Support\HasPageHelp;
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
        return $this->subheadingWithHelp(__("Review customer feedback, edit Greplio's suggested reply, and post to Google when ready."));
    }

    /**
     * One status workflow for this page: Needs attention, Reply ready,
     * Answered, All. Every tab is defined from persisted review state in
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
            /*
             * "Answered" means an owner reply exists on Google — whether or not
             * Greplio posted it. The query semantics are unchanged from the
             * previous "Published" tab.
             */
            'answered' => Tab::make(__('Answered'))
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

    /**
     * Step 25C.1.1 — no header actions. The reply job is the queue itself
     * (tabs + right slide-over); the hidden "Review reply approvals" list is a
     * separate automation-approval audit surface with no in-app creation path,
     * so it is no longer promoted in the customer header. Its route and the
     * approval e-mail magic links keep working.
     */
}
