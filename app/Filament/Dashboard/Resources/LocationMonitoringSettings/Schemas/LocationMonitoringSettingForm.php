<?php

namespace App\Filament\Dashboard\Resources\LocationMonitoringSettings\Schemas;

use App\Constants\ProfileSyncFrequency;
use App\Constants\ReviewReplyAutomationMode;
use App\Constants\ReviewSyncFrequency;
use App\Filament\Dashboard\Support\LocationScopedDashboardResource;
use App\Models\LocationMonitoringSetting;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class LocationMonitoringSettingForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make(__('Monitoring'))
                    ->description(__('Greplio monitors active locations daily by default. Change these only if you need custom behavior.'))
                    ->schema([
                        Grid::make(2)
                            ->schema([
                                Select::make('location_id')
                                    ->label(__('Location'))
                                    ->options(fn (): array => LocationScopedDashboardResource::locationOptions())
                                    ->searchable()
                                    ->required(),
                                Select::make('review_depth')
                                    ->label(__('Review Depth'))
                                    ->options(array_combine(
                                        LocationMonitoringSetting::REVIEW_DEPTH_OPTIONS,
                                        LocationMonitoringSetting::REVIEW_DEPTH_OPTIONS,
                                    ))
                                    ->default(10)
                                    ->required(),
                                Select::make('review_reply_mode')
                                    ->label(__('Automatic publish'))
                                    ->options([
                                        ReviewReplyAutomationMode::MANUAL_ONLY => __('Manual only'),
                                        ReviewReplyAutomationMode::AUTO_SAFE_ONLY => __('Automatic publish'),
                                        ReviewReplyAutomationMode::APPROVAL_REQUIRED => __('Approval required'),
                                    ])
                                    ->helperText(__('When enabled, Greplio can automatically post safe suggested replies through Bundle.social. Risk, reportable, already replied, or unmapped reviews are never posted automatically.'))
                                    ->default(ReviewReplyAutomationMode::MANUAL_ONLY)
                                    ->required(),
                                Select::make('auto_safe_only_ratings')
                                    ->label(__('Automatic publish star ratings'))
                                    ->options([
                                        1 => '1★',
                                        2 => '2★',
                                        3 => '3★',
                                        4 => '4★',
                                        5 => '5★',
                                    ])
                                    ->multiple()
                                    ->default(LocationMonitoringSetting::AUTO_PUBLISH_DEFAULT_STARS)
                                    ->required()
                                    ->columnSpanFull(),
                                Select::make('approval_required_ratings')
                                    ->label(__('Approval required star ratings'))
                                    ->options([
                                        1 => '1★',
                                        2 => '2★',
                                        3 => '3★',
                                        4 => '4★',
                                        5 => '5★',
                                    ])
                                    ->multiple()
                                    ->default(LocationMonitoringSetting::APPROVAL_REQUEST_DEFAULT_STARS)
                                    ->required()
                                    ->columnSpanFull(),
                                Select::make('magic_link_ratings')
                                    ->label(__('Magic link approval star ratings'))
                                    ->options([
                                        1 => '1★',
                                        2 => '2★',
                                        3 => '3★',
                                        4 => '4★',
                                        5 => '5★',
                                    ])
                                    ->multiple()
                                    ->default(LocationMonitoringSetting::MAGIC_LINK_DEFAULT_STARS)
                                    ->required()
                                    ->columnSpanFull(),
                                Toggle::make('reviews_monitoring_enabled')
                                    ->label(__('Reviews Monitoring'))
                                    ->default(true),
                                Select::make('review_sync_frequency')
                                    ->label(__('Review Sync Frequency'))
                                    ->options([
                                        ReviewSyncFrequency::DAILY => __('Daily'),
                                        ReviewSyncFrequency::TWICE_DAILY => __('Twice daily'),
                                        ReviewSyncFrequency::WEEKLY => __('Weekly'),
                                    ])
                                    ->default(ReviewSyncFrequency::DAILY)
                                    ->required(),
                                Toggle::make('business_profile_monitoring_enabled')
                                    ->label(__('Business Profile Monitoring'))
                                    ->default(true),
                                Select::make('profile_sync_frequency')
                                    ->label(__('Profile Sync Frequency'))
                                    ->options([
                                        ProfileSyncFrequency::DAILY => __('Daily'),
                                        ProfileSyncFrequency::WEEKLY => __('Weekly'),
                                    ])
                                    ->default(ProfileSyncFrequency::DAILY)
                                    ->required(),
                            ]),
                    ])
                    ->columnSpanFull(),
                Section::make(__('Alerts'))
                    ->schema([
                        Grid::make(2)
                            ->schema([
                                Toggle::make('new_review_alerts_enabled')
                                    ->label(__('Alert on New Reviews'))
                                    ->default(true),
                                Toggle::make('alert_on_new_risky_reviews_enabled')
                                    ->label(__('Alert on New Risky Reviews'))
                                    ->default(true),
                                TextInput::make('alert_on_unanswered_reviews_after_hours')
                                    ->label(__('Unanswered Review Alert Threshold Hours'))
                                    ->numeric()
                                    ->minValue(1)
                                    ->default(24)
                                    ->required(),
                            ]),
                    ])
                    ->columnSpanFull(),
            ]);
    }
}
