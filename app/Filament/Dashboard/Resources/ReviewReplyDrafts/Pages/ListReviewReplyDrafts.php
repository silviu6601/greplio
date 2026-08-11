<?php

namespace App\Filament\Dashboard\Resources\ReviewReplyDrafts\Pages;

use App\Filament\Dashboard\Resources\ReviewReplyDrafts\ReviewReplyDraftResource;
use App\Filament\Dashboard\Support\HasPageHelp;
use App\Services\Greplio\GoogleBusinessProfileReadinessService;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Resources\Components\Tab;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Text;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\HtmlString;

class ListReviewReplyDrafts extends ListRecords
{
    use HasPageHelp;

    protected string $pageHelpKey = 'reviews';

    protected static string $resource = ReviewReplyDraftResource::class;

    public function getSubheading(): string|Htmlable|null
    {
        $actionableCount = $this->actionableCount();

        $text = $actionableCount === 0
            ? __('No suggested replies ready for review.')
            : __(':count suggested replies ready for review.', ['count' => $actionableCount]);

        return new HtmlString(e($text).$this->getInlineHelpLink());
    }

    public function getTabs(): array
    {
        return [
            'all' => Tab::make(__('All'))
                ->badge($this->totalCount()),
            'ready' => Tab::make(__('Ready'))
                ->badge($this->actionableCount())
                ->modifyQueryUsing(fn (Builder $query) => $query->where(function ($q) {
                    $q->whereDoesntHave('review', fn ($r) => $r
                        ->where('has_owner_answer', true)
                        ->orWhere('is_answered', true)
                        ->orWhereNotNull('owner_answer')
                        ->orWhereNotNull('owner_reply_text'));
                })),
            'published' => Tab::make(__('Published'))
                ->badge($this->publishedCount())
                ->modifyQueryUsing(fn (Builder $query) => $query->where(function ($q) {
                    $q->whereHas('review', fn ($r) => $r
                        ->where('has_owner_answer', true)
                        ->orWhere('is_answered', true)
                        ->orWhereNotNull('owner_answer')
                        ->orWhereNotNull('owner_reply_text'));
                })),
        ];
    }

    private function actionableCount(): int
    {
        return (int) static::getResource()::getEloquentQuery()
            ->where(function ($q) {
                $q->whereDoesntHave('review', fn ($r) => $r
                    ->where('has_owner_answer', true)
                    ->orWhere('is_answered', true)
                    ->orWhereNotNull('owner_answer')
                    ->orWhereNotNull('owner_reply_text'));
            })
            ->count();
    }

    private function publishedCount(): int
    {
        return (int) static::getResource()::getEloquentQuery()
            ->where(function ($q) {
                $q->whereHas('review', fn ($r) => $r
                    ->where('has_owner_answer', true)
                    ->orWhere('is_answered', true)
                    ->orWhereNotNull('owner_answer')
                    ->orWhereNotNull('owner_reply_text'));
            })
            ->count();
    }

    private function totalCount(): int
    {
        return (int) static::getResource()::getEloquentQuery()->count();
    }

    protected function getHeaderActions(): array
    {
        return [
            $this->getHowItWorksHiddenAction(),
            Action::make('googleBusinessProfileReadiness')
                ->label(__('Google Publishing Readiness'))
                ->modalHeading(__('Google publishing not connected'))
                ->modalDescription(__('Publishing to Google is not enabled yet. Ready suggested replies remain local until OAuth connection and verified-location matching are implemented.'))
                ->modalSubmitAction(false)
                ->schema([
                    Text::make(fn (): string => $this->readinessText()),
                ]),
        ];
    }

    private function readinessText(): string
    {
        if (Filament::getTenant() === null) {
            return __('No workspace selected.');
        }

        $readiness = app(GoogleBusinessProfileReadinessService::class)->readiness(Filament::getTenant());

        return implode("\n", [
            'Status: '.$readiness['status'],
            'Can connect: '.($readiness['can_connect'] ? 'yes' : 'no'),
            'Can publish: '.($readiness['can_publish'] ? 'yes' : 'no'),
            'Required setup:',
            '1. Configure Google Cloud OAuth client.',
            '2. Add redirect URI.',
            '3. Request/enable Business Profile API access.',
            '4. Complete Google publishing setup.',
            '5. Match verified Google location.',
        ]);
    }
}
