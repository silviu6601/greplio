<?php

namespace App\Filament\Dashboard\Pages;

use App\Models\Location;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Support\Collection;

class Dashboard extends Page
{
    protected string $view = 'filament.dashboard.pages.welcome';

    public function getTitle(): string
    {
        return __('Welcome to Greplio');
    }

    public function addFirstLocation(): void
    {
        Notification::make()
            ->title(__('Location setup is coming soon.'))
            ->body(__('The Google Business Profile connection flow arrives in the next update.'))
            ->info()
            ->send();
    }

    /**
     * @return Collection<int, Location>
     */
    public function locations(): Collection
    {
        $tenant = Filament::getTenant();

        if ($tenant === null) {
            return collect();
        }

        return $tenant->locations()->orderBy('name')->get();
    }
}
