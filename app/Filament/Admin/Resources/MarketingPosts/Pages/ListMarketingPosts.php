<?php

namespace App\Filament\Admin\Resources\MarketingPosts\Pages;

use App\Constants\MarketingPostStatus;
use App\Filament\Admin\Resources\MarketingPosts\MarketingPostResource;
use App\Jobs\Greplio\GenerateMarketingSocialPostJob;
use App\Models\MarketingPost;
use App\Models\MarketingSetting;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;

class ListMarketingPosts extends ListRecords
{
    protected static string $resource = MarketingPostResource::class;

    public function getSubheading(): ?string
    {
        return __('Everything Greplio plans to publish: drafts, scheduled posts, published results and failures.');
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('generateDraft')
                ->label(__('Generate draft with AI'))
                ->icon('heroicon-o-sparkles')
                ->requiresConfirmation()
                ->modalDescription(__('Greplio generates one structured draft using the approved product facts and content pillars. Nothing is published.'))
                ->action(function (): void {
                    GenerateMarketingSocialPostJob::dispatch(MarketingSetting::current()->social_approval_mode);

                    Notification::make()
                        ->title(__('AI draft queued'))
                        ->body(__('The draft will appear here once generation finishes.'))
                        ->success()
                        ->send();
                }),
            Action::make('create')
                ->label(__('New social post'))
                ->url(MarketingPostResource::getUrl('create'))
                ->icon('heroicon-o-plus'),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function getStats(): array
    {
        return [
            'draft' => MarketingPost::query()->where('status', MarketingPostStatus::DRAFT->value)->count(),
            'scheduled' => MarketingPost::query()->whereIn('status', MarketingPostStatus::occupyingFutureSlot())->count(),
            'published' => MarketingPost::query()->where('status', MarketingPostStatus::PUBLISHED->value)->count(),
        ];
    }
}
