<?php

namespace App\Filament\Dashboard\Resources\ReviewRequestCampaigns;

use App\Constants\ReviewRequestCampaignStatus;
use App\Constants\ReviewRequestChannel;
use App\Constants\ReviewRequestChannelPreference;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\ReviewRequestCampaigns\Pages\CreateReviewRequestCampaign;
use App\Filament\Dashboard\Resources\ReviewRequestCampaigns\Pages\EditReviewRequestCampaign;
use App\Filament\Dashboard\Resources\ReviewRequestCampaigns\Pages\ImportReviewRequestCampaignLeads;
use App\Filament\Dashboard\Resources\ReviewRequestCampaigns\Pages\ListReviewRequestCampaigns;
use App\Filament\Dashboard\Resources\ReviewRequestCampaigns\RelationManagers\CampaignRecipientsRelationManager;
use App\Filament\Dashboard\Support\GreplioActionStyle;
use App\Filament\Dashboard\Support\LocationScopedDashboardResource;
use App\Models\ReviewRequestAsset;
use App\Models\ReviewRequestCampaign;
use App\Models\ReviewRequestTemplate;
use App\Services\Greplio\ReviewRequestCampaignService;
use App\Services\Greplio\ReviewRequestDefaultTemplateService;
use App\Services\Greplio\ReviewRequestLeadExportService;
use App\Services\Greplio\ReviewRequestReviewLinkResolver;
use App\Services\Greplio\ReviewRequestSampleCsvService;
use App\Services\Greplio\ReviewRequestSendingReadinessService;
use App\Services\TenantPermissionService;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkAction;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

class ReviewRequestCampaignResource extends Resource
{
    protected static ?string $model = ReviewRequestCampaign::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedPaperAirplane;

