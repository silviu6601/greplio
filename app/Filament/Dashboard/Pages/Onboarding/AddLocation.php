<?php

namespace App\Filament\Dashboard\Pages\Onboarding;

use App\Filament\Dashboard\Pages\Dashboard;
use App\Services\LocationAccessService;
use Filament\Facades\Filament;
use Filament\Pages\Page;

class AddLocation extends Page
{
    protected string $view = 'filament.dashboard.pages.onboarding.add-location';

    protected static ?string $slug = 'onboarding/location';

    public string $name = '';

    public static function shouldRegisterNavigation(): bool
    {
        return false;
    }

    public function getTitle(): string
    {
        $tenant = Filament::getTenant();

        return $tenant !== null && $tenant->locations()->exists()
            ? __('Add another location')
            : __('Add your first location');
    }

    public function getSubheading(): ?string
    {
        return __('Tell me what this business location is called. I will use it to keep your work organised.');
    }

    public function submit(): void
    {
        $validated = $this->validate([
            'name' => ['required', 'string', 'max:255'],
        ]);

        $tenant = Filament::getTenant();
        abort_if($tenant === null, 404);

        $location = $tenant->locations()->create([
            'name' => trim((string) $validated['name']),
        ]);

        app(LocationAccessService::class)->assign(auth()->user(), $location);

        $this->redirect(ConnectGoogleBusiness::getUrl(
            ['location' => $location->getKey()],
            true,
            'dashboard',
            $tenant,
        ));
    }

    public function dashboardUrl(): string
    {
        return Dashboard::getUrl([], true, 'dashboard', Filament::getTenant());
    }
}
