<?php

namespace App\Filament\Dashboard\Resources\Reviews\Pages;

use App\Filament\Dashboard\Resources\Reviews\ReviewResource;
use App\Filament\Dashboard\Support\HasPageHelp;
use Filament\Actions\Action;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Enums\Width;
use Illuminate\Contracts\Support\Htmlable;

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
        return $this->subheadingWithHelp(__('Review imported Google reviews and use natural A.I. suggested replies before posting manually.'));
    }

    protected function getHeaderActions(): array
    {
        $readyCount = ReviewResource::readySuggestedRepliesCount();

        if ($readyCount === 0) {
            return [];
        }

        return [
            Action::make('readySuggestedReplies')
                ->label(__(':count suggested replies ready — review and post manually.', ['count' => $readyCount]))
                ->icon('heroicon-o-sparkles')
                ->color('primary')
                ->url(ReviewResource::getUrl('index', [
                    'tableFilters' => [
                        'reply_status' => [
                            'value' => 'ready',
                        ],
                    ],
                ])),
        ];
    }
}
