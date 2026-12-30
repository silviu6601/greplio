<?php

namespace App\Livewire;

use App\Filament\Dashboard\Pages\Onboarding\ConnectGoogleBusiness;
use App\Models\Location;
use App\Services\LocationAccessService;
use App\Services\LocationAnalysisService;
use Closure;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Throwable;

/** Where the first analysis of the selected business stands, shown until it is ready. */
class LocationAnalysisStatus extends Component
{
    #[Locked]
    public int $locationId;

    /** Whether the analysis was still running when the page was last drawn. */
    public bool $waiting = false;

    /** A page draw may trigger the first analysis once; repeated draws never buy it twice. */
    public bool $autoStartAttempted = false;

    public function start(LocationAnalysisService $analysis): void
    {
        $location = $this->location();
        abort_unless(app(LocationAccessService::class)->canManage(auth()->user(), $location), 403);

        $state = $this->attempt(fn (): string => $analysis->start($location, auth()->user()));

        if ($state === LocationAnalysisService::READY) {
            $this->js('window.location.reload()');
        } elseif ($state === LocationAnalysisService::PAUSED) {
            Notification::make()->title(__('New analyses are still paused.'))->warning()->send();
        } elseif ($state === null) {
            Notification::make()->title(__('I could not start the analysis. Please try again in a moment.'))->danger()->send();
        }
    }

    public function render(LocationAnalysisService $analysis): View
    {
        $location = $this->location();
        $canManage = app(LocationAccessService::class)->canManage(auth()->user(), $location);

        // A connected business starts its first analysis without a click.
        if (! $this->autoStartAttempted && $canManage && $location->isGoogleConnected()) {
            $this->autoStartAttempted = true;
            $state = $analysis->state($location);

            if (in_array($state, [LocationAnalysisService::NOT_STARTED, LocationAnalysisService::NEEDS_PROFILE], true)) {
                $this->attempt(fn (): string => $analysis->start($location, auth()->user()));
            }
        }

        if ($this->waiting && $canManage) {
            $this->attempt(fn () => $analysis->advance($location, auth()->user()));
        }

        $state = $analysis->state($location);

        // The screen around this notice reads the new results after one reload.
        if ($this->waiting && $state === LocationAnalysisService::READY) {
            $this->js('window.location.reload()');
        }
        $this->waiting = $state === LocationAnalysisService::PREPARING;

        return view('livewire.location-analysis-status', [
            'state' => $state,
            'canManage' => $canManage,
            'connectUrl' => $location->isGoogleConnected() ? null
                : ConnectGoogleBusiness::getUrl(['location' => $location->getKey()], tenant: Filament::getTenant()),
        ]);
    }

    /** A failure is logged and never replaces the page the customer is reading. */
    private function attempt(Closure $work): mixed
    {
        try {
            return $work();
        } catch (Throwable $exception) {
            report($exception);

            return null;
        }
    }

    private function location(): Location
    {
        $location = Filament::getTenant()?->locations()->findOrFail($this->locationId);
        abort_unless($location !== null && app(LocationAccessService::class)->canAccess(auth()->user(), $location), 403);

        return $location;
    }
}
