<?php

namespace App\Livewire;

use App\Filament\Dashboard\Pages\Onboarding\ConnectGoogleBusiness;
use App\Models\Location;
use App\Services\LocationAccessService;
use App\Services\LocationAnalysisService;
use Filament\Facades\Filament;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Locked;
use Livewire\Component;

/** Where the first analysis of the selected business stands, shown until it is ready. */
class LocationAnalysisStatus extends Component
{
    #[Locked]
    public int $locationId;

    /** Whether the analysis was still running when the page was last drawn. */
    public bool $waiting = false;

    public function start(LocationAnalysisService $analysis): void
    {
        $location = $this->location();
        abort_unless(app(LocationAccessService::class)->canManage(auth()->user(), $location), 403);

        if ($analysis->start($location, auth()->user()) === LocationAnalysisService::READY) {
            $this->js('window.location.reload()');
        }
    }

    public function render(LocationAnalysisService $analysis): View
    {
        $location = $this->location();

        if ($this->waiting && app(LocationAccessService::class)->canManage(auth()->user(), $location)) {
            $analysis->advance($location, auth()->user());
        }

        $state = $analysis->state($location);

        // The screen around this notice reads the new results after one reload.
        if ($this->waiting && $state === LocationAnalysisService::READY) {
            $this->js('window.location.reload()');
        }
        $this->waiting = $state === LocationAnalysisService::PREPARING;

        return view('livewire.location-analysis-status', [
            'state' => $state,
            'canManage' => app(LocationAccessService::class)->canManage(auth()->user(), $location),
            'connectUrl' => $location->isGoogleConnected() ? null
                : ConnectGoogleBusiness::getUrl(['location' => $location->getKey()], tenant: Filament::getTenant()),
        ]);
    }

    private function location(): Location
    {
        $location = Filament::getTenant()?->locations()->findOrFail($this->locationId);
        abort_unless($location !== null && app(LocationAccessService::class)->canAccess(auth()->user(), $location), 403);

        return $location;
    }
}
