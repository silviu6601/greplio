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
                ->schema([
                    Grid::make(2)->schema([
                        Toggle::make('email_enabled')->label(__('Email Enabled')),
                        Placeholder::make('email_status')
                            ->label(__('Status'))
                            ->content(fn (Get $get): string => ($get('email_enabled') && filled($get('from_email'))) ? __('Ready') : __('Not ready')),
                        TextInput::make('from_name')
                            ->helperText(__('Email requires mail provider configuration.'))
                            ->maxLength(255),
                        TextInput::make('from_email')
                            ->email()
                            ->maxLength(255),
                        TextInput::make('reply_to_email')
                            ->email()
                            ->maxLength(255),
                        Textarea::make('default_email_footer')
                            ->rows(3)
                            ->columnSpanFull(),
                    ]),
                ])->columnSpanFull(),
            Section::make(__('SMS sending'))
                ->schema([
                    Grid::make(2)->schema([
                        Toggle::make('sms_enabled')->label(__('SMS Enabled')),
                        Placeholder::make('sms_status')
                            ->label(__('Status'))
                            ->content(fn (Get $get): string => ($get('sms_enabled') && filled($get('sms_from_number') ?: config('services.twilio.from'))) ? __('Ready') : __('Not ready')),
                        TextInput::make('sms_from_number')
                            ->helperText(__('SMS requires Twilio configuration. Twilio credentials are configured by the app administrator.'))
                            ->tel()
                            ->maxLength(40),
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
                        ->dehydrated(false),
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
