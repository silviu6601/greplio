<?php

namespace App\Filament\Dashboard\Resources\AlertNotificationPreferences\Schemas;

use App\Constants\AlertNotificationChannel;
use App\Constants\GreplioAlertType;
use Filament\Facades\Filament;
use Filament\Forms\Components\KeyValue;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class AlertNotificationPreferenceForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make(__('Preference'))
                    ->description(__('External notification channels are recorded only and will not send until providers are configured. Avoid storing live secrets in placeholder destinations.'))
                    ->schema([
                        Grid::make(2)
                            ->schema([
                                Select::make('user_id')
                                    ->label(__('User Override'))
                                    ->options(fn (): array => Filament::getTenant()
                                        ->users()
                                        ->orderBy('name')
                                        ->pluck('name', 'users.id')
                                        ->toArray())
                                    ->searchable()
                                    ->placeholder(__('Tenant default')),
                                Select::make('channel')
                                    ->label(__('Channel'))
                                    ->options(AlertNotificationChannel::options())
                                    ->required(),
                                Select::make('alert_type')
                                    ->label(__('Alert Type'))
                                    ->options(GreplioAlertType::options())
                                    ->searchable()
                                    ->required(),
                                Toggle::make('enabled')
                                    ->label(__('Enabled'))
                                    ->default(false),
                                TextInput::make('destination')
                                    ->label(__('Destination Placeholder'))
                                    ->helperText(__('Stored for future providers. It is redacted in lists and delivery records.'))
                                    ->maxLength(2048)
                                    ->columnSpanFull(),
                                Placeholder::make('external_channels_notice')
                                    ->label(__('Delivery Status'))
                                    ->content(__('External channels currently use null drivers and do not send real messages.'))
                                    ->columnSpanFull(),
                                KeyValue::make('metadata')
                                    ->label(__('Metadata'))
                                    ->keyLabel(__('Key'))
                                    ->valueLabel(__('Value'))
                                    ->columnSpanFull(),
                            ]),
                    ])
                    ->columnSpanFull(),
            ]);
    }
}