    protected static ?int $navigationSort = 10;

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make(__('Step 1: Campaign'))
                ->description(__('Choose where and how this request will be sent.'))
                ->schema([
                    Grid::make(2)->schema([
                        TextInput::make('name')
                            ->label(__('Campaign name'))
                            ->helperText(__('Use a clear internal name.'))
                            ->required()
                            ->maxLength(255),
                        Select::make('channel')
                            ->label(__('Channel'))
                            ->options(ReviewRequestChannel::options())
                            ->required()
                            ->default(ReviewRequestChannel::EMAIL)
                            ->live(),
                        Select::make('location_id')
                            ->label(__('Location'))
                            ->helperText(__('Greplio uses this location’s review link.'))
                            ->options(fn () => LocationScopedDashboardResource::locationOptions())
                            ->required()
                            ->searchable()
                            ->live()
                            ->afterStateUpdated(fn (Set $set, ?int $state, Get $get): mixed => self::resolveReviewUrlState($set, $state, $get)),
                        Select::make('review_request_asset_id')
                            ->label(__('Review Request Asset'))
                            ->helperText(__('Optional. Use a matching QR review asset.'))
                            ->options(fn (Get $get) => ReviewRequestAsset::query()
                                ->where('tenant_id', Filament::getTenant()->id)
                                ->when($get('location_id'), fn ($query, $locationId) => $query->where('location_id', $locationId))
                                ->orderByDesc('is_default')
                                ->pluck('review_link', 'id')
                                ->toArray())
                            ->searchable()
                            ->nullable()
                            ->live()
                            ->afterStateUpdated(fn (Set $set, mixed $state, Get $get): mixed => self::resolveReviewUrlState($set, $get('location_id'), $get)),
                        TextInput::make('review_url')
                            ->label(__('Review link preview'))
                            ->helperText(__('Required before sending.'))
                            ->disabled()
                            ->dehydrated()
                            ->url()
                            ->columnSpanFull(),
                        Placeholder::make('review_link_source_label')
                            ->label(__('Review link source'))
                            ->content(fn (Get $get): string => self::reviewLinkSourceLabel($get('review_url_source')))
                            ->visible(fn (Get $get): bool => filled($get('review_url')))
                            ->columnSpanFull(),
                        TextInput::make('review_url_source')
                            ->hidden()
                            ->dehydrated(),
                    ]),
                    Callout::make(__('This location does not have a review link yet.'))
                        ->description(__('Create a QR review asset or add a Google review link before sending.'))
                        ->warning()
                        ->visible(fn (Get $get): bool => filled($get('location_id')) && blank($get('review_url'))),
                    Section::make(__('Advanced review link override'))
                        ->description(__('Use only for a different public review link.'))
                        ->collapsible()
                        ->collapsed()
                        ->schema([
                            TextInput::make('manual_review_url_override')
                                ->label(__('Advanced: override review link for this campaign.'))
                                ->url()
                                ->live(onBlur: true)
                                ->afterStateUpdated(fn (Set $set, mixed $state, Get $get): mixed => self::resolveReviewUrlState($set, $get('location_id'), $get))
                                ->columnSpanFull(),
                        ])
                        ->columnSpanFull(),
                ])
                ->columnSpanFull(),
            Section::make(__('Step 2: Message'))
                ->description(__('Start from a template, then review before sending.'))
                ->schema([
                    Select::make('review_request_template_id')
                        ->label(__('Template'))
                        ->helperText(__('Never offer rewards or ask only happy customers for reviews.'))
                        ->options(function (Get $get): array {
                            app(ReviewRequestDefaultTemplateService::class)->ensureForTenant(Filament::getTenant());

                            return ReviewRequestTemplate::query()
                                ->where('tenant_id', Filament::getTenant()->id)
                                ->where('channel', $get('channel') ?: ReviewRequestChannel::EMAIL)
                                ->where(function ($query) use ($get): void {
                                    $query->whereNull('location_id');
                                    if ($get('location_id')) {
                                        $query->orWhere('location_id', $get('location_id'));
                                    }
                                })
                                ->orderByDesc('is_default')
                                ->orderBy('name')
                                ->pluck('name', 'id')
                                ->toArray();
                        })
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
                    TextInput::make('subject')
                        ->label(__('Email subject'))
                        ->visible(fn (Get $get): bool => $get('channel') === ReviewRequestChannel::EMAIL)
                        ->maxLength(255),
                    Textarea::make('message_body')
                        ->label(__('Message body'))
                        ->helperText(__('Use {{Review Link}} where the review button should appear. Do not offer rewards or ask only happy customers for reviews.'))
                        ->required()
                        ->rows(6)
                        ->columnSpanFull(),
                    Callout::make(__('Compliance reminder'))
                        ->description(__('Do not ask only happy customers, do not offer incentives, and do not ask for 5-star reviews.'))
                        ->info(),
                ])
                ->columnSpanFull(),
            Section::make(__('Step 2: Leads'))
                ->description(__('Import or add consented leads for this campaign.'))
                ->visible(fn (?ReviewRequestCampaign $record): bool => $record !== null)
                ->schema([
                    View::make('filament.dashboard.review-request-quick-actions')
                        ->viewData(fn (?ReviewRequestCampaign $record): array => [
                            'record' => $record,
                        ]),
                    Placeholder::make('leads_hint')
                        ->label(__('Manage leads'))
                        ->content(__('Use the Leads table below to import, add, select, and manage leads for this campaign.')),
                ])
                ->columnSpanFull(),
            Section::make(__('Step 3: Next steps'))
                ->description(__('Leads and sending are available after the campaign is created.'))
                ->visible(fn (?ReviewRequestCampaign $record): bool => $record === null)
                ->schema([
                    View::make('filament.dashboard.review-request-contact-step')
                        ->viewData([
                            'sampleCsvContent' => app(ReviewRequestSampleCsvService::class)->content(),
                        ]),
                ])
                ->columnSpanFull(),
            Section::make(__('Step 3: Review and send'))
                ->visible(fn (?ReviewRequestCampaign $record): bool => $record !== null)
                ->description(__('Send or schedule when every item is ready.'))
                ->schema([
                    View::make('filament.dashboard.review-request-send-step'),
                    Callout::make(__('Sending is not ready yet'))
                        ->description(fn (?ReviewRequestCampaign $record): string => self::firstReadinessError($record))
                        ->warning()
                        ->visible(fn (?ReviewRequestCampaign $record): bool => $record !== null && ! self::readiness($record)['is_ready']),
                    Callout::make(__('Ready to send'))
                        ->description(fn (?ReviewRequestCampaign $record): string => __('Ready to send to :count selected leads.', [
                            'count' => self::readiness($record)['selected_eligible_leads_count'] ?? 0,
                        ]))
                        ->success()
                        ->visible(fn (?ReviewRequestCampaign $record): bool => $record !== null && self::readiness($record)['is_ready']),
                ])
                ->columnSpanFull(),
            Section::make(__('Readiness checklist'))
                ->visible(fn (?ReviewRequestCampaign $record): bool => $record !== null)
                ->description(__('Confirm each item before sending or scheduling.'))
                ->schema([
                    Grid::make(2)->schema([
                        Placeholder::make('sender_configured')
                            ->label(__('Sender configured'))
                            ->content(fn (?ReviewRequestCampaign $record): string => self::readinessMessage($record, 'sender_configured')),
                        Placeholder::make('review_link_available')
                            ->label(__('Review link available'))
                            ->content(fn (?ReviewRequestCampaign $record): string => self::readinessMessage($record, 'review_link_available')),
                        Placeholder::make('message_compliant')
                            ->label(__('Message compliant'))
                            ->content(fn (?ReviewRequestCampaign $record): string => self::readinessMessage($record, 'message_compliant')),
                        Placeholder::make('compliance_acknowledged')
                            ->label(__('Compliance acknowledged'))
                            ->content(fn (?ReviewRequestCampaign $record): string => self::readinessMessage($record, 'compliance_acknowledged')),
                        Placeholder::make('selected_eligible_leads')
                            ->label(__('Selected eligible leads'))
                            ->content(fn (?ReviewRequestCampaign $record): string => self::readinessMessage($record, 'selected_eligible_leads')),
                        Placeholder::make('scheduled_time')
                            ->label(__('Scheduled time'))
                            ->content(fn (?ReviewRequestCampaign $record): string => self::readinessMessage($record, 'scheduled_time')),
                    ]),
                ])
                ->columnSpanFull(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')->searchable()->sortable(),
                TextColumn::make('location.name')->label(__('Location'))->tooltip(__('The monitored location this item belongs to.'))->sortable(),
                TextColumn::make('channel')->badge()->formatStateUsing(fn (string $state): string => ReviewRequestChannel::options()[$state] ?? $state),
                TextColumn::make('status')
                    ->tooltip(__('Shows whether this campaign is ready, waiting, complete, or needs attention.'))
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => ReviewRequestCampaignStatus::options()[$state] ?? $state)
                    ->color(fn (string $state): string => match ($state) {
                        ReviewRequestCampaignStatus::DRAFT => 'gray',
                        ReviewRequestCampaignStatus::SCHEDULED => 'info',
                        ReviewRequestCampaignStatus::READY, ReviewRequestCampaignStatus::SENDING => 'warning',
                        ReviewRequestCampaignStatus::COMPLETED => 'success',
                        ReviewRequestCampaignStatus::FAILED, ReviewRequestCampaignStatus::CANCELLED => 'danger',
                        default => 'gray',
                    }),
                TextColumn::make('approval_state')
                    ->label(__('Approval'))
                    ->state(fn (ReviewRequestCampaign $record): string => $record->approved_at !== null
                        ? __('Approved :at', ['at' => $record->approved_at->format(config('app.date_format', 'Y-m-d'))])
                        : __('Awaiting approval'))
                    ->badge()
                    ->color(fn (ReviewRequestCampaign $record): string => $record->approved_at !== null ? 'success' : 'warning')
                    ->sortable(query: fn (Builder $query, string $direction): Builder => $query->orderBy('approved_at', $direction)),
                TextColumn::make('eligible_recipients_count')->label(__('Selected leads'))->tooltip(__('Customers selected for this request.'))->sortable(),
                TextColumn::make('sent_count')->label(__('Sent'))->tooltip(__('How many requests have been sent.'))->sortable(),
                TextColumn::make('scheduled_at')
                    ->label(__('Scheduled for'))
                    ->tooltip(__('When this campaign is planned to send.'))
                    ->state(fn (ReviewRequestCampaign $record): ?string => $record->scheduledAtInTimezone()?->format(config('app.datetime_format')))
                    ->sortable(),
                TextColumn::make('last_sent_at')->dateTime(config('app.datetime_format'))->sortable(),
            ])
            ->recordActions([
                ActionGroup::make([
                    EditAction::make()
                        ->label(__('Build'))
                        ->tooltip(__('Open the campaign steps: location, message, leads, readiness, and sending.'))
                        ->visible(fn (ReviewRequestCampaign $record): bool => auth()->user()?->can('update', $record) ?? false),
                    Action::make('preview')
                        ->label(__('Preview'))
                        ->modalHeading(__('Preview Messages'))
                        ->modalContent(fn (ReviewRequestCampaign $record) => view('filament.dashboard.review-request-preview', [
                            'messages' => app(ReviewRequestCampaignService::class)->preview($record),
                        ])),
                    Action::make('send')
                        ->label(__('Send Now'))
                        ->tooltip(__('Send only when sender, consent, compliance, review link, and selected leads are ready.'))
                        ->requiresConfirmation()
                        ->visible(fn (ReviewRequestCampaign $record): bool => (auth()->user()?->can('send', $record) ?? false) && in_array($record->status, [ReviewRequestCampaignStatus::DRAFT, ReviewRequestCampaignStatus::READY, ReviewRequestCampaignStatus::SCHEDULED, ReviewRequestCampaignStatus::FAILED], true))
                        ->disabled(fn (ReviewRequestCampaign $record): bool => ! app(ReviewRequestCampaignService::class)->validateReadiness($record)['is_ready'])
                        ->action(function (ReviewRequestCampaign $record): void {
                            if ($record->status === ReviewRequestCampaignStatus::DRAFT) {
                                $record->update(['status' => ReviewRequestCampaignStatus::READY]);
                            }

                            app(ReviewRequestCampaignService::class)->sendCampaign($record, auth()->user());
                        }),
                    Action::make('cancel')
                        ->requiresConfirmation()
                        ->visible(fn (ReviewRequestCampaign $record): bool => (auth()->user()?->can('update', $record) ?? false) && in_array($record->status, [ReviewRequestCampaignStatus::DRAFT, ReviewRequestCampaignStatus::READY, ReviewRequestCampaignStatus::SCHEDULED], true))
                        ->action(fn (ReviewRequestCampaign $record) => $record->update(['status' => ReviewRequestCampaignStatus::CANCELLED])),
                    Action::make('exportCampaignLeads')
                        ->label(__('Export Campaign Leads'))
                        ->tooltip(__('Download the selected leads and send status for this campaign.'))
                        ->action(fn (ReviewRequestCampaign $record) => response()->streamDownload(
                            fn () => print app(ReviewRequestLeadExportService::class)->forCampaign($record),
                            'review-request-campaign-leads.csv',
                            ['Content-Type' => 'text/csv'],
                        )),
                    DeleteAction::make()
                        ->label(__('Delete'))
                        ->visible(fn (ReviewRequestCampaign $record): bool => (auth()->user()?->can('delete', $record) ?? false) && in_array($record->status, [ReviewRequestCampaignStatus::DRAFT, ReviewRequestCampaignStatus::FAILED, ReviewRequestCampaignStatus::CANCELLED], true)),
                ]),
            ])
            ->bulkActions([
                BulkActionGroup::make([
                    GreplioActionStyle::danger(
                        BulkAction::make('deleteSelectedCampaigns')
                            ->label(__('Delete selected records'))
                            ->icon('heroicon-o-trash')
                            ->action(function (Collection $records): void {
                                $records
                                    ->filter(fn (ReviewRequestCampaign $record): bool => (auth()->user()?->can('delete', $record) ?? false)
                                        && in_array($record->status, [ReviewRequestCampaignStatus::DRAFT, ReviewRequestCampaignStatus::FAILED, ReviewRequestCampaignStatus::CANCELLED], true))
                                    ->each
                                    ->delete();
                            })
                            ->deselectRecordsAfterCompletion(),
                        __('Delete selected records?')
                    ),
                ]),
            ])
            ->emptyStateActions([
                GreplioActionStyle::primary(
                    Action::make('newCampaign')
                        ->label(__('New Campaign'))
                        ->url(fn (): string => static::getUrl('create'))
                        ->visible(fn (): bool => static::canCreate())
                        ->button()
                ),
                GreplioActionStyle::secondary(
                    Action::make('downloadSampleCsv')
                        ->label(__('Download Sample CSV'))
                        ->tooltip(__('Download the lead import format with the required columns.'))
                        ->action(fn () => response()->streamDownload(
                            fn () => print app(ReviewRequestSampleCsvService::class)->content(),
                            'review-request-recipients-sample.csv',
                            ['Content-Type' => 'text/csv'],
                        ))
                ),
            ])
            ->emptyStateHeading(__('No review request campaigns yet'))
            ->emptyStateDescription(__('Review requests help you ask eligible customers for honest feedback by email or SMS. Configure sender settings and compliance first, then create a campaign, add consented leads, preview the message, and send when ready.'))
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
                TextInput::make('phone')
                    ->tel()
                    ->helperText(__('Use international E.164 format, for example +40712345678. Do not use local format like 0712345678.'))
                    ->maxLength(40),
                Toggle::make('email_consent')->label(__('Email Consent')),
                Toggle::make('sms_consent')->label(__('SMS Consent')),
                Select::make('channel_preference')->options(ReviewRequestChannelPreference::options())->default(ReviewRequestChannelPreference::BOTH),
                Select::make('consent_source')
                    ->label(__('Consent source'))
                    ->options([
                        'manual' => __('Manual'),
                        'csv' => __('CSV'),
                        'website' => __('Website'),
                        'checkout' => __('Checkout'),
                        'imported_list' => __('Imported list'),
                        'other' => __('Other'),
                    ])
                    ->default('manual'),
                DateTimePicker::make('consented_at')
                    ->label(__('Consent date'))
                    ->helperText(__('Strongly recommended before sending.')),
                Textarea::make('consent_note')
                    ->label(__('Consent note'))
                    ->rows(3)
                    ->columnSpanFull(),
            ]),
        ];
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
            'index' => ListReviewRequestCampaigns::route('/'),
            'create' => CreateReviewRequestCampaign::route('/create'),
            'edit' => EditReviewRequestCampaign::route('/{record}/edit'),
            'import-leads' => ImportReviewRequestCampaignLeads::route('/{record}/import-leads'),
        ];
    }

    public static function getRelations(): array
    {
        return [
            CampaignRecipientsRelationManager::class,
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
        return __('Get More Reviews');
    }

    public static function getNavigationLabel(): string
    {
        return __('Review Requests');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Review Requests');
    }

    public static function getModelLabel(): string
    {
        return __('Review Request');
    }

    private static function resolveReviewUrlState(Set $set, mixed $locationId, Get $get): null
    {
        if (! filled($locationId)) {
            $set('review_url', null);
            $set('review_url_source', null);

            return null;
        }

        $location = LocationScopedDashboardResource::locations()->find($locationId);
        $asset = filled($get('review_request_asset_id')) ? ReviewRequestAsset::query()->find($get('review_request_asset_id')) : null;
        $resolved = $location === null ? null : app(ReviewRequestReviewLinkResolver::class)->resolveForLocation($location, $asset, $get('manual_review_url_override'));

        $set('review_url', $resolved['url'] ?? null);
        $set('review_url_source', $resolved['source'] ?? null);

        return null;
    }

    /**
     * @return array{is_ready: bool, selected_eligible_leads_count: int, errors: array<int, string>, warnings: array<int, string>, info: array<int, string>, checklist: array<string, array{label: string, status: string, message: string}>}
     */
    public static function readiness(?ReviewRequestCampaign $record): array
    {
        if ($record === null) {
            return [
                'is_ready' => false,
                'selected_eligible_leads_count' => 0,
                'errors' => [__('Save campaign first')],
                'warnings' => [],
                'info' => [],
                'checklist' => [],
            ];
        }

        $record = $record->fresh(['tenant']) ?? $record;

        return app(ReviewRequestSendingReadinessService::class)->check($record->tenant, $record);
    }

    /**
     * Approval readiness excludes the rollout send gate so users can
     * preview, approve, and schedule while actual dispatch stays blocked.
     *
     * @return array{is_ready: bool, selected_eligible_leads_count: int, errors: array<int, string>, warnings: array<int, string>, info: array<int, string>, checklist: array<string, array{label: string, status: string, message: string}>}
     */
    public static function approvalReadiness(?ReviewRequestCampaign $record): array
    {
        if ($record === null) {
            return [
                'is_ready' => false,
                'selected_eligible_leads_count' => 0,
                'errors' => [__('Save campaign first')],
                'warnings' => [],
                'info' => [],
                'checklist' => [],
            ];
        }

        $record = $record->fresh(['tenant']) ?? $record;

        return app(ReviewRequestSendingReadinessService::class)->checkForApproval($record->tenant, $record);
    }

    private static function readinessMessage(?ReviewRequestCampaign $record, string $key): string
    {
        if ($record === null) {
            return __('Save campaign first');
        }

        return self::readiness($record)['checklist'][$key]['message'] ?? __('Needs attention');
    }

    private static function firstReadinessError(?ReviewRequestCampaign $record): string
    {
        return self::readiness($record)['errors'][0] ?? __('Ready to send');
    }

    private static function reviewLinkSourceLabel(?string $source): string
    {
        return match ($source) {
            'manual_override' => __('Manual review link'),
            'asset', 'asset_share_link', 'location' => __('Google review request link'),
            'asset_place_id', 'location_place_id', 'identity_place_id', 'snapshot_place_id' => __('Google review link — sign-in may be required'),
            'location_cid', 'identity_cid', 'snapshot_cid', 'location_maps_url' => __('Google Maps listing link'),
            default => __('Review link'),
        };
    }
}
