<?php

namespace App\Filament\Dashboard\Pages;

use App\Models\Location;
use App\Models\WeeklyManagerCycle;
use App\Services\LocationAccessService;
use App\Services\WeeklyManager\WeeklyManagerService;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Support\Collection;

class WeeklySummary extends Page
{
    protected string $view = 'filament.dashboard.pages.weekly-summary';

    protected static ?string $slug = 'locations/{location}/weekly';

    public int $locationId = 0;

    public static function shouldRegisterNavigation(): bool
    {
        return false;
    }

    public function mount(int|string|null $location = null): void
    {
        $this->locationId = (int) $location;
    }

    public function getTitle(): string
    {
        return __('Weekly summary');
    }

    public function getSubheading(): ?string
    {
        return __('What Greplio checked, prepared and still needs from you this week.');
    }

    /**
     * @return Collection<int, WeeklyManagerCycle>
     */
    public function cycles(): Collection
    {
        return $this->location()->weeklyManagerCycles()->latest('finished_at')->limit(20)->get();
    }

    public function runCycle(): void
    {
        $location = $this->location();
        abort_unless(app(LocationAccessService::class)->canManage(auth()->user(), $location), 403);
        app(WeeklyManagerService::class)->run($location, 'manual');
        Notification::make()->title(__('This week’s summary is ready.'))->success()->send();
    }

    public function selectedLocation(): Location
    {
        return $this->location();
    }

    public function canManage(Location $location): bool
    {
        return app(LocationAccessService::class)->canManage(auth()->user(), $location);
    }

    private function location(): Location
    {
        $tenant = Filament::getTenant();
        abort_if($tenant === null, 404);
        $location = $tenant->locations()->findOrFail($this->locationId);
        abort_unless(app(LocationAccessService::class)->canAccess(auth()->user(), $location), 403);

        return $location;
    }
}
