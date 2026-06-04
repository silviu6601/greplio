<?php

namespace App\Filament\Dashboard\Resources\GreplioAlerts\Tables;

use App\Constants\GreplioAlertSeverity;
use App\Constants\GreplioAlertStatus;
use App\Constants\GreplioAlertType;
use App\Models\GreplioAlert;
use App\Models\Location;
use App\Services\Greplio\GreplioAlertService;
use Filament\Actions\Action;
use Filament\Actions\ViewAction;
use Filament\Facades\Filament;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;

class GreplioAlertsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('location.name')
                    ->label(__('Location'))
                    ->placeholder('-')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('alert_type')
                    ->label(__('Type'))
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => GreplioAlertType::options()[$state] ?? str($state)->headline()->toString())
                    ->sortable(),
                TextColumn::make('title')
                    ->label(__('Title'))
                    ->searchable()
                    ->limit(60),
                TextColumn::make('status')
                    ->label(__('Status'))
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => GreplioAlertStatus::options()[$state] ?? str($state)->headline()->toString())
                    ->sortable(),
                TextColumn::make('severity')
                    ->label(__('Severity'))
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => GreplioAlertSeverity::options()[$state] ?? str($state)->headline()->toString())
                    ->sortable(),
                TextColumn::make('created_at')
                    ->label(__('Created At'))
                    ->dateTime(config('app.datetime_format'))
                    ->sortable(),
            ])
            ->filters([
                SelectFilter::make('alert_type')
                    ->label(__('Type'))
                    ->options(GreplioAlertType::options()),
                SelectFilter::make('status')
                    ->label(__('Status'))
                    ->options(GreplioAlertStatus::options()),
                SelectFilter::make('location_id')
                    ->label(__('Location'))
                    ->options(fn (): array => Location::query()
                        ->where('tenant_id', Filament::getTenant()->id)
                        ->orderBy('name')
                        ->pluck('name', 'id')
                        ->toArray()),
                SelectFilter::make('severity')
                    ->label(__('Severity'))
                    ->options(GreplioAlertSeverity::options()),
            ])
            ->recordActions([
                ViewAction::make(),
                Action::make('acknowledge')
                    ->label(__('Acknowledge'))
                    ->visible(fn (GreplioAlert $record): bool => $record->status === GreplioAlertStatus::PENDING)
                    ->action(fn (GreplioAlert $record, GreplioAlertService $service) => $service->acknowledge(Filament::getTenant(), $record)),
                Action::make('resolve')
                    ->label(__('Resolve'))
                    ->visible(fn (GreplioAlert $record): bool => $record->status !== GreplioAlertStatus::RESOLVED)
                    ->action(fn (GreplioAlert $record, GreplioAlertService $service) => $service->resolve(Filament::getTenant(), $record)),
                Action::make('dismiss')
                    ->label(__('Dismiss'))
                    ->visible(fn (GreplioAlert $record): bool => $record->status !== GreplioAlertStatus::DISMISSED)
                    ->action(fn (GreplioAlert $record, GreplioAlertService $service) => $service->dismiss(Filament::getTenant(), $record)),
            ])
            ->defaultSort('created_at', 'desc');
    }
}
