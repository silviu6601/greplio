<?php

namespace App\Filament\Dashboard\Resources\Locations\Tables;

use App\Constants\LocationStatus;
use App\Models\Location;
use App\Services\Greplio\LocationScorecardService;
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
                TextColumn::make('scorecard_score')
                    ->label(__('Location Score'))
                    ->state(fn (Location $record, LocationScorecardService $service): int => $service->scorecardForLocation($record)['score'])
                    ->badge()
                    ->sortable(false),
                TextColumn::make('scorecard_risk_level')
                    ->label(__('Risk Level'))
                    ->state(fn (Location $record, LocationScorecardService $service): string => $service->scorecardForLocation($record)['risk_level'])
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => __(str($state)->headline()->toString()))
                    ->sortable(false),
                TextColumn::make('scorecard_average_rating')
                    ->label(__('Avg Rating'))
                    ->state(fn (Location $record, LocationScorecardService $service): string => number_format($service->scorecardForLocation($record)['metrics']['average_rating'], 2))
                    ->sortable(false),
                TextColumn::make('scorecard_unanswered_reviews')
                    ->label(__('Unanswered'))
                    ->state(fn (Location $record, LocationScorecardService $service): int => $service->scorecardForLocation($record)['metrics']['unanswered_reviews'])
                    ->sortable(false),
                TextColumn::make('scorecard_open_risk_alerts')
                    ->label(__('Open Alerts'))
                    ->state(fn (Location $record, LocationScorecardService $service): int => $service->scorecardForLocation($record)['metrics']['open_risk_alerts'])
                    ->sortable(false),
                TextColumn::make('scorecard_reply_drafts_needing_approval')
                    ->label(__('Drafts Need Approval'))
                    ->state(fn (Location $record, LocationScorecardService $service): int => $service->scorecardForLocation($record)['metrics']['reply_drafts_needing_approval'])
                    ->sortable(false),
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
