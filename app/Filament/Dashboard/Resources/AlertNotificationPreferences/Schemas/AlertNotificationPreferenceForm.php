<?php

namespace App\Filament\Dashboard\Resources\AlertNotificationPreferences\Schemas;

use App\Constants\AlertNotificationChannel;
use App\Filament\Dashboard\Resources\AlertNotificationPreferences\AlertNotificationPreferenceResource;
use App\Services\Greplio\AlertNotificationPreferenceService;
use Filament\Facades\Filament;
use Filament\Forms\Components\KeyValue;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;

class AlertNotificationPreferenceForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make(__('Preference'))
                    ->description(__('Choose which Greplio notifications are delivered in-app, by email, SMS, Slack, or Teams. Mobile App alert types are managed from the Mobile App section above. Location assignment flags still control which locations route to you.'))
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
                                    ->label(__('Event Type'))
                                    ->options(AlertNotificationPreferenceResource::eventOptions())
                                    ->searchable()
                                    ->required(),
                                Toggle::make('enabled')
                                    ->label(__('Enabled'))
                                    ->default(false),
                                TextInput::make('destination')
                                    ->label(__('Optional destination override'))
                                    ->helperText(__('Use only a safe email address or E.164 phone number. Leave blank to use the user profile value. Secrets are never needed here.'))
                                    ->maxLength(2048)
                                    ->columnSpanFull(),
                                Placeholder::make('effective_default')
                                    ->label(__('Current effective default'))
                                    ->content(fn (Get $get): string => self::effectiveDefault($get))
                                    ->columnSpanFull(),
                                Placeholder::make('readiness')
                                    ->label(__('Delivery readiness'))
                                    ->content(fn (Get $get): string => implode(' · ', [
                                        AlertNotificationPreferenceResource::emailReadiness(),
                                        AlertNotificationPreferenceResource::smsReadiness(),
                                        AlertNotificationPreferenceResource::slackReadiness(),
                                        AlertNotificationPreferenceResource::teamsReadiness(),
                                        AlertNotificationPreferenceResource::ntfyReadiness($get('user_id') !== null ? (int) $get('user_id') : null),
                                        AlertNotificationPreferenceResource::userPhoneReadiness($get('user_id') !== null ? (int) $get('user_id') : null),
                                    ]))
                                    ->columnSpanFull(),
                                Placeholder::make('assignment_flags_notice')
                                    ->label(__('Location routing'))
                                    ->content(__('Location assignments also apply: receives_alerts controls review/profile alerts, receives_tasks controls task reminders, and receives_reports controls weekly reports. Manage those on each Location.'))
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

    private static function effectiveDefault(Get $get): string
    {
        $channel = $get('channel') ?? AlertNotificationChannel::IN_APP;
        $alertType = $get('alert_type') ?? array_key_first(AlertNotificationPreferenceResource::eventOptions());
        $userId = $get('user_id');
        $user = $userId !== null
            ? Filament::getTenant()->users()->where('users.id', $userId)->first()
            : auth()->user();

        $preference = app(AlertNotificationPreferenceService::class)->effectivePreference(Filament::getTenant(), $user, $channel, $alertType);

        return $preference->exists
            ? ($preference->enabled ? __('Enabled override') : __('Disabled override'))
            : ($preference->enabled ? __('Enabled by default') : __('Disabled by default'));
    }
}
