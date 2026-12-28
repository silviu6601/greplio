<?php

namespace App\Filament\Dashboard\Pages\Location;

use App\Filament\Dashboard\Pages\ProfileOptimization;
use App\Services\ProfileOptimization\ProfileOpportunityService;
use Illuminate\Support\Collection;

/** One part of the profile. Editing, approval and publishing are the profile manager's own. */
abstract class ProfileAreaPage extends ProfileOptimization
{
    /** @var array<int, string> */
    protected const AREAS_SHOWN = [];

    protected string $view = 'filament.dashboard.location.profile-area';

    public function getHeading(): ?string
    {
        return $this->getTitle();
    }

    public function cards(): Collection
    {
        return parent::cards()->whereIn('key', static::AREAS_SHOWN)->values();
    }

    public function questions(): Collection
    {
        return parent::questions()->whereIn('area', static::AREAS_SHOWN)->values();
    }

    /** @return array<string, mixed> what the latest Google read returned */
    protected function profile(): array
    {
        return (array) app(ProfileOpportunityService::class)->snapshot($this->selectedLocation())?->normalized;
    }
}
