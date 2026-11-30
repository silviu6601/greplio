<?php

namespace App\Filament\Dashboard\Pages\Onboarding;

use App\Filament\Dashboard\Pages\Dashboard;
use App\Models\Location;
use App\Services\LocationAccessService;
use Filament\Facades\Filament;
use Filament\Pages\Page;

class LocationConnected extends Page
{
    protected string $view = 'filament.dashboard.pages.onboarding.location-connected';

    protected static string $layout = 'filament.dashboard.layouts.focused';

    protected static ?string $slug = 'onboarding/connected/{location}';

    public int $locationId = 0;

    public static function shouldRegisterNavigation(): bool
    {
        return false;
    }

    public function mount(int|string|null $location = null): void
    {
        $this->locationId = (int) $location;
        $this->location();
    }

    public function getTitle(): string
    {
        return __("You're connected!");
    }

    public function getHeading(): ?string
    {
        return null;
    }

    public function getSubheading(): ?string
    {
        return null;
    }

    public function location(): Location
    {
        $tenant = Filament::getTenant();
        abort_if($tenant === null, 404);

        $location = $tenant->locations()->findOrFail($this->locationId);
        abort_unless(app(LocationAccessService::class)->canAccess(auth()->user(), $location), 403);
        abort_unless($location->isGoogleConnected(), 404);

        return $location;
    }

    public function dashboardUrl(): string
    {
        return Dashboard::getUrl([], true, 'dashboard', Filament::getTenant());
    }
}
