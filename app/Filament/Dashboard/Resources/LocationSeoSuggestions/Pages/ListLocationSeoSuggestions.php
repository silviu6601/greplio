<?php

namespace App\Filament\Dashboard\Resources\LocationSeoSuggestions\Pages;

use App\Filament\Dashboard\Resources\LocationSeoSuggestions\LocationSeoSuggestionResource;
use App\Filament\Dashboard\Resources\LocationSeoSuggestions\Widgets\LocationSeoActionQueueSummary;
use App\Filament\Dashboard\Support\HasPageHelp;
use App\Models\Location;
use App\Services\Greplio\Access\LocationAccessService;
use App\Services\Greplio\LocationSeoSuggestionAuditExportService;
use App\Services\Greplio\LocationSeoSuggestionService;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\Log;

class ListLocationSeoSuggestions extends ListRecords
{
    use HasPageHelp;

    protected string $pageHelpKey = 'location_seo_suggestions';

    protected static string $resource = LocationSeoSuggestionResource::class;

    public function getSubheading(): string|Htmlable|null
    {
        return $this->subheadingWithHelp(__('Useful content and Google profile opportunities Greplio found for your locations.'));
    }

    protected function getHeaderWidgets(): array
    {
        return [
            LocationSeoActionQueueSummary::class,
        ];
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('refreshSuggestions')
                ->label(__('Refresh suggestions'))
                ->icon('heroicon-o-arrow-path')
                ->requiresConfirmation()
                ->modalHeading(__('Refresh suggestions?'))
                ->modalDescription(__('Greplio will look for fresh content and profile opportunities for your locations. This reuses the existing suggestion engine and never creates duplicate customer suggestions.'))
                ->action(function (LocationSeoSuggestionService $service): void {
                    $tenant = Filament::getTenant();
                    $user = auth()->user();

                    if ($tenant === null || $user === null) {
                        Notification::make()->danger()->title(__('No tenant selected.'))->send();

                        return;
                    }

                    $locations = Location::query()
                        ->where('tenant_id', $tenant->id)
                        ->whereIn('id', app(LocationAccessService::class)->accessibleLocationIds($user, $tenant))
                        ->get();

                    $created = 0;
                    $updated = 0;

                    foreach ($locations as $location) {
                        $result = $service->generateForLocation($location, [
                            'provider' => 'rule_based',
                            'trigger' => 'customer_refresh',
                        ]);
                        $created += (int) ($result['created'] ?? 0);
                        $updated += (int) ($result['updated'] ?? 0);
                    }

                    Notification::make()
                        ->success()
                        ->title(__('Suggestions refreshed.'))
                        ->body(__('Fresh content and profile opportunities are now at the top of the queue.'))
                        ->send();
                }),
            Action::make('exportQualityAudit')
                ->label(__('Export Quality Audit ZIP'))
                ->icon('heroicon-o-arrow-down-tray')
                ->color('gray')
                ->action(function (LocationSeoSuggestionAuditExportService $service): void {
                    $tenantId = Filament::getTenant()?->id;

                    if ($tenantId === null) {
                        Notification::make()->danger()->title(__('No tenant selected.'))->send();

                        return;
                    }

                    try {
                        $path = $service->export(
                            $this->getFilteredTableQuery()->with(['location'])->get(),
                            $tenantId,
                            storage_path('app/greplio/exports'),
                            ['active_only' => true, 'source' => 'filament_header_action']
                        );

                        Notification::make()
                            ->success()
                            ->title(__('Audit ZIP created.'))
                            ->body(__('Path: :path', ['path' => $path]))
                            ->send();
                    } catch (\Throwable $e) {
                        Log::error('Location SEO audit export failed.', ['error' => $e->getMessage()]);
                        Notification::make()->danger()->title(__('Export failed.'))->body($e->getMessage())->send();
                    }
                }),
        ];
    }
}
