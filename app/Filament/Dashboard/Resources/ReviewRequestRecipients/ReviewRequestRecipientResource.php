<?php

namespace App\Filament\Dashboard\Resources\ReviewRequestRecipients;

use App\Constants\ReviewRequestChannelPreference;
use App\Constants\ReviewRequestRecipientSource;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\ReviewRequestRecipients\Pages\CreateReviewRequestRecipient;
use App\Filament\Dashboard\Resources\ReviewRequestRecipients\Pages\EditReviewRequestRecipient;
use App\Filament\Dashboard\Resources\ReviewRequestRecipients\Pages\ListReviewRequestRecipients;
use App\Filament\Dashboard\Support\LocationScopedDashboardResource;
use App\Models\ReviewRequestRecipient;
use App\Services\Greplio\ReviewRequestOptOutService;
use App\Services\TenantPermissionService;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class ReviewRequestRecipientResource extends Resource
{
    protected static ?string $model = ReviewRequestRecipient::class;

    protected static bool $shouldRegisterNavigation = false;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUsers;

    protected static ?int $navigationSort = 13;

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make(__('Recipient'))
                ->schema([
                    Grid::make(2)->schema([
                        Select::make('location_id')->options(fn () => LocationScopedDashboardResource::locationOptions())->required()->searchable(),
                        Select::make('channel_preference')->options(ReviewRequestChannelPreference::options())->default(ReviewRequestChannelPreference::BOTH),
                        TextInput::make('first_name')->maxLength(255),
                        TextInput::make('last_name')->maxLength(255),
                        TextInput::make('email')->email()->maxLength(255),
                        TextInput::make('phone')->tel()->maxLength(40),
                        Toggle::make('email_consent')->label(__('Email Consent')),
                        Toggle::make('sms_consent')->label(__('SMS Consent')),
                        Select::make('source')->options(ReviewRequestRecipientSource::options())->default(ReviewRequestRecipientSource::MANUAL)->required(),
                    ]),
                ])->columnSpanFull(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('location.name')->label(__('Location'))->sortable(),
                TextColumn::make('first_name')->searchable(),
                TextColumn::make('last_name')->searchable(),
                TextColumn::make('email')->searchable(),
                TextColumn::make('phone')
                    ->label(__('Phone'))
                    ->state(fn (ReviewRequestRecipient $record): ?string => $record->phone_normalized
                        ? '•••• ••'.substr(preg_replace('/\D+/', '', (string) $record->phone_normalized) ?: '', -2)
                        : $record->phone)
                    ->placeholder(__('—')),
                IconColumn::make('email_consent')->boolean(),
                IconColumn::make('sms_consent')->boolean(),
                TextColumn::make('opted_out_at')->dateTime(config('app.datetime_format')),
                TextColumn::make('last_sent_at')->dateTime(config('app.datetime_format')),
            ])
            ->recordActions([
                Action::make('suppress')
                    ->label(__('Suppress'))
                    ->icon('heroicon-o-no-symbol')
                    ->requiresConfirmation()
                    ->visible(fn (ReviewRequestRecipient $record): bool => $record->opted_out_at === null)
                    ->action(function (ReviewRequestRecipient $record): void {
                        app(ReviewRequestOptOutService::class)->markEmailOptedOut($record->refresh(), 'manual_suppression');
                        app(ReviewRequestOptOutService::class)->markSmsOptedOut($record->refresh(), 'manual_suppression');

                        Notification::make()
                            ->title(__('Recipient suppressed'))
                            ->body(__('This contact will not receive future review request campaigns. Suppression is only removed manually.'))
                            ->success()
                            ->send();
                    }),
            ])
            ->defaultSort('updated_at', 'desc');
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->with('location')
            ->tap(fn (Builder $query): Builder => LocationScopedDashboardResource::scope($query));
    }

    public static function getPages(): array
    {
        return [
            'index' => ListReviewRequestRecipients::route('/'),
            'create' => CreateReviewRequestRecipient::route('/create'),
            'edit' => EditReviewRequestRecipient::route('/{record}/edit'),
        ];
    }

    public static function canAccess(): bool
    {
        if (Filament::getTenant() === null || auth()->user() === null) {
            return false;
        }

        return app(TenantPermissionService::class)->tenantUserHasPermissionTo(Filament::getTenant(), auth()->user(), TenancyPermissionConstants::PERMISSION_VIEW_REVIEW_REQUESTS);
    }

    public static function getNavigationGroup(): ?string
    {
        return __('Growth Assets');
    }

    public static function getNavigationLabel(): string
    {
        return __('Review Request Recipients');
    }
}
