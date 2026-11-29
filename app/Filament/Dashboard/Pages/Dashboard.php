<?php

namespace App\Filament\Dashboard\Pages;

use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Pages\Page;

class Dashboard extends Page
{
    protected string $view = 'filament.dashboard.pages.welcome';

    public function getTitle(): string
    {
        return __('Welcome to Greplio');
    }

    public function getHeaderActions(): array
    {
        return [
            Action::make('addFirstLocation')
                ->label(__('Add your first location'))
                ->icon('heroicon-o-plus')
                ->color('primary')
                ->action(function (): void {
                    Notification::make()
                        ->title(__('Location setup is coming soon.'))
                        ->body(__('The Google Business Profile connection flow arrives in the next update.'))
                        ->info()
                        ->send();
                }),
        ];
    }
}
