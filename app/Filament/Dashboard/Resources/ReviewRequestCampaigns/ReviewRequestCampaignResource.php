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
use App\Filament\Dashboard\Resources\ReviewRequestSendingSettings\ReviewRequestSendingSettingResource;
use App\Filament\Dashboard\Support\GreplioActionStyle;
use App\Filament\Dashboard\Support\LocationScopedDashboardResource;
use App\Models\ReviewRequestAsset;
use App\Models\ReviewRequestCampaign;
use App\Models\ReviewRequestSendingSetting;
use App\Models\ReviewRequestTemplate;
use App\Services\Greplio\ReviewRequestCampaignCustomerStateService;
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
use Filament\Support\Enums\Alignment;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\HtmlString;

class ReviewRequestCampaignResource extends Resource
{
    protected static ?string $model = ReviewRequestCampaign::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedPaperAirplane;

    protected static ?int $navigationSort = 10;

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make(__('Campaign'))
                ->description(__('Choose where and how this request will be sent.'))
                ->schema([
                    Grid::make(2)->schema([
                        Select::make('location_id')
                            ->label(__('Location'))
                            ->helperText(__('Greplio uses this location’s review link.'))
                            ->options(fn () => LocationScopedDashboardResource::locationOptions())
                            ->required()
                            ->searchable()
                            ->live()
                            ->afterStateUpdated(fn (Set $set, ?int $state, Get $get): mixed => self::resolveReviewUrlState($set, $state, $get)),
                        Select::make('channel')
                            ->label(__('Channel'))
                            ->options(ReviewRequestChannel::options())
                            ->required()
                            ->default(ReviewRequestChannel::EMAIL)
                            ->live(),
                        TextInput::make('name')
                            ->label(__('Campaign name'))
                            ->helperText(__('Use a clear internal name.'))
                            ->required()
                            ->maxLength(255),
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
                    Section::make(__('Advanced'))
                        ->description(__('Optional: use a QR review asset or a different public review link.'))
                        ->collapsible()
                        ->collapsed()
                        ->schema([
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
                                ->afterStateUpdated(fn (Set $set, mixed $state, Get $get): mixed => self::resolveReviewUrlState($set, $get('location_id'), $get))
                                ->columnSpanFull(),
                            TextInput::make('manual_review_url_override')
                                ->label(__('Advanced review link override'))
                                ->helperText(__('Use only for a different public review link.'))
                                ->url()
                                ->live(onBlur: true)
                                ->afterStateUpdated(fn (Set $set, mixed $state, Get $get): mixed => self::resolveReviewUrlState($set, $get('location_id'), $get))
                                ->columnSpanFull(),
                        ])
                        ->columnSpanFull(),
                ])
                ->columnSpanFull(),
            Section::make(__('Message'))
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
            Section::make(__('Customers'))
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
            Section::make(__('Next steps'))
                ->description(__('Leads and sending are available after the campaign is created.'))
                ->visible(fn (?ReviewRequestCampaign $record): bool => $record === null)
                ->schema([
                    View::make('filament.dashboard.review-request-contact-step')
                        ->viewData([
                            'sampleCsvContent' => app(ReviewRequestSampleCsvService::class)->content(),
                        ]),
                ])
                ->columnSpanFull(),
            Section::make(__('Review & send'))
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
                ->collapsible()
                ->collapsed()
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
                TextColumn::make('name')
                    ->label(__('Campaign'))
                    ->searchable()
                    ->sortable()
                    ->weight('medium'),
                TextColumn::make('location.name')
                    ->label(__('Location'))
                    ->tooltip(__('The monitored location this campaign belongs to.'))
                    ->sortable(),
                TextColumn::make('customer_recipients')
                    ->label(__('Recipients'))
                    ->state(fn (ReviewRequestCampaign $record): string => self::customerState($record)['recipients_label'])
                    ->tooltip(__('Customers prepared for this campaign and how many already received it.')),
                TextColumn::make('channel')
                    ->label(__('Channel'))
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => ReviewRequestChannel::options()[$state] ?? $state),
                TextColumn::make('customer_status')
                    ->label(__('Status'))
                    ->badge()
                    ->state(fn (ReviewRequestCampaign $record): string => self::customerState($record)['label'])
                    ->color(fn (ReviewRequestCampaign $record): string => self::customerState($record)['color'])
                    ->tooltip(__('One customer-facing state for this campaign.')),
                TextColumn::make('last_activity')
                    ->label(__('Last activity'))
                    ->state(fn (ReviewRequestCampaign $record): string => self::customerState($record)['last_activity_label'])
                    ->sortable(['last_sent_at', 'scheduled_at', 'updated_at']),
            ])
            ->recordAction('view')
            ->recordActions([
                self::primaryAction(),
                self::viewAction(),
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
                ])
                    ->label(__('More actions'))
                    ->icon('heroicon-o-ellipsis-vertical')
                    ->iconButton(),
            ])
            ->recordActionsAlignment(Alignment::End->value)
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
                        ->label(__('Create first campaign'))
                        ->url(fn (): string => static::getUrl('create'))
                        ->visible(fn (): bool => static::canCreate())
                        ->button()
                ),
                GreplioActionStyle::secondary(
                    Action::make('sendingSetup')
                        ->label(__('Set up sending'))
                        ->url(fn (): string => static::sendingSettingsUrl())
                ),
            ])
            ->emptyStateHeading(__('Ask recent customers for honest feedback.'))
            ->emptyStateDescription(__('Greplio prepares a review request, you review it, then it goes to customers who gave permission.'))
            ->defaultSort('updated_at', 'desc');
    }

    /**
     * Step 32A — the single customer workflow state for one campaign.
     *
     * @return array{key: string, label: string, color: string, action: string, action_label: string, recipients_label: string, prepared_recipients: int, sent_count: int, failed_count: int, last_activity_at: \DateTimeInterface|null, last_activity_label: string, sender_ready: bool, sender_label: string, compliance_ready: bool, review_link_ready: bool}
     */
    public static function customerState(ReviewRequestCampaign $record): array
    {
        $tenant = Filament::getTenant() ?? $record->tenant;

        return app(ReviewRequestCampaignCustomerStateService::class)->state($record, $tenant);
    }

    /**
     * Exactly one obvious next action per campaign state.
     */
    public static function primaryAction(): Action
    {
        return Action::make('primaryAction')
            ->label(fn (ReviewRequestCampaign $record): string => self::customerState($record)['action_label'])
            ->icon(fn (ReviewRequestCampaign $record): string => self::primaryActionIcon(self::customerState($record)['action']))
            ->color(fn (ReviewRequestCampaign $record): string => self::customerState($record)['action'] === ReviewRequestCampaignCustomerStateService::ACTION_REVIEW_AND_SEND
                ? 'primary'
                : 'gray')
            ->button()
            ->visible(fn (ReviewRequestCampaign $record): bool => auth()->user()?->can('update', $record) ?? false)
            ->url(fn (ReviewRequestCampaign $record): string => self::primaryActionUrl($record));
    }

    /**
     * The right slide-over: the same KISS structure as Reviews, Google Profile
     * Health and Local Visibility. Pure database reads, zero provider calls.
     */
    public static function viewAction(): Action
    {
        return Action::make('view')
            ->label(__('Campaign details'))
            ->icon('heroicon-o-eye')
            ->iconButton()
            ->tooltip(__('Open the campaign details drawer.'))
            ->slideOver()
            ->modalWidth('4xl')
            ->modalHeading(fn (ReviewRequestCampaign $record): string => self::drawerHeading($record))
            ->modalDescription(fn (ReviewRequestCampaign $record): string => self::drawerSubheading($record))
            ->modalSubmitAction(false)
            ->modalCancelActionLabel(__('Close'))
            ->schema(fn (ReviewRequestCampaign $record): array => self::drawerSections($record))
            ->extraModalFooterActions(fn (ReviewRequestCampaign $record): array => self::drawerFooterActions($record));
    }

    private static function drawerHeading(ReviewRequestCampaign $record): string
    {
        return (string) $record->name;
    }

    private static function drawerSubheading(ReviewRequestCampaign $record): string
    {
        return __(':location · :status', [
            'location' => self::drawerLocationLabel($record),
            'status' => self::customerState($record)['label'],
        ]);
    }

    private static function drawerLocationLabel(ReviewRequestCampaign $record): string
    {
        $location = $record->location?->getAttribute('name');

        return is_string($location) && $location !== '' ? $location : __('No location');
    }

    /**
     * @return array<int, Section>
     */
    private static function drawerSections(ReviewRequestCampaign $record): array
    {
        $state = self::customerState($record);
        $setting = $record->tenant?->reviewRequestSendingSetting;

        return [
            Section::make(__('Campaign'))
                ->schema([
                    Placeholder::make('drawer_location')->label(__('Location'))->content(self::drawerLocationLabel($record)),
                    Placeholder::make('drawer_status')->label(__('Status'))->content($state['label']),
                    Placeholder::make('drawer_channel')->label(__('Channel'))->content(ReviewRequestChannel::options()[$record->channel] ?? $record->channel),
                ])
                ->columns(3),
            Section::make(__('Summary'))
                ->schema([
                    Placeholder::make('drawer_summary_channel')->label(__('Channel'))->content(ReviewRequestChannel::options()[$record->channel] ?? $record->channel),
                    Placeholder::make('drawer_summary_recipients')->label(__('Recipients'))->content($state['recipients_label']),
                    Placeholder::make('drawer_summary_sender')->label(__('Sender readiness'))->content($state['sender_label']),
                ])
                ->columns(3),
            Section::make(__('Recipients'))
                ->schema([
                    Placeholder::make('drawer_recipients_selected')->label(__('Selected'))->content((string) $state['prepared_recipients']),
                    Placeholder::make('drawer_recipients_sent')->label(__('Sent'))->content((string) $state['sent_count']),
                    Placeholder::make('drawer_recipients_pending')->label(__('Pending'))->content((string) (int) $record->eligible_recipients_count),
                ])
                ->columns(3),
            Section::make(__('Message'))
                ->schema([
                    Placeholder::make('drawer_message_subject')
                        ->label(__('Subject'))
                        ->visible(filled($record->subject))
                        ->content((string) $record->subject),
                    Placeholder::make('drawer_message_body')
                        ->label(__('What customers will read'))
                        ->columnSpanFull()
                        ->content(new HtmlString(
                            '<div class="whitespace-pre-wrap text-sm text-gray-950 dark:text-white">'.e((string) $record->message_body).'</div>'
                        )),
                ]),
            Section::make(__('Review destination'))
                ->schema([
                    Placeholder::make('drawer_review_destination')
                        ->label(__('Google review link'))
                        ->columnSpanFull()
                        ->content(fn (): HtmlString => filled($record->review_url)
                            ? new HtmlString('<a class="fi-link" href="'.e((string) $record->review_url).'" target="_blank" rel="noopener noreferrer">'.e($record->review_url).'</a>')
                            : new HtmlString(e(__('No review link yet. Add one before sending.')))),
                ]),
            Section::make(__('Sending'))
                ->schema([
                    Placeholder::make('drawer_sender_identity')
                        ->label(__('Sender identity'))
                        ->content(self::senderIdentityLabel($record, $setting)),
                    Placeholder::make('drawer_scheduled_at')
                        ->label(__('Scheduled for'))
                        ->visible($record->scheduled_at !== null)
                        ->content(self::formatTimestamp($record->scheduledAtInTimezone())),
                ])
                ->columns(2),
            Section::make(__('Results'))
                ->schema([
                    Placeholder::make('drawer_results_sent')->label(__('Sent'))->content((string) $state['sent_count']),
                    Placeholder::make('drawer_results_failed')->label(__('Failed'))->content((string) $state['failed_count']),
                    Placeholder::make('drawer_results_skipped')->label(__('Skipped'))->content((string) (int) $record->skipped_count),
                    Placeholder::make('drawer_results_completed')
                        ->label(__('Completed'))
                        ->visible($record->campaign_completed_at !== null)
                        ->content(self::formatTimestamp($record->getAttribute('campaign_completed_at'))),
                ])
                ->columns(4),
        ];
    }

    /**
     * @return array<int, Action>
     */
    private static function drawerFooterActions(ReviewRequestCampaign $record): array
    {
        if (! (auth()->user()?->can('update', $record) ?? false)) {
            return [];
        }

        return [
            self::primaryAction()
                ->name('drawerPrimaryAction')
                ->color('primary'),
        ];
    }

    private static function primaryActionUrl(ReviewRequestCampaign $record): string
    {
        return match (self::customerState($record)['action']) {
            ReviewRequestCampaignCustomerStateService::ACTION_FINISH_SETUP,
            ReviewRequestCampaignCustomerStateService::ACTION_FIX_SENDER,
            ReviewRequestCampaignCustomerStateService::ACTION_ACKNOWLEDGE_COMPLIANCE => self::sendingSettingsUrl(),
            default => static::getUrl('edit', ['record' => $record]),
        };
    }

    private static function primaryActionIcon(string $action): string
    {
        return match ($action) {
            ReviewRequestCampaignCustomerStateService::ACTION_REVIEW_AND_SEND => 'heroicon-o-paper-airplane',
            ReviewRequestCampaignCustomerStateService::ACTION_ADD_CUSTOMERS => 'heroicon-o-user-plus',
            ReviewRequestCampaignCustomerStateService::ACTION_ADD_REVIEW_LINK => 'heroicon-o-link',
            ReviewRequestCampaignCustomerStateService::ACTION_REVIEW_CAMPAIGN,
            ReviewRequestCampaignCustomerStateService::ACTION_VIEW_CAMPAIGN => 'heroicon-o-eye',
            ReviewRequestCampaignCustomerStateService::ACTION_VIEW_RESULTS => 'heroicon-o-chart-bar',
            ReviewRequestCampaignCustomerStateService::ACTION_VIEW_SCHEDULE => 'heroicon-o-calendar-days',
            ReviewRequestCampaignCustomerStateService::ACTION_REVIEW_PROBLEM => 'heroicon-o-exclamation-triangle',
            default => 'heroicon-o-wrench-screwdriver',
        };
    }

    /**
     * Sender identity is customer-facing (name, address, number) and never a
     * stored secret.
     */
    private static function senderIdentityLabel(ReviewRequestCampaign $record, ?ReviewRequestSendingSetting $setting): string
    {
        if ($setting === null) {
            return __('Sender not configured yet');
        }

        if ($record->channel === ReviewRequestChannel::SMS) {
            return (string) ($setting->twilio_from_number ?? $setting->sms_from_number ?? __('Not set'));
        }

        $identity = trim(((string) ($setting->from_name ?? '')).' '.((string) ($setting->from_email ?? '')));

        return $identity === '' ? __('Not set') : $identity;
    }

    private static function formatTimestamp(mixed $value): string
    {
        $format = (string) config('app.datetime_format', 'M j, Y H:i');

        if ($value instanceof \DateTimeInterface) {
            return $value->format($format);
        }

        if (is_string($value) && $value !== '') {
            return Carbon::parse($value)->format($format);
        }

        return '';
    }

    public static function sendingSettingsUrl(): string
    {
        $setting = ReviewRequestSendingSetting::query()
            ->where('tenant_id', Filament::getTenant()?->getKey())
            ->first();

        if ($setting === null) {
            return ReviewRequestSendingSettingResource::getUrl('create');
        }

        return ReviewRequestSendingSettingResource::getUrl('edit', ['record' => $setting]);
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
