<?php

namespace App\Filament\Dashboard\Resources\ReviewRequestSendingSettings;

use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\ReviewRequestSendingSettings\Pages\CreateReviewRequestSendingSetting;
use App\Filament\Dashboard\Resources\ReviewRequestSendingSettings\Pages\EditReviewRequestSendingSetting;
use App\Filament\Dashboard\Resources\ReviewRequestSendingSettings\Pages\ListReviewRequestSendingSettings;
use App\Models\ReviewRequestSendingSetting;
use App\Services\Greplio\ReviewRequestSendingReadinessService;
use App\Services\TenantPermissionService;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Hidden;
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

/**
 * Step 32A — Sending Settings keeps every capability but stops leading with
 * technical detail: a customer sees Email, an optional SMS, one collapsed
 * Advanced block for SMTP/Twilio/IMAP, and Compliance. Slack and Teams webhook
 * configuration moved to Notification Preferences; their persisted values are
 * untouched (see ReviewRequestSendingSetting).
 */
class ReviewRequestSendingSettingResource extends Resource
{
    protected static ?string $model = ReviewRequestSendingSetting::class;

    protected static bool $shouldRegisterNavigation = false;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCog6Tooth;

    protected static ?int $navigationSort = 14;

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make(__('Email'))
                ->description(__('Configure email when you want Greplio to send review requests from your business address.'))
                ->headerActions([
                    self::sendTestEmailAction(),
                ])
                ->schema([
                    Grid::make(2)->schema([
                        Toggle::make('email_enabled')
                            ->label(__('Email Enabled'))
                            ->helperText(__('Turn this on after the required SMTP fields are filled.')),
                        Placeholder::make('email_status')
                            ->label(__('Status'))
                            ->content(fn (Get $get, ?ReviewRequestSendingSetting $record): string => self::emailStatus($get, $record)),
                        TextInput::make('from_name')
                            ->label(__('From name'))
                            ->placeholder('Your Business')
                            ->helperText(__('Email requires SMTP settings and a from address.'))
                            ->maxLength(255),
                        TextInput::make('from_email')
                            ->label(__('From email'))
                            ->placeholder('reviews@company.com')
                            ->email()
                            ->maxLength(255),
                        TextInput::make('reply_to_email')
                            ->label(__('Reply-to email'))
                            ->placeholder('support@company.com')
                            ->email()
                            ->helperText(__('Replies from customers come back to this address.'))
                            ->maxLength(255)
                            ->columnSpanFull(),
                        Placeholder::make('smtp_help')
                            ->label(__('How to find these settings'))
                            ->content(__('Use the SMTP credentials from your email provider. For Gmail/Google Workspace, use an app password.'))
                            ->columnSpanFull(),
                    ]),
                ])
                ->columnSpanFull(),
            Section::make(__('SMS — optional'))
                ->description(__('Optional — connect SMS if you also want to send text-message review requests.'))
                ->headerActions([
                    self::sendTestSmsAction(),
                ])
                ->schema([
                    Grid::make(2)->schema([
                        Toggle::make('sms_enabled')
                            ->label(__('SMS Enabled'))
                            ->helperText(__('Turn this on only after Twilio credentials and a sending number are ready.')),
                        Placeholder::make('sms_status')
                            ->label(__('Status'))
                            ->content(fn (Get $get, ?ReviewRequestSendingSetting $record): string => self::smsStatus($get, $record)),
                        Placeholder::make('sms_optional_hint')
                            ->hiddenLabel()
                            ->content(__('Optional — connect SMS if you also want to send text-message review requests. Only customers who gave permission to receive text messages are ever contacted.'))
                            ->columnSpanFull(),
                        TextInput::make('twilio_from_number')
                            ->label(__('Twilio From Number'))
                            ->placeholder('+12058469990')
                            ->helperText(__('Twilio phone numbers must be E.164, for example +40712345678.'))
                            ->tel()
                            ->maxLength(40),
                        Textarea::make('default_sms_footer')
                            ->label(__('Default SMS footer'))
                            ->helperText(__('Include opt-out wording such as Reply STOP to opt out.'))
                            ->rows(2)
                            ->columnSpanFull(),
                    ]),
                ])
                ->columnSpanFull(),
            Section::make(__('Advanced'))
                ->description(__('Technical sending settings. Most businesses never need to change these.'))
                ->collapsible()
                ->collapsed()
                ->schema([
                    Section::make(__('Email SMTP'))
                        ->collapsible()
                        ->collapsed()
                        ->schema([
                            Grid::make(2)->schema([
                                TextInput::make('smtp_host')
                                    ->label(__('SMTP host'))
                                    ->placeholder('smtp.gmail.com')
                                    ->helperText(__('SMTP is used to send review request emails. For Gmail/Google Workspace, use an app password.'))
                                    ->maxLength(255),
                                TextInput::make('smtp_port')
                                    ->label(__('SMTP port'))
                                    ->placeholder('587')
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
                                    ->placeholder('you@company.com')
                                    ->maxLength(255),
                                TextInput::make('smtp_password_encrypted')
                                    ->label(__('SMTP password'))
                                    ->placeholder(fn (?ReviewRequestSendingSetting $record): string => filled($record?->smtp_password_encrypted) ? '•••••••• saved' : '')
                                    ->password()
                                    ->formatStateUsing(fn (): ?string => null)
                                    ->dehydrated(fn (?string $state): bool => filled($state))
                                    ->helperText(fn (?ReviewRequestSendingSetting $record): string => filled($record?->smtp_password_encrypted)
                                        ? __('A credential is saved. Leave this blank unless you want to replace it. Leave password/token blank to keep the saved value.')
                                        : __('Enter the SMTP password from your email provider.'))
                                    ->maxLength(255),
                            ]),
                        ])
                        ->columnSpanFull(),
                    Section::make(__('SMS Twilio'))
                        ->collapsible()
                        ->collapsed()
                        ->schema([
                            Grid::make(2)->schema([
                                Placeholder::make('twilio_saved_status')
                                    ->label(__('Credentials'))
                                    ->content(fn (?ReviewRequestSendingSetting $record): string => self::hasSavedTwilioCredentials($record) ? __('Twilio credentials saved') : __('Twilio credentials missing')),
                                Placeholder::make('twilio_account_sid_status')
                                    ->label(__('Account SID'))
                                    ->content(fn (?ReviewRequestSendingSetting $record): string => filled($record?->twilio_account_sid_encrypted) ? __('Configured') : __('Missing')),
                                Placeholder::make('twilio_auth_token_status')
                                    ->label(__('Auth token'))
                                    ->content(fn (?ReviewRequestSendingSetting $record): string => filled($record?->twilio_auth_token_encrypted) ? __('Configured') : __('Missing')),
                                Placeholder::make('twilio_messaging_service_sid_status')
                                    ->label(__('Messaging Service SID'))
                                    ->content(fn (?ReviewRequestSendingSetting $record): string => filled($record?->twilio_messaging_service_sid_encrypted) ? __('Configured') : __('Optional')),
                                Placeholder::make('twilio_help')
                                    ->label(__('How to find these settings'))
                                    ->content(__('Find these values in your Twilio Console.'))
                                    ->columnSpanFull(),
                                TextInput::make('twilio_account_sid_encrypted')
                                    ->label(__('Twilio Account SID'))
                                    ->placeholder(fn (?ReviewRequestSendingSetting $record): string => filled($record?->twilio_account_sid_encrypted) ? '•••••••• saved' : 'ACxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx')
                                    ->password()
                                    ->formatStateUsing(fn (): ?string => null)
                                    ->dehydrated(fn (?string $state): bool => filled($state))
                                    ->helperText(fn (?ReviewRequestSendingSetting $record): string => filled($record?->twilio_account_sid_encrypted)
                                        ? __('A credential is saved. Leave this blank unless you want to replace it. Leave password/token blank to keep the saved value.')
                                        : __('Enter the Account SID from your Twilio Console.'))
                                    ->maxLength(255),
                                TextInput::make('twilio_auth_token_encrypted')
                                    ->label(__('Twilio Auth Token'))
                                    ->placeholder(fn (?ReviewRequestSendingSetting $record): string => filled($record?->twilio_auth_token_encrypted) ? '•••••••• saved' : '•••••••• saved')
                                    ->password()
                                    ->formatStateUsing(fn (): ?string => null)
                                    ->dehydrated(fn (?string $state): bool => filled($state))
                                    ->helperText(fn (?ReviewRequestSendingSetting $record): string => filled($record?->twilio_auth_token_encrypted)
                                        ? __('A credential is saved. Leave this blank unless you want to replace it. Leave password/token blank to keep the saved value.')
                                        : __('Enter the Auth Token from your Twilio Console.'))
                                    ->maxLength(255),
                                TextInput::make('twilio_messaging_service_sid_encrypted')
                                    ->label(__('Optional Messaging Service SID'))
                                    ->placeholder(fn (?ReviewRequestSendingSetting $record): string => filled($record?->twilio_messaging_service_sid_encrypted) ? '•••••••• saved' : 'MGxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx')
                                    ->password()
                                    ->formatStateUsing(fn (): ?string => null)
                                    ->dehydrated(fn (?string $state): bool => filled($state))
                                    ->helperText(fn (?ReviewRequestSendingSetting $record): string => filled($record?->twilio_messaging_service_sid_encrypted)
                                        ? __('A credential is saved. Leave this blank unless you want to replace it. Leave password/token blank to keep the saved value.')
                                        : __('Optional. From number is enough when you are not using a Twilio Messaging Service.'))
                                    ->maxLength(255),
                            ]),
                        ])
                        ->columnSpanFull(),
                    Section::make(__('IMAP (optional)'))
                        ->description(__('IMAP is not required for sending.'))
                        ->collapsible()
                        ->collapsed()
                        ->schema([
                            Grid::make(2)->schema([
                                TextInput::make('imap_host')
                                    ->label(__('IMAP host'))
                                    ->maxLength(255),
                                TextInput::make('imap_port')
                                    ->label(__('IMAP port'))
                                    ->numeric()
                                    ->minValue(1)
                                    ->maxValue(65535),
                                Select::make('imap_encryption')
                                    ->label(__('IMAP encryption'))
                                    ->options([
                                        'none' => __('None'),
                                        'tls' => __('TLS'),
                                        'ssl' => __('SSL'),
                                    ]),
                                TextInput::make('imap_username')
                                    ->label(__('IMAP username'))
                                    ->maxLength(255),
                                TextInput::make('imap_password_encrypted')
                                    ->label(__('IMAP password'))
                                    ->placeholder(fn (?ReviewRequestSendingSetting $record): string => filled($record?->imap_password_encrypted) ? '•••••••• saved' : '')
                                    ->password()
                                    ->formatStateUsing(fn (): ?string => null)
                                    ->dehydrated(fn (?string $state): bool => filled($state))
                                    ->helperText(fn (?ReviewRequestSendingSetting $record): string => filled($record?->imap_password_encrypted)
                                        ? __('A credential is saved. Leave this blank unless you want to replace it.')
                                        : __('Optional. Enter the IMAP password only if you want future reply or bounce tracking.'))
                                    ->maxLength(255),
                            ]),
                        ])
                        ->columnSpanFull(),
                    /*
                     * Slack and Teams webhooks moved to Notification Preferences.
                     * Their state is nulled here so the encrypted values can never
                     * end up in the Livewire payload for this page.
                     */
                    Hidden::make('slack_webhook_url_encrypted')
                        ->formatStateUsing(fn (): ?string => null)
                        ->dehydrated(false),
                    Hidden::make('teams_webhook_url_encrypted')
                        ->formatStateUsing(fn (): ?string => null)
                        ->dehydrated(false),
                ])
                ->columnSpanFull(),
            Section::make(__('Compliance'))
                ->description(__('Acknowledge these rules before sending review requests.'))
                ->schema([
                    Placeholder::make('compliance_help')
                        ->content(__('Do not ask only happy customers, do not offer incentives, and do not ask for 5-star reviews. Consent and opt-out protections are required before sending.')),
                    Toggle::make('compliance_acknowledged')
                        ->label(__('I understand review requests must ask for honest feedback only.'))
                        ->helperText(__('Do not offer rewards, filter unhappy customers, or ask only for 5-star reviews.'))
                        ->afterStateHydrated(fn ($component, ?ReviewRequestSendingSetting $record): mixed => $component->state($record?->compliance_acknowledged_at !== null)),
                    Placeholder::make('compliance_acknowledged_status')
                        ->label(__('Acknowledgement'))
                        ->content(fn (?ReviewRequestSendingSetting $record): string => $record?->compliance_acknowledged_at === null
                            ? __('Not acknowledged yet')
                            : __('Acknowledged :date', ['date' => $record->compliance_acknowledged_at->toDayDateTimeString()])),
                ])
                ->columnSpanFull(),
        ]);
    }

    /**
     * Test email lives inside the Email section, never in the page header.
     */
    public static function sendTestEmailAction(): Action
    {
        return Action::make('sendTestEmail')
            ->label(__('Send Test Email'))
            ->icon('heroicon-o-paper-airplane')
            ->color('gray')
            ->visible(fn (?ReviewRequestSendingSetting $record): bool => $record !== null)
            ->schema([
                TextInput::make('recipient_email')
                    ->label(__('Recipient email'))
                    ->email()
                    ->required(),
                TextInput::make('subject')
                    ->label(__('Subject'))
                    ->default(__('Greplio test email')),
                Textarea::make('message')
                    ->label(__('Message'))
                    ->default(__('This is a test email from your Greplio review request settings.'))
                    ->rows(4),
            ])
            ->action(function (array $data, EditReviewRequestSendingSetting $livewire): void {
                $livewire->sendTestEmail($data);
            });
    }

    /**
     * Test SMS is only offered once SMS has enough configuration to test.
     */
    public static function sendTestSmsAction(): Action
    {
        return Action::make('sendTestSms')
            ->label(__('Send Test SMS'))
            ->icon('heroicon-o-device-phone-mobile')
            ->color('gray')
            ->visible(fn (?ReviewRequestSendingSetting $record): bool => $record !== null
                && app(ReviewRequestSendingReadinessService::class)->checkSmsSetting($record)['is_ready'])
            ->schema([
                TextInput::make('recipient_phone')
                    ->label(__('Recipient phone number'))
                    ->tel()
                    ->required()
                    ->rule('regex:/^\+?[0-9\s().-]{7,20}$/'),
                Textarea::make('message')
                    ->label(__('Message'))
                    ->default(__('This is a test SMS from your Greplio review request settings.'))
                    ->rows(3),
            ])
            ->action(function (array $data, EditReviewRequestSendingSetting $livewire): void {
                $livewire->sendTestSms($data);
            });
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            IconColumn::make('email_enabled')->boolean(),
            IconColumn::make('sms_enabled')->boolean(),
            IconColumn::make('slack_enabled')->boolean(),
            IconColumn::make('teams_enabled')->boolean(),
            TextColumn::make('from_email'),
            TextColumn::make('sms_from_number'),
            TextColumn::make('compliance_acknowledged_at')->dateTime(config('app.datetime_format')),
            TextColumn::make('updated_at')->dateTime(config('app.datetime_format')),
        ])
            ->emptyStateHeading(__('Review request sending is not configured yet'))
            ->emptyStateDescription(__('Configure email, SMS, or both before sending review requests. Greplio also requires compliance acknowledgement so requests ask for honest feedback and include consent/opt-out protections.'))
            ->emptyStateActions([
                Action::make('configureEmail')
                    ->label(__('Configure Email'))
                    ->url(fn (): string => static::getUrl('create'))
                    ->visible(fn (): bool => static::canCreate())
                    ->button(),
                Action::make('configureSms')
                    ->label(__('Configure SMS'))
                    ->url(fn (): string => static::getUrl('create'))
                    ->visible(fn (): bool => static::canCreate())
                    ->color('gray'),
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
        return __('Review Request Sending Settings');
    }

    private static function emailReady(Get $get, ?ReviewRequestSendingSetting $record): bool
    {
        $setting = self::settingFromFormState($get, $record);

        return app(ReviewRequestSendingReadinessService::class)->checkEmailSetting($setting)['is_ready'];
    }

    private static function emailStatus(Get $get, ?ReviewRequestSendingSetting $record): string
    {
        $result = app(ReviewRequestSendingReadinessService::class)->checkEmailSetting(self::settingFromFormState($get, $record));

        return $result['is_ready'] ? __('Ready') : __('Needs setup');
    }

    private static function smsReady(Get $get, ?ReviewRequestSendingSetting $record): bool
    {
        $setting = self::settingFromFormState($get, $record);

        return app(ReviewRequestSendingReadinessService::class)->checkSmsSetting($setting)['is_ready'];
    }

    private static function smsStatus(Get $get, ?ReviewRequestSendingSetting $record): string
    {
        $result = app(ReviewRequestSendingReadinessService::class)->checkSmsSetting(self::settingFromFormState($get, $record));

        /* Step 32B — optional SMS is never an error state for the customer. */
        return $result['is_ready'] ? __('Connected') : __('Not connected');
    }

    private static function hasSavedTwilioCredentials(?ReviewRequestSendingSetting $record): bool
    {
        return $record !== null
            && filled($record->twilio_account_sid_encrypted)
            && filled($record->twilio_auth_token_encrypted);
    }

    private static function settingFromFormState(Get $get, ?ReviewRequestSendingSetting $record): ReviewRequestSendingSetting
    {
        $setting = $record?->replicate() ?? new ReviewRequestSendingSetting([
            'tenant_id' => Filament::getTenant()->id,
        ]);

        foreach ([
            'email_enabled',
            'sms_enabled',
            'smtp_host',
            'smtp_port',
            'smtp_encryption',
            'smtp_username',
            'from_name',
            'from_email',
            'reply_to_email',
            'twilio_from_number',
            'sms_from_number',
        ] as $field) {
            $setting->{$field} = $get($field);
        }

        foreach ([
            'smtp_password_encrypted',
            'twilio_account_sid_encrypted',
            'twilio_auth_token_encrypted',
            'twilio_messaging_service_sid_encrypted',
        ] as $field) {
            if (filled($get($field))) {
                $setting->{$field} = $get($field);
            }
        }

        return $setting;
    }
}
