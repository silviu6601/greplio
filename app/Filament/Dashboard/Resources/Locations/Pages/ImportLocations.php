<?php

namespace App\Filament\Dashboard\Resources\Locations\Pages;

use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\Locations\LocationResource;
use App\Filament\Dashboard\Support\HasPageHelp;
use App\Services\Greplio\GoLive\GreplioBulkLocationImportService;
use App\Services\TenantPermissionService;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\Page;
use Illuminate\Contracts\Support\Htmlable;

/**
 * Step 24H.2 — bulk location import now lives where customers add locations.
 *
 * Reuses the canonical GreplioBulkLocationImportService (preview + import).
 * No new import implementation, no schema change.
 */
class ImportLocations extends Page
{
    use HasPageHelp;

    protected string $pageHelpKey = 'locations';

    protected static string $resource = LocationResource::class;

    protected string $view = 'filament.dashboard.resources.locations.pages.import-locations';

    public string $csvContent = '';

    /** @var array<string, mixed>|null */
    public ?array $importPreview = null;

    /** @var array<string, mixed>|null */
    public ?array $importResult = null;

    public function getTitle(): string
    {
        return __('Import locations');
    }

    public function getSubheading(): string|Htmlable|null
    {
        return $this->subheadingWithHelp(__('Add several locations at once from a CSV file, then review them like any other location.'));
    }

    public function previewImport(): void
    {
        $tenant = Filament::getTenant();
        $user = auth()->user();

        if ($tenant === null || $user === null) {
            return;
        }

        $this->importPreview = app(GreplioBulkLocationImportService::class)->preview($tenant, $this->csvContent, $user);
        $this->importResult = null;
    }

    public function importLocations(): void
    {
        $tenant = Filament::getTenant();
        $user = auth()->user();

        if ($tenant === null || $user === null) {
            return;
        }

        if ($this->importPreview === null) {
            Notification::make()
                ->title(__('Preview the import first'))
                ->danger()
                ->send();

            return;
        }

        $this->importResult = app(GreplioBulkLocationImportService::class)->import($tenant, $this->csvContent, $user);
        $this->importPreview = null;
        $this->csvContent = '';

        Notification::make()
            ->title(__('Locations imported'))
            ->success()
            ->send();
    }

    public static function canAccess(array $parameters = []): bool
    {
        $tenant = Filament::getTenant();
        $user = auth()->user();

        if ($tenant === null || $user === null || ! $user->canAccessTenant($tenant)) {
            return false;
        }

        return app(TenantPermissionService::class)->tenantUserHasPermissionTo(
            $tenant,
            $user,
            TenancyPermissionConstants::PERMISSION_CREATE_LOCATIONS,
        );
    }
}
