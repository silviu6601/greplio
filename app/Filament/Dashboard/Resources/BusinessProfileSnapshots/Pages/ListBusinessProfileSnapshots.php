<?php

namespace App\Filament\Dashboard\Resources\BusinessProfileSnapshots\Pages;

use App\Filament\Dashboard\Resources\BusinessProfileSnapshots\BusinessProfileSnapshotResource;
use App\Filament\Dashboard\Support\LocationScopedDashboardResource;
use App\Services\Greplio\DataForSeoDiagnosticsLogger;
use App\Services\Greplio\DataForSeoLocationSyncDispatchService;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Support\Arr;
use InvalidArgumentException;
use Throwable;

class ListBusinessProfileSnapshots extends ListRecords
{
    protected static string $resource = BusinessProfileSnapshotResource::class;

    public function getSubheading(): ?string
    {
        return __('View the latest public Google profile data Greplio uses for ratings, review totals, and monitoring status.');
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('syncBusinessProfileNow')
                ->label(__('Refresh Google profile data'))
                ->schema([
                    Select::make('location_id')
                        ->label(__('Location'))
                        ->options(fn (): array => LocationScopedDashboardResource::locationOptions())
                        ->searchable()
                        ->required(),
                ])
                ->action(function (array $data, DataForSeoLocationSyncDispatchService $syncDispatchService): void {
                    $location = LocationScopedDashboardResource::locations()->findOrFail($data['location_id']);

                    try {
                        $syncDispatchService->dispatchBusinessProfileSync(Filament::getTenant(), $location);
                    } catch (InvalidArgumentException $exception) {
                        Notification::make()
                            ->warning()
                            ->title(__('Sync not queued'))
                            ->body($exception->getMessage())
                            ->send();

                        return;
                    } catch (Throwable $exception) {
                        app(DataForSeoDiagnosticsLogger::class)->warning('dataforseo.business_profile.dispatch_exception', [
                            'tenant_id' => Filament::getTenant()?->id,
                            'location_id' => $location->id,
                            'exception_class' => $exception::class,
                            'message' => $exception->getMessage(),
                        ]);

                        Notification::make()
                            ->warning()
                            ->title(__('Sync not queued'))
                            ->body($this->safeExceptionMessage($exception))
                            ->send();

                        return;
                    }

                    Notification::make()
                        ->success()
                        ->title(__('Google profile data refresh queued'))
                        ->send();
                }),
        ];
    }

    private function safeExceptionMessage(Throwable $exception): string
    {
        $message = $exception->getMessage();

        foreach ($this->configuredSecretValues() as $secretValue) {
            $message = str_replace($secretValue, '[redacted]', $message);
        }

        return blank($message)
            ? __('Google profile data refresh could not be queued. Check the location and try again.')
            : $message;
    }

    /**
     * @return array<int, string>
     */
    private function configuredSecretValues(): array
    {
        return collect(Arr::dot(config('services')))
            ->filter(fn (mixed $value, string $key): bool => is_string($value)
                && filled($value)
                && strlen($value) >= 4
                && str($key)->contains(['key', 'secret', 'password', 'token', 'login']))
            ->values()
            ->all();
    }
}
