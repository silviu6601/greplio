<?php

namespace App\Filament\Dashboard\Resources\Locations\Pages;

use App\Filament\Dashboard\Resources\Locations\LocationResource;
use App\Services\Greplio\DataForSeoConnectionCheckService;
use App\Services\Greplio\LocationOnboardingService;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Grid;
use Illuminate\Support\HtmlString;

class ListLocations extends ListRecords
{
    protected static string $resource = LocationResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('checkDataForSeoConnection')
                ->label(__('Check DataForSEO Connection'))
                ->icon('heroicon-o-signal')
                ->action(function (DataForSeoConnectionCheckService $connectionCheckService): void {
                    $result = $connectionCheckService->check();
                    $notification = Notification::make();

                    ($result['ok'] ? $notification->success() : $notification->warning())
                        ->title($result['title'])
                        ->body($result['message'])
                        ->send();
                }),
            Action::make('addLocationFromGoogle')
                ->label(__('Add Location from Google'))
                ->extraAttributes(fn (): array => [
                    'data-google-maps-browser-key' => (string) config('services.google.maps_browser_key'),
                ])
                ->schema([
                    Placeholder::make('google_maps_browser_key')
                        ->label(__('Google Maps Browser Key'))
                        ->content(fn (): HtmlString => new HtmlString(e((string) config('services.google.maps_browser_key')))),
                    Grid::make(2)
                        ->schema([
                            TextInput::make('place_id')
                                ->label(__('Place ID'))
                                ->required()
                                ->maxLength(255),
                            TextInput::make('name')
                                ->label(__('Business Name'))
                                ->required()
                                ->maxLength(255),
                            TextInput::make('formatted_address')
                                ->label(__('Formatted Address'))
                                ->columnSpanFull()
                                ->maxLength(255),
                            TextInput::make('phone')
                                ->label(__('Phone'))
                                ->tel()
                                ->maxLength(255),
                            TextInput::make('website')
                                ->label(__('Website'))
                                ->url()
                                ->maxLength(255),
                            TextInput::make('latitude')
                                ->label(__('Latitude'))
                                ->numeric(),
                            TextInput::make('longitude')
                                ->label(__('Longitude'))
                                ->numeric(),
                            TextInput::make('google_maps_url')
                                ->label(__('Google Maps URL'))
                                ->url()
                                ->columnSpanFull(),
                            Toggle::make('update_existing')
                                ->label(__('Update existing location with this place ID'))
                                ->default(false)
                                ->columnSpanFull(),
                        ]),
                ])
                ->action(function (array $data, LocationOnboardingService $locationOnboardingService): void {
                    $location = $locationOnboardingService->createOrUpdateFromGooglePlace(
                        Filament::getTenant(),
                        [
                            'place_id' => $data['place_id'] ?? null,
                            'name' => $data['name'] ?? null,
                            'formatted_address' => $data['formatted_address'] ?? null,
                            'formatted_phone_number' => $data['phone'] ?? null,
                            'website' => $data['website'] ?? null,
                            'geometry' => [
                                'location' => [
                                    'lat' => $data['latitude'] ?? null,
                                    'lng' => $data['longitude'] ?? null,
                                ],
                            ],
                            'url' => $data['google_maps_url'] ?? null,
                        ],
                        updateExisting: (bool) ($data['update_existing'] ?? false),
                    );

                    Notification::make()
                        ->success()
                        ->title(__('Google location saved'))
                        ->body($location->name)
                        ->send();
                })
                ->visible(fn (): bool => LocationResource::canCreate()),
            CreateAction::make(),
        ];
    }
}
