<?php

namespace App\Filament\Dashboard\Resources\AlertNotificationDeliveries\Schemas;

use App\Constants\GreplioAlertSeverity;
use App\Constants\GreplioAlertType;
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
                            ->label(__('Type'))
                            ->badge()
                            ->formatStateUsing(fn (?string $state): string => $state === null ? '-' : (GreplioAlertType::options()[$state] ?? str($state)->headline()->toString())),
                        TextEntry::make('alert.severity')
                            ->label(__('Severity'))
                            ->badge()
                            ->formatStateUsing(fn (?string $state): string => $state === null ? '-' : (GreplioAlertSeverity::options()[$state] ?? str($state)->headline()->toString())),
                        TextEntry::make('alert.location.name')
                            ->label(__('Location'))
                            ->placeholder('-'),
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
