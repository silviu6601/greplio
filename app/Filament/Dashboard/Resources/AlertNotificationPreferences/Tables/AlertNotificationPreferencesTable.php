<?php

namespace App\Filament\Dashboard\Resources\AlertNotificationPreferences\Tables;

use App\Constants\CustomerNotificationCategory;
use App\Filament\Dashboard\Resources\AlertNotificationPreferences\AlertNotificationPreferenceResource;
use App\Models\AlertNotificationPreference;
use Filament\Actions\Action;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Notifications\Notification;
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
                    ->label(__('Who'))
                    ->placeholder(__('Workspace default'))
                    ->searchable()
                    ->sortable(),
                TextColumn::make('alert_type')
                    ->label(__('Notification'))
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => CustomerNotificationCategory::eventLabel($state))
                    ->sortable(),
                TextColumn::make('channel')
                    ->label(__('Channel'))
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => AlertNotificationPreferenceResource::channelOptions()[$state] ?? str($state)->headline()->toString())
                    ->sortable(),
                IconColumn::make('enabled')
                    ->label(__('Enabled'))
                    ->boolean(),
                TextColumn::make('updated_at')
                    ->label(__('Last changed'))
                    ->dateTime(config('app.datetime_format'))
                    ->placeholder('-')
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('channel')
                    ->label(__('Channel'))
                    ->options(AlertNotificationPreferenceResource::channelOptions()),
            ])
            ->recordActions([
                EditAction::make(),
                Action::make('reset')
                    ->label(__('Reset to defaults'))
                    ->requiresConfirmation()
                    ->action(function (AlertNotificationPreference $record): void {
                        $record->delete();

                        Notification::make()
                            ->title(__('Notification preference reset to defaults.'))
                            ->success()
                            ->send();
                    }),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                ]),
            ]);
    }
}
