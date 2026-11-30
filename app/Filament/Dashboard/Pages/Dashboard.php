<?php

namespace App\Filament\Dashboard\Pages;

use App\Filament\Dashboard\Pages\Onboarding\AddLocation;
use App\Models\Location;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Illuminate\Support\Collection;

class Dashboard extends Page
{
    protected string $view = 'filament.dashboard.pages.welcome';

    public function getTitle(): string
    {
        return __('Welcome to Greplio!');
    }

    /**
     * The welcome card owns the single visible heading.
     */
    public function getHeading(): ?string
    {
        return null;
    }

    public function addFirstLocation(): void
    {
        $this->redirect(AddLocation::getUrl([], true, 'dashboard', Filament::getTenant()));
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
