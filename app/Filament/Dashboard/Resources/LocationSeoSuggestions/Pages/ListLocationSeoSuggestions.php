<?php

namespace App\Filament\Dashboard\Resources\LocationSeoSuggestions\Pages;

use App\Filament\Dashboard\Resources\LocationSeoSuggestions\LocationSeoSuggestionResource;
use App\Filament\Dashboard\Resources\LocationSeoSuggestions\Widgets\LocationSeoActionQueueSummary;
use App\Filament\Dashboard\Support\HasPageHelp;
use App\Filament\Dashboard\Support\HasGoogleContentSubNavigation;
use App\Services\Greplio\LocationSeoSuggestionAuditExportService;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\Log;

class ListLocationSeoSuggestions extends ListRecords
{
    use HasPageHelp;
    use HasGoogleContentSubNavigation;

    protected string $pageHelpKey = 'location_seo_suggestions';

    protected static string $resource = LocationSeoSuggestionResource::class;

    public function getSubheading(): string|Htmlable|null
    {
        return $this->subheadingWithHelp(__('Useful content and profile improvements Greplio found for your locations.'));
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
            ...$this->googleContentSubNavigation('suggestions'),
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
