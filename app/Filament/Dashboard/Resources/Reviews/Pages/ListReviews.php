<?php

namespace App\Filament\Dashboard\Resources\Reviews\Pages;

use App\Filament\Dashboard\Resources\ReviewReplyApprovals\ReviewReplyApprovalResource;
use App\Filament\Dashboard\Resources\Reviews\ReviewResource;
use App\Filament\Dashboard\Support\HasPageHelp;
use App\Filament\Dashboard\Widgets\ReviewManagerWidget;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Enums\Width;
use Filament\Widgets\Widget;
use Illuminate\Contracts\Support\Htmlable;

class ListReviews extends ListRecords
{
    use HasPageHelp;

    protected string $pageHelpKey = 'reviews_list';

    protected static string $resource = ReviewResource::class;

    protected Width|string|null $maxContentWidth = Width::Full;

    /**
     * @return array<class-string<Widget>>
     */
    protected function getHeaderWidgets(): array
    {
        return [
            ReviewManagerWidget::class,
        ];
    }

    public function getTitle(): string
    {
        return __('Reviews & A.I. Suggested Replies');
    }

    public function getSubheading(): string|Htmlable|null
    {
        return $this->subheadingWithHelp(__('Review imported Google reviews and use natural A.I. suggested replies before posting manually.'));
    }

    protected function getHeaderActions(): array
    {
        $actions = [];
        $readyCount = ReviewResource::readySuggestedRepliesCount();

        if ($readyCount > 0) {
            $actions[] = Action::make('readySuggestedReplies')
                ->label(__(':count suggested replies ready — review and post manually.', ['count' => $readyCount]))
                ->icon('heroicon-o-sparkles')
                ->color('primary')
                ->url(ReviewResource::getUrl('index', [
                    'tableFilters' => [
                        'reply_status' => [
                            'value' => 'ready',
                        ],
                    ],
                ]));
        }

        $actions[] = Action::make('reviewReplyApprovals')
            ->label(__('Review reply approvals'))
            ->icon('heroicon-o-check-badge')
            ->tooltip(__('View pending Google review reply approvals.'))
            ->color('gray')
            ->url(ReviewReplyApprovalResource::getUrl('index', [], true, 'dashboard', tenant: Filament::getTenant()))
            ->visible(fn (): bool => ReviewReplyApprovalResource::canAccess());

        return $actions;
    }
}
