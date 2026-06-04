<?php

namespace App\Filament\Dashboard\Resources\AlertNotificationPreferences\Tables;

use App\Constants\AlertNotificationChannel;
use App\Constants\GreplioAlertType;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;

class AlertNotificationPreferencesTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('user.name')
                    ->label(__('User'))
                    ->placeholder(__('Tenant default'))
                    ->searchable()
                    ->sortable(),
                TextColumn::make('channel')
                    ->label(__('Channel'))
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => AlertNotificationChannel::options()[$state] ?? str($state)->headline()->toString())
                    ->sortable(),
                TextColumn::make('alert_type')
                    ->label(__('Alert Type'))
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => GreplioAlertType::options()[$state] ?? str($state)->headline()->toString())
                    ->sortable(),
                IconColumn::make('enabled')
                    ->label(__('Enabled'))
                    ->boolean(),
                TextColumn::make('redacted_destination')
                    ->label(__('Destination'))
                    ->placeholder('-'),
            ])
            ->filters([
                SelectFilter::make('channel')
                    ->label(__('Channel'))
                    ->options(AlertNotificationChannel::options()),
                SelectFilter::make('alert_type')
                    ->label(__('Alert Type'))
                    ->options(GreplioAlertType::options()),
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
