<?php

namespace App\Filament\Dashboard\Resources\ReviewRequestCampaigns;

use App\Constants\ReviewRequestCampaignStatus;
use App\Constants\ReviewRequestChannel;
use App\Constants\ReviewRequestChannelPreference;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\ReviewRequestCampaigns\Pages\CreateReviewRequestCampaign;
use App\Filament\Dashboard\Resources\ReviewRequestCampaigns\Pages\EditReviewRequestCampaign;
use App\Filament\Dashboard\Resources\ReviewRequestCampaigns\Pages\ListReviewRequestCampaigns;
use App\Models\Location;
use App\Models\ReviewRequestAsset;
use App\Models\ReviewRequestCampaign;
use App\Models\ReviewRequestTemplate;
use App\Services\Greplio\ReviewRequestCampaignService;
use App\Services\Greplio\ReviewRequestRecipientImportService;
use App\Services\Greplio\ReviewRequestReviewLinkResolver;
use App\Services\Greplio\ReviewRequestSampleCsvService;
use App\Services\TenantPermissionService;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class ReviewRequestCampaignResource extends Resource
{
    protected static ?string $model = ReviewRequestCampaign::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedPaperAirplane;

    protected static ?int $navigationSort = 12;

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make(__('Campaign'))
                ->schema([
                    Grid::make(2)->schema([
                        TextInput::make('name')->required()->maxLength(255),
                        Select::make('channel')->options(ReviewRequestChannel::options())->required()->default(ReviewRequestChannel::EMAIL)->live(),
                        Select::make('location_id')
                            ->label(__('Location'))
                            ->options(fn () => Location::query()->where('tenant_id', Filament::getTenant()->id)->orderBy('name')->pluck('name', 'id')->toArray())
                            ->required()
                            ->searchable()
                            ->live()
                            ->afterStateUpdated(function (Set $set, ?int $state, Get $get): void {
                                if ($state === null) {
                                    return;
                                }

                                $location = Location::query()->where('tenant_id', Filament::getTenant()->id)->find($state);
                                $asset = filled($get('review_request_asset_id')) ? ReviewRequestAsset::query()->find($get('review_request_asset_id')) : null;
                                $resolved = $location === null ? null : app(ReviewRequestReviewLinkResolver::class)->resolveForLocation($location, $asset, $get('manual_review_url_override'));
                                $set('review_url', $resolved['url'] ?? null);
                                $set('review_url_source', $resolved['source'] ?? null);
                            }),
                        Select::make('review_request_asset_id')
                            ->label(__('Review Request Asset'))
                            ->options(fn (Get $get) => ReviewRequestAsset::query()
                                ->where('tenant_id', Filament::getTenant()->id)
                                ->when($get('location_id'), fn ($query, $locationId) => $query->where('location_id', $locationId))
                                ->orderByDesc('is_default')
                                ->pluck('review_link', 'id')
                                ->toArray())
                            ->searchable()
                            ->nullable()
                            ->live(),
                        Select::make('review_request_template_id')
                            ->label(__('Template'))
                            ->options(fn (Get $get) => ReviewRequestTemplate::query()
                                ->where('tenant_id', Filament::getTenant()->id)
                                ->where('channel', $get('channel') ?: ReviewRequestChannel::EMAIL)
                                ->where(function ($query) use ($get): void {
                                    $query->whereNull('location_id');
                                    if ($get('location_id')) {
                                        $query->orWhere('location_id', $get('location_id'));
                                    }
                                })
                                ->pluck('name', 'id')
                                ->toArray())
                            ->searchable()
                            ->nullable()
                            ->live()
                            ->afterStateUpdated(function (Set $set, ?int $state): void {
                                $template = $state === null ? null : ReviewRequestTemplate::query()->find($state);

                                if ($template !== null) {
                                    $set('subject', $template->subject);
                                    $set('message_body', $template->body);
                                }
                            }),
                        TextInput::make('subject')->visible(fn (Get $get): bool => $get('channel') === ReviewRequestChannel::EMAIL)->maxLength(255),
                        TextInput::make('review_url')->label(__('Resolved Review Link'))->disabled()->dehydrated()->url()->columnSpanFull(),
                        TextInput::make('manual_review_url_override')
                            ->label(__('Advanced: override review link for this campaign.'))
                            ->url()
                            ->dehydrated(false)
                            ->columnSpanFull(),
                        Textarea::make('message_body')->required()->rows(6)->columnSpanFull(),
                    ]),
                ])->columnSpanFull(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')->searchable()->sortable(),
                TextColumn::make('location.name')->label(__('Location'))->sortable(),
                TextColumn::make('channel')->badge()->formatStateUsing(fn (string $state): string => ReviewRequestChannel::options()[$state] ?? $state),
                TextColumn::make('status')->badge()->formatStateUsing(fn (string $state): string => ReviewRequestCampaignStatus::options()[$state] ?? $state),
                TextColumn::make('total_recipients')->label(__('Total'))->sortable(),
                TextColumn::make('sent_count')->label(__('Sent'))->sortable(),
                TextColumn::make('skipped_count')->label(__('Skipped'))->sortable(),
                TextColumn::make('failed_count')->label(__('Failed'))->sortable(),
                TextColumn::make('last_sent_at')->dateTime(config('app.datetime_format'))->sortable(),
            ])
            ->recordActions([
                Action::make('preview')
                    ->modalHeading(__('Preview Messages'))
                    ->modalContent(fn (ReviewRequestCampaign $record) => view('filament.dashboard.review-request-preview', [
                        'messages' => app(ReviewRequestCampaignService::class)->preview($record),
                    ])),
                Action::make('addRecipient')
                    ->label(__('Add Recipient'))
                    ->schema(self::recipientActionSchema())
                    ->action(fn (ReviewRequestCampaign $record, array $data) => app(ReviewRequestCampaignService::class)->addRecipient($record, $data)),
                Action::make('importCsv')
                    ->label(__('Import CSV'))
                    ->schema([
                        Textarea::make('csv_content')->label(__('CSV Content'))->required()->rows(10),
                    ])
                    ->action(function (ReviewRequestCampaign $record, array $data): void {
                        $summary = app(ReviewRequestRecipientImportService::class)->import($record->tenant, $record->location, (string) $data['csv_content']);
                        $record->location->reviewRequestRecipients()->whereDoesntHave('campaignRecipients', fn ($query) => $query->where('campaign_id', $record->id))->get()
                            ->each(fn ($recipient) => app(ReviewRequestCampaignService::class)->attachRecipient($record, $recipient));
                        Notification::make()->title(__('Imported :count recipients', ['count' => $summary['imported_rows']]))->success()->send();
                    }),
                Action::make('sampleCsv')
                    ->label(__('Download Sample CSV'))
                    ->action(fn () => response()->streamDownload(
                        fn () => print app(ReviewRequestSampleCsvService::class)->content(),
                        'review-request-recipients-sample.csv',
                        ['Content-Type' => 'text/csv'],
                    )),
                Action::make('send')
                    ->requiresConfirmation()
                    ->visible(fn (ReviewRequestCampaign $record): bool => $record->status === ReviewRequestCampaignStatus::READY)
                    ->action(fn (ReviewRequestCampaign $record) => app(ReviewRequestCampaignService::class)->sendCampaign($record, auth()->user())),
                Action::make('cancel')
                    ->requiresConfirmation()
                    ->visible(fn (ReviewRequestCampaign $record): bool => in_array($record->status, [ReviewRequestCampaignStatus::DRAFT, ReviewRequestCampaignStatus::READY], true))
                    ->action(fn (ReviewRequestCampaign $record) => $record->update(['status' => ReviewRequestCampaignStatus::CANCELLED])),
                EditAction::make(),
            ])
            ->defaultSort('updated_at', 'desc');
    }

    /**
     * @return array<int, mixed>
     */
    public static function recipientActionSchema(): array
    {
        return [
            Grid::make(2)->schema([
                TextInput::make('first_name')->maxLength(255),
                TextInput::make('last_name')->maxLength(255),
                TextInput::make('email')->email()->maxLength(255),
                TextInput::make('phone')->tel()->maxLength(40),
                Toggle::make('email_consent')->label(__('Email Consent')),
                Toggle::make('sms_consent')->label(__('SMS Consent')),
                Select::make('channel_preference')->options(ReviewRequestChannelPreference::options())->default(ReviewRequestChannelPreference::BOTH),
            ]),
        ];
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with('location')->where('tenant_id', Filament::getTenant()->id);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListReviewRequestCampaigns::route('/'),
            'create' => CreateReviewRequestCampaign::route('/create'),
            'edit' => EditReviewRequestCampaign::route('/{record}/edit'),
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
        return __('Review Request Campaigns');
    }
}
