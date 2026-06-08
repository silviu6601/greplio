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
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class ReviewRequestSendingSettingResource extends Resource
{
    protected static ?string $model = ReviewRequestSendingSetting::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCog6Tooth;

    protected static ?int $navigationSort = 14;

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make(__('Provider Readiness'))
                ->schema([
                    Placeholder::make('email_help')->content(__('Email sending uses your configured mail provider. Set MAIL_* and a from address before sending.')),
                    Placeholder::make('sms_help')->content(__('SMS sending uses Twilio. Configure TWILIO_* credentials and a from number before sending.')),
                    Placeholder::make('compliance_help')->content(__('Only send to contacts who gave permission. Do not offer rewards, ask only happy customers, or request 5-star reviews.')),
                ])->columnSpanFull(),
            Section::make(__('Settings'))
                ->schema([
                    Grid::make(2)->schema([
                        Toggle::make('email_enabled')->label(__('Email Enabled')),
                        Toggle::make('sms_enabled')->label(__('SMS Enabled')),
                        TextInput::make('from_name')->maxLength(255),
                        TextInput::make('from_email')->email()->maxLength(255),
                        TextInput::make('reply_to_email')->email()->maxLength(255),
                        TextInput::make('sms_from_number')->tel()->maxLength(40),
                        Toggle::make('use_tenant_twilio_credentials')->label(__('Use Tenant Twilio Credentials'))->live(),
                        TextInput::make('twilio_account_sid_encrypted')->label(__('Twilio Account SID'))->password()->revealable(),
                        TextInput::make('twilio_auth_token_encrypted')->label(__('Twilio Auth Token'))->password()->revealable(),
                        TextInput::make('twilio_messaging_service_sid_encrypted')->label(__('Twilio Messaging Service SID'))->password()->revealable(),
                        Textarea::make('default_email_footer')->rows(3)->columnSpanFull(),
                        Textarea::make('default_sms_footer')->rows(2)->columnSpanFull(),
                        Toggle::make('compliance_acknowledged')->label(__('I acknowledge review request compliance requirements.'))->dehydrated(false),
                    ]),
                ])->columnSpanFull(),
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
