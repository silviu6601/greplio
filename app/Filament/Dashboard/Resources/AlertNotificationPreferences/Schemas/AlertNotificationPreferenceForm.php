<?php

namespace App\Filament\Dashboard\Resources\AlertNotificationPreferences\Schemas;

use App\Filament\Dashboard\Resources\AlertNotificationPreferences\AlertNotificationPreferenceResource;
use Filament\Forms\Components\Select;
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
                    ->description(__('One rule: who, which kind of notification, and on which channel. Most customers only need the category toggles on the Notifications page.'))
                    ->schema([
                        Grid::make(2)
                            ->schema([
                                Select::make('user_id')
                                    ->label(__('Team Member'))
                                    ->options(fn (): array => AlertNotificationPreferenceResource::userOptions())
                                    ->searchable()
                                    ->placeholder(fn (): string => AlertNotificationPreferenceResource::canManageTeamPreferences() ? __('Tenant default') : __('My preferences'))
                                    ->visible(fn (): bool => AlertNotificationPreferenceResource::canManageTeamPreferences()),
                                Select::make('channel')
                                    ->label(__('Channel'))
                                    ->options(AlertNotificationPreferenceResource::selectableChannelOptions())
                                    ->required(),
                                Select::make('alert_type')
                                    ->label(__('Notification'))
                                    ->options(AlertNotificationPreferenceResource::eventOptions())
                                    ->searchable()
                                    ->required(),
                                Toggle::make('enabled')
                                    ->label(__('Enabled'))
                                    ->default(false),
                            ]),
                    ])
                    ->columnSpanFull(),
            ]);
    }
}
