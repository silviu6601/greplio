<?php

namespace App\Filament\Dashboard\Resources\ReviewReplyDrafts\Pages;

use App\Filament\Dashboard\Resources\ReviewReplyDrafts\ReviewReplyDraftResource;
use App\Services\Greplio\GoogleBusinessProfileReadinessService;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Text;

class ListReviewReplyDrafts extends ListRecords
{
    protected static string $resource = ReviewReplyDraftResource::class;

    public function getSubheading(): ?string
    {
        return __('Review AI-assisted public reply drafts before publishing them manually.');
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('googleBusinessProfileReadiness')
                ->label(__('Google Publishing Readiness'))
                ->modalHeading(__('Google publishing not connected'))
                ->modalDescription(__('Publishing to Google is not enabled yet. Ready-to-publish drafts remain local until OAuth connection and verified-location matching are implemented.'))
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
