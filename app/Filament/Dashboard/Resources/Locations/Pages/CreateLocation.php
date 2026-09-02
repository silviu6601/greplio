<?php

namespace App\Filament\Dashboard\Resources\Locations\Pages;

use App\Constants\GreplioVisual;
use App\Constants\LocationStatus;
use App\Filament\Dashboard\Resources\Locations\LocationResource;
use App\Jobs\Greplio\BootstrapLocationMonitoringJob;
use App\Services\Greplio\Billing\LocationEntitlementService;
use App\Services\Greplio\GoogleMediaLibraryService;
use Filament\Facades\Filament;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Support\Str;

class CreateLocation extends CreateRecord
{
    protected static string $resource = LocationResource::class;

    /**
     * @return array<string, string>
     */
    public function getBreadcrumbs(): array
    {
        return [
            LocationResource::getUrl('index') => __('Locations'),
            LocationResource::getUrl('add-from-google') => __('Add Location'),
            __('Add manually'),
        ];
    }

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $status = $data['status'] ?? LocationStatus::ACTIVE;

        if ($status === LocationStatus::ACTIVE) {
            app(LocationEntitlementService::class)->ensureCanAddMonitoredLocation(
                Filament::getTenant(),
                auth()->user(),
            );
        }

        $data['uuid'] = (string) Str::uuid();
        $data['tenant_id'] = Filament::getTenant()->id;

        return $data;
    }

    protected function afterCreate(): void
    {
        $service = app(GoogleMediaLibraryService::class);
        foreach ($this->record->getMedia(GreplioVisual::COLLECTION_LOCATION_IMAGES) as $media) {
            $service->annotateExisting($media, GreplioVisual::MEDIA_GENERAL);
        }

        BootstrapLocationMonitoringJob::dispatch($this->record->tenant_id, $this->record->id);
    }
}
