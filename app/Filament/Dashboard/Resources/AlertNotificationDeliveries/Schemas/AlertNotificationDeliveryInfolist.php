<?php

namespace App\Filament\Dashboard\Resources\AlertNotificationDeliveries\Schemas;

use App\Constants\AlertNotificationChannel;
use App\Constants\AlertNotificationDeliveryStatus;
use App\Constants\GreplioAlertSeverity;
use App\Constants\GreplioAlertType;
use App\Models\AlertNotificationDelivery;
use Filament\Infolists\Components\IconEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class AlertNotificationDeliveryInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make(__('Notification'))
                    ->schema([
                        TextEntry::make('alert.title')
                            ->label(__('Title'))
                            ->columnSpanFull(),
                        TextEntry::make('alert.message')
                            ->label(__('Message'))
                            ->placeholder('-')
                            ->columnSpanFull(),
                        TextEntry::make('alert.alert_type')
                            ->label(__('Event Type'))
                            ->badge()
                            ->formatStateUsing(fn (?string $state): string => $state === null ? '-' : (GreplioAlertType::options()[$state] ?? str($state)->headline()->toString())),
                        TextEntry::make('channel')
                            ->label(__('Channel'))
                            ->badge()
                            ->formatStateUsing(fn (string $state): string => AlertNotificationChannel::options()[$state] ?? str($state)->headline()->toString()),
                        TextEntry::make('status')
                            ->label(__('Status'))
                            ->badge()
                            ->formatStateUsing(fn (string $state): string => AlertNotificationDeliveryStatus::options()[$state] ?? str($state)->headline()->toString()),
                        TextEntry::make('alert.severity')
                            ->label(__('Severity'))
                            ->badge()
                            ->formatStateUsing(fn (?string $state): string => $state === null ? '-' : (GreplioAlertSeverity::options()[$state] ?? str($state)->headline()->toString())),
                        TextEntry::make('alert.location.name')
                            ->label(__('Location'))
                            ->placeholder('-'),
                        TextEntry::make('user.name')
                            ->label(__('User'))
                            ->placeholder(__('Tenant-wide')),
                        TextEntry::make('related_record')
                            ->label(__('Related Record'))
                            ->state(fn (AlertNotificationDelivery $record): string => collect([
                                $record->alert?->review_id ? 'review:'.$record->alert->review_id : null,
                                $record->alert?->reputation_task_id ? 'task:'.$record->alert->reputation_task_id : null,
                                $record->alert?->review_risk_alert_id ? 'risk:'.$record->alert->review_risk_alert_id : null,
                            ])->filter()->first() ?? '-'),
                        TextEntry::make('reason')
                            ->label(__('Skipped / Failed Reason'))
                            ->state(fn (AlertNotificationDelivery $record): ?string => $record->metadata['reason'] ?? $record->error_message)
                            ->placeholder('-')
                            ->columnSpanFull(),
                        TextEntry::make('created_at')
                            ->label(__('Created At'))
                            ->dateTime(config('app.datetime_format')),
                        IconEntry::make('read_at')
                            ->label(__('Read'))
                            ->boolean()
                            ->state(fn ($record): bool => $record->read_at !== null),
                        TextEntry::make('read_at')
                            ->label(__('Read At'))
                            ->dateTime(config('app.datetime_format'))
                            ->placeholder('-'),
                    ])
                    ->columns(3)
                    ->columnSpanFull(),
            ]);
    }
}
