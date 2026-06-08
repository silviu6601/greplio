<?php

namespace App\Filament\Dashboard\Resources\ReviewRequestSendingSettings;

use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\ReviewRequestSendingSettings\Pages\CreateReviewRequestSendingSetting;
use App\Filament\Dashboard\Resources\ReviewRequestSendingSettings\Pages\EditReviewRequestSendingSetting;
use App\Filament\Dashboard\Resources\ReviewRequestSendingSettings\Pages\ListReviewRequestSendingSettings;
use App\Models\ReviewRequestSendingSetting;
use App\Services\TenantPermissionService;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class ReviewRequestSendingSettingResource extends Resource
{
    protected static ?string $model = ReviewRequestSendingSetting::class;

    protected static bool $shouldRegisterNavigation = false;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCog6Tooth;

    protected static ?int $navigationSort = 14;

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make(__('Email sending'))
                ->description(__('SMTP sends email. IMAP is optional and can be used later for replies or bounce handling.'))
                ->schema([
                    Grid::make(2)->schema([
                        Toggle::make('email_enabled')->label(__('Email Enabled')),
                        Placeholder::make('email_status')
                            ->label(__('Status'))
                            ->content(fn (Get $get): string => ($get('email_enabled') && filled($get('smtp_host')) && filled($get('smtp_port')) && filled($get('from_email'))) ? __('Ready') : __('Not ready')),
                        TextInput::make('smtp_host')
                            ->label(__('SMTP host'))
                            ->maxLength(255),
                        TextInput::make('smtp_port')
                            ->label(__('SMTP port'))
                            ->numeric()
                            ->minValue(1)
                            ->maxValue(65535),
                        Select::make('smtp_encryption')
                            ->label(__('SMTP encryption'))
                            ->options([
                                'none' => __('None'),
                                'tls' => __('TLS'),
                                'ssl' => __('SSL'),
                            ])
                            ->default('tls'),
                        TextInput::make('smtp_username')
                            ->label(__('SMTP username'))
                            ->maxLength(255),
                        TextInput::make('smtp_password_encrypted')
                            ->label(__('SMTP password'))
                            ->password()
                            ->formatStateUsing(fn (): ?string => null)
                            ->dehydrated(fn (?string $state): bool => filled($state))
                            ->helperText(__('Leave blank to keep the saved password. Status: configured when a password was previously saved.'))
                            ->maxLength(255),
                        TextInput::make('from_name')
                            ->helperText(__('Email requires SMTP settings and a from address.'))
                            ->maxLength(255),
                        TextInput::make('from_email')
                            ->email()
                            ->maxLength(255),
                        TextInput::make('reply_to_email')
                            ->email()
                            ->maxLength(255),
                        TextInput::make('imap_host')
                            ->label(__('Optional IMAP host'))
                            ->helperText(__('Optional. IMAP is used later for replies/bounces, not for sending.'))
                            ->maxLength(255),
                        TextInput::make('imap_port')
                            ->label(__('Optional IMAP port'))
                            ->numeric()
                            ->minValue(1)
                            ->maxValue(65535),
                        Select::make('imap_encryption')
                            ->label(__('Optional IMAP encryption'))
                            ->options([
                                'none' => __('None'),
                                'tls' => __('TLS'),
                                'ssl' => __('SSL'),
                            ]),
                        TextInput::make('imap_username')
                            ->label(__('Optional IMAP username'))
                            ->maxLength(255),
                        TextInput::make('imap_password_encrypted')
                            ->label(__('Optional IMAP password'))
                            ->password()
                            ->formatStateUsing(fn (): ?string => null)
                            ->dehydrated(fn (?string $state): bool => filled($state))
                            ->helperText(__('Leave blank to keep the saved IMAP password.'))
                            ->maxLength(255),
                        Textarea::make('default_email_footer')
                            ->rows(3)
                            ->columnSpanFull(),
                    ]),
                ])->columnSpanFull(),
            Section::make(__('SMS sending'))
                ->description(__('Use your own Twilio account to send SMS review requests.'))
                ->schema([
                    Grid::make(2)->schema([
                        Toggle::make('sms_enabled')->label(__('SMS Enabled')),
                        Placeholder::make('sms_status')
                            ->label(__('Status'))
                            ->content(fn (Get $get): string => ($get('sms_enabled') && filled($get('twilio_account_sid_encrypted')) && filled($get('twilio_from_number') ?: $get('sms_from_number'))) ? __('Ready') : __('Not ready')),
                        TextInput::make('twilio_account_sid_encrypted')
                            ->label(__('Twilio Account SID'))
                            ->password()
                            ->formatStateUsing(fn (): ?string => null)
                            ->dehydrated(fn (?string $state): bool => filled($state))
                            ->helperText(__('Leave blank to keep the saved Account SID.')),
                        TextInput::make('twilio_auth_token_encrypted')
                            ->label(__('Twilio Auth Token'))
                            ->password()
                            ->formatStateUsing(fn (): ?string => null)
                            ->dehydrated(fn (?string $state): bool => filled($state))
                            ->helperText(__('Leave blank to keep the saved Auth Token. Status: configured when a token was previously saved.')),
                        TextInput::make('twilio_from_number')
                            ->label(__('Twilio From Number'))
                            ->helperText(__('SMS requires Twilio sender configuration.'))
                            ->tel()
                            ->maxLength(40),
                        TextInput::make('twilio_messaging_service_sid_encrypted')
                            ->label(__('Optional Messaging Service SID'))
                            ->password()
                            ->formatStateUsing(fn (): ?string => null)
                            ->dehydrated(fn (?string $state): bool => filled($state))
                            ->helperText(__('Leave blank to keep the saved Messaging Service SID.')),
                        Textarea::make('default_sms_footer')
                            ->rows(2)
                            ->columnSpanFull(),
                    ]),
                ])
                ->columnSpanFull(),
            Section::make(__('Compliance'))
                ->schema([
                    Placeholder::make('compliance_help')
                        ->content(__('Do not ask only happy customers, do not offer incentives, and do not ask for 5-star reviews.')),
                    Toggle::make('compliance_acknowledged')
                        ->label(__('I understand review requests must ask for honest feedback only.'))
                        ->afterStateHydrated(fn ($component, ?ReviewRequestSendingSetting $record): mixed => $component->state($record?->compliance_acknowledged_at !== null)),
                ])
                ->columnSpanFull(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            IconColumn::make('email_enabled')->boolean(),
            IconColumn::make('sms_enabled')->boolean(),
            TextColumn::make('from_email'),
            TextColumn::make('sms_from_number'),
            TextColumn::make('compliance_acknowledged_at')->dateTime(config('app.datetime_format')),
            TextColumn::make('updated_at')->dateTime(config('app.datetime_format')),
        ]);
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->where('tenant_id', Filament::getTenant()->id);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListReviewRequestSendingSettings::route('/'),
            'create' => CreateReviewRequestSendingSetting::route('/create'),
            'edit' => EditReviewRequestSendingSetting::route('/{record}/edit'),
        ];
    }

    public static function canAccess(): bool
    {
        if (Filament::getTenant() === null || auth()->user() === null) {
            return false;
        }

        return app(TenantPermissionService::class)->tenantUserHasPermissionTo(Filament::getTenant(), auth()->user(), TenancyPermissionConstants::PERMISSION_MANAGE_REVIEW_REQUEST_SETTINGS);
    }

    public static function getNavigationGroup(): ?string
    {
        return __('Growth Assets');
    }

    public static function getNavigationLabel(): string
    {
        return __('Review Request Settings');
    }
}
