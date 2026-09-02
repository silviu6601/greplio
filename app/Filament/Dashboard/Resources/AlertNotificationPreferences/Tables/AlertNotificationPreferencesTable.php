<?php

namespace App\Filament\Dashboard\Resources\AlertNotificationPreferences\Tables;

use App\Constants\AlertNotificationChannel;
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
                    ->label(__('User'))
                    ->placeholder(__('Tenant default'))
                    ->searchable()
                    ->sortable(),
                TextColumn::make('channel')
                    ->label(__('Channel'))
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => AlertNotificationPreferenceResource::channelOptions()[$state] ?? str($state)->headline()->toString())
                    ->sortable(),
                TextColumn::make('alert_type')
                    ->label(__('Event Type'))
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => AlertNotificationPreferenceResource::eventOptions()[$state] ?? str($state)->headline()->toString())
                    ->sortable(),
                IconColumn::make('enabled')
                    ->label(__('Enabled'))
                    ->boolean(),
                TextColumn::make('redacted_destination')
                    ->label(__('Destination'))
                    ->placeholder('-'),
                TextColumn::make('delivery_readiness')
                    ->label(__('Readiness'))
                    ->state(fn (AlertNotificationPreference $record): string => match ($record->channel) {
                        AlertNotificationChannel::EMAIL => AlertNotificationPreferenceResource::emailReadiness(),
                        AlertNotificationChannel::SMS => AlertNotificationPreferenceResource::smsReadiness().' · '.AlertNotificationPreferenceResource::userPhoneReadiness($record->user_id),
                        AlertNotificationChannel::NTFY => AlertNotificationPreferenceResource::ntfyReadiness($record->user_id),
                        AlertNotificationChannel::SLACK => AlertNotificationPreferenceResource::slackReadiness(),
                        AlertNotificationChannel::TEAMS => AlertNotificationPreferenceResource::teamsReadiness(),
                        default => __('In-app ready'),
                    })
                    ->badge()
                    ->color(fn (string $state): string => str_contains($state, 'missing') || str_contains($state, 'invalid') ? 'warning' : 'success'),
            ])
            ->filters([
                SelectFilter::make('channel')
                    ->label(__('Channel'))
                    ->options(AlertNotificationPreferenceResource::channelOptions()),
                SelectFilter::make('alert_type')
                    ->label(__('Event Type'))
                    ->options(AlertNotificationPreferenceResource::eventOptions()),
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
