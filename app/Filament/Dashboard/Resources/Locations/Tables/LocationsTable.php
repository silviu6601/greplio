<?php

namespace App\Filament\Dashboard\Resources\Locations\Tables;

use App\Constants\LocationStatus;
use App\Models\Location;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Facades\Filament;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;

class LocationsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')
                    ->label(__('Name'))
                    ->searchable()
                    ->sortable(),
                TextColumn::make('city')
                    ->label(__('City'))
                    ->searchable()
                    ->sortable(),
                TextColumn::make('region')
                    ->label(__('Region'))
                    ->searchable()
                    ->sortable(),
                TextColumn::make('status')
                    ->label(__('Status'))
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => __(str($state)->headline()->toString())),
                TextColumn::make('updated_at')
                    ->label(__('Updated At'))
                    ->dateTime(config('app.datetime_format'))
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->label(__('Status'))
                    ->options([
                        LocationStatus::ACTIVE => __('Active'),
                        LocationStatus::INACTIVE => __('Inactive'),
                        LocationStatus::ARCHIVED => __('Archived'),
                    ]),
                SelectFilter::make('region')
                    ->label(__('Region'))
                    ->options(fn () => Location::query()
                        ->where('tenant_id', Filament::getTenant()->id)
                        ->whereNotNull('region')
                        ->distinct()
                        ->pluck('region', 'region')
                        ->toArray()),
            ])
            ->recordActions([
                EditAction::make(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                ]),
            ]);
    }
}
