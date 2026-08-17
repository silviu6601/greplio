<?php

namespace App\Filament\Dashboard\Resources\SocialDestinations\Tables;

use App\Constants\SocialWorkspaceRole;
use App\Jobs\Greplio\ReconcileSocialWorkspaceJob;
use App\Models\Location;
use App\Models\SocialConnection;
use App\Models\SocialDestination;
use App\Models\SocialWorkspace;
use App\Models\Tenant;
use App\Services\Greplio\BundleSocial\SocialConnectionService;
use App\Services\Greplio\BundleSocial\SocialRoutingException;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class SocialDestinationsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('provider')
                    ->label(__('Platform'))
                    ->badge()
                    ->sortable(),
                TextColumn::make('name')
                    ->label(__('Provider Destination'))
                    ->searchable()
                    ->sortable(),
                TextColumn::make('address')
                    ->label(__('Address'))
                    ->searchable()
                    ->wrap(),
                TextColumn::make('connection.workspace.location.name')
                    ->label(__('Provider Workspace Location'))
                    ->searchable()
                    ->sortable(),
                TextColumn::make('connection.status')
                    ->label(__('Connection'))
                    ->badge()
                    ->sortable(),
                TextColumn::make('last_seen_at')
                    ->label(__('Last Seen'))
                    ->dateTime(config('app.datetime_format'))
                    ->sortable(),
            ])
            ->recordActions([
                Action::make('mapToLocation')
                    ->label(__('Map to Location'))
                    ->icon('heroicon-o-map-pin')
                    ->schema([
                        Select::make('location_id')
                            ->label(__('Greplio Location'))
                            ->options(function (): array {
                                $tenant = Tenant::query()->findOrFail(Filament::getTenant()->getKey());

                                return $tenant->locations()
                                    ->where('status', 'active')
                                    ->orderBy('name')
                                    ->pluck('name', 'id')
                                    ->all();
                            })
                            ->required()
                            ->searchable(),
                    ])
                    ->action(function (SocialDestination $record, array $data, SocialConnectionService $service): void {
                        $location = Location::query()->findOrFail($data['location_id']);

                        try {
                            $existing = $record->locationDestinations()
                                ->where('location_id', $location->id)
                                ->where('provider', $record->provider)
                                ->where('role', SocialWorkspaceRole::PRIMARY)
                                ->first();

                            if ($existing !== null) {
                                $binding = $service->changeDestination($record, $location);
                            } else {
                                $binding = $service->mapDestination($record, $location);
                                $service->verifyBinding($binding);
                            }

                            Notification::make()
                                ->title($existing !== null ? __('Business Profile changed and verified.') : __('Destination mapped and verified.'))
                                ->success()
                                ->send();
                        } catch (SocialRoutingException $exception) {
                            Notification::make()
                                ->title(__('Mapping requires attention.'))
                                ->body($exception->getMessage())
                                ->warning()
                                ->send();
                        }
                    }),
                Action::make('verifyBinding')
                    ->label(__('Verify Destination'))
                    ->icon('heroicon-o-shield-check')
                    ->visible(fn (SocialDestination $record): bool => $record->locationDestinations()
                        ->where('provider', $record->provider)
                        ->where('role', SocialWorkspaceRole::PRIMARY)
                        ->exists())
                    ->action(function (SocialDestination $record, SocialConnectionService $service): void {
                        $binding = $record->locationDestinations()
                            ->where('provider', $record->provider)
                            ->where('role', SocialWorkspaceRole::PRIMARY)
                            ->firstOrFail();

                        $service->verifyBinding($binding);

                        Notification::make()
                            ->title(__('Destination verified.'))
                            ->success()
                            ->send();
                    }),
                Action::make('refreshConnection')
                    ->label(__('Refresh Provider Truth'))
                    ->icon('heroicon-o-arrow-path')
                    ->action(function (SocialDestination $record): void {
                        $connection = SocialConnection::query()->findOrFail($record->social_connection_id);
                        $workspace = SocialWorkspace::query()
                            ->findOrFail($connection->social_workspace_id);

                        dispatch(new ReconcileSocialWorkspaceJob($workspace));

                        Notification::make()
                            ->title(__('Provider refresh queued.'))
                            ->success()
                            ->send();
                    }),
                Action::make('disconnectConnection')
                    ->label(__('Disconnect Provider'))
                    ->icon('heroicon-o-x-circle')
                    ->color('danger')
                    ->requiresConfirmation()
                    ->action(function (SocialDestination $record, SocialConnectionService $service): void {
                        $connection = SocialConnection::query()
                            ->findOrFail($record->social_connection_id);

                        try {
                            $service->disconnect($connection);

                            Notification::make()
                                ->title(__('Provider disconnected.'))
                                ->success()
                                ->send();
                        } catch (SocialRoutingException $exception) {
                            Notification::make()
                                ->title(__('Disconnect requires attention.'))
                                ->body($exception->getMessage())
                                ->warning()
                                ->send();
                        }
                    }),
            ]);
    }
}
