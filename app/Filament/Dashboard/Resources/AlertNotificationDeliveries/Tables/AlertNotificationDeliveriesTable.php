<?php

namespace App\Filament\Dashboard\Resources\AlertNotificationDeliveries\Tables;

use App\Constants\GreplioAlertSeverity;
use App\Constants\GreplioAlertType;
use App\Filament\Dashboard\Resources\GreplioAlerts\GreplioAlertResource;
use App\Models\AlertNotificationDelivery;
use App\Services\Greplio\InAppNotificationService;
use Filament\Actions\Action;
use Filament\Actions\ViewAction;
use Filament\Facades\Filament;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class AlertNotificationDeliveriesTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                IconColumn::make('read_at')
                    ->label(__('Read'))
                    ->boolean()
                    ->state(fn (AlertNotificationDelivery $record): bool => $record->read_at !== null),
                TextColumn::make('alert.title')
                    ->label(__('Title'))
                    ->searchable()
                    ->limit(50),
                TextColumn::make('alert.message')
                    ->label(__('Message'))
                    ->limit(70)
                    ->placeholder('-'),
                TextColumn::make('alert.alert_type')
                    ->label(__('Type'))
                    ->badge()
                    ->formatStateUsing(fn (?string $state): string => $state === null ? '-' : (GreplioAlertType::options()[$state] ?? str($state)->headline()->toString()))
                    ->sortable(),
                TextColumn::make('alert.severity')
                    ->label(__('Severity'))
                    ->badge()
                    ->formatStateUsing(fn (?string $state): string => $state === null ? '-' : (GreplioAlertSeverity::options()[$state] ?? str($state)->headline()->toString()))
                    ->sortable(),
                TextColumn::make('alert.location.name')
                    ->label(__('Location'))
                    ->placeholder('-')
                    ->searchable(),
                TextColumn::make('created_at')
                    ->label(__('Created At'))
                    ->dateTime(config('app.datetime_format'))
                    ->sortable(),
            ])
            ->filters([
                Filter::make('unread')
                    ->label(__('Unread'))
                    ->query(fn (Builder $query): Builder => $query->whereNull('read_at')),
            ])
            ->recordActions([
                ViewAction::make(),
                Action::make('markRead')
                    ->label(__('Mark Read'))
                    ->visible(fn (AlertNotificationDelivery $record): bool => $record->read_at === null)
                    ->action(fn (AlertNotificationDelivery $record, InAppNotificationService $service) => $service->markRead(Filament::getTenant(), auth()->user(), $record)),
                Action::make('markUnread')
                    ->label(__('Mark Unread'))
                    ->visible(fn (AlertNotificationDelivery $record): bool => $record->read_at !== null)
                    ->action(fn (AlertNotificationDelivery $record, InAppNotificationService $service) => $service->markUnread(Filament::getTenant(), auth()->user(), $record)),
                Action::make('dismiss')
                    ->label(__('Dismiss'))
                    ->visible(fn (AlertNotificationDelivery $record): bool => $record->dismissed_at === null)
                    ->action(fn (AlertNotificationDelivery $record, InAppNotificationService $service) => $service->dismiss(Filament::getTenant(), auth()->user(), $record)),
                Action::make('openAlert')
                    ->label(__('Open Alert'))
                    ->url(fn (AlertNotificationDelivery $record): string => GreplioAlertResource::getUrl('view', [
                        'record' => $record->greplio_alert_id,
                    ], true, 'dashboard', tenant: Filament::getTenant())),
            ])
            ->defaultSort('created_at', 'desc');
    }
}
