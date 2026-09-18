<?php

namespace App\Filament\Dashboard\Pages;

use App\Constants\GoogleProfileHealthDismissalReason;
use App\Constants\GoogleProfileHealthIssueStatus;
use App\Constants\GoogleProfileManager;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\GooglePosts\GooglePostResource;
use App\Filament\Dashboard\Support\HasPageHelp;
use App\Filament\Dashboard\Support\LocationScopedDashboardResource;
use App\Models\GoogleProfileHealthIssue;
use App\Models\Tenant;
use App\Services\Greplio\GoogleProfileHealthService;
use App\Services\Greplio\ProfileManager\GoogleProfileHealthIssueWorkflowService;
use App\Services\Greplio\ProfileManager\GoogleProfileManagerProductionService;
use App\Services\TenantPermissionService;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Resources\Concerns\HasTabs;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\HtmlString;
use UnitEnum;

/**
 * Step 28B.1 — Google Profile Health as a simple, persistent task list.
 *
 * One row per issue: what is wrong, why it matters, how to fix it, when it was
 * detected and whether it is still open. The intelligence still comes from the
 * approved Profile Manager plans; the page only reads stored data and never
 * calls a provider.
 *
 * With `google_profile_manager_canonical_enabled` off the page renders the
 * legacy flat checklist, so the switch stays a safe rollback.
 */
class GoogleProfileHealth extends Page implements HasTable
{
    use HasPageHelp;
    use HasTabs;
    use InteractsWithTable;

    protected string $pageHelpKey = 'google_profile_health';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedHeart;

    protected static string|UnitEnum|null $navigationGroup = 'Reputation';

    protected static ?int $navigationSort = 20;

    public static function getNavigationLabel(): string
    {
        return __('Google Profile Health');
    }

    public function getTitle(): string
    {
        return __('Google Profile Health');
    }

    public function getSubheading(): string|Htmlable|null
    {
        return $this->subheadingWithHelp(__('Every issue Greplio found on your Google Business Profiles, with the steps to fix it.'));
    }

    public function getDefaultActiveTab(): string|int|null
    {
        return GoogleProfileHealthIssueStatus::NEEDS_ACTION;
    }

    public function mount(): void
    {
        $this->loadDefaultActiveTab();
    }

    public function canonicalEnabled(): bool
    {
        return app(GoogleProfileManagerProductionService::class)->enabled();
    }

    public function content(Schema $schema): Schema
    {
        if (! $this->canonicalEnabled()) {
            return $schema->components([
                View::make('filament.dashboard.profile-health.legacy-checklist')
                    ->viewData(fn (): array => [
                        'issues' => $this->issues(),
                        'createPostUrl' => $this->createGooglePostUrl(),
                    ]),
            ]);
        }

        return $schema->components([
            View::make('filament.dashboard.profile-health.pending-plans-notice')
                ->viewData(fn (): array => ['pending' => $this->pendingPlanCount()])
                ->visible(fn (): bool => $this->pendingPlanCount() > 0),
            $this->getTabsContentComponent(),
            EmbeddedTable::make(),
        ]);
    }

    /**
     * Locations whose verified facts have not produced a current plan yet.
     */
    public function pendingPlanCount(): int
    {
        $tenant = Filament::getTenant();

        if (! $tenant instanceof Tenant) {
            return 0;
        }

        return count(app(GoogleProfileManagerProductionService::class)->staleLocationIds($tenant));
    }

    /**
     * Legacy checklist rows (rollback path only).
     *
     * @return Collection<int, array{location_id: int, location_name: string, code: string, title: string, why: string, action: string, action_type: string}>
     */
    public function issues(): Collection
    {
        $tenant = Filament::getTenant();

        if (! $tenant instanceof Tenant) {
            return collect();
        }

        return app(GoogleProfileHealthService::class)->issuesForTenant((int) $tenant->getKey(), auth()->user(), $tenant);
    }

    public function createGooglePostUrl(): string
    {
        return GooglePostResource::getUrl('create', panel: 'dashboard');
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(function (): Builder {
                if (Filament::getTenant() === null) {
                    return GoogleProfileHealthIssue::query()->whereRaw('1 = 0');
                }

                return LocationScopedDashboardResource::scope(GoogleProfileHealthIssue::query());
            })
            ->modifyQueryUsing(fn (Builder $query): Builder => $this->modifyQueryWithActiveTab($query))
            ->columns([
                TextColumn::make('location_name')
                    ->label(__('Location'))
                    ->weight('semibold')
                    ->state(fn (GoogleProfileHealthIssue $record): string => (string) ($record->location?->name ?? ''))
                    ->searchable(query: fn (Builder $query, string $search): Builder => $query
                        ->whereHas('location', fn (Builder $locationQuery): Builder => $locationQuery->where('name', 'like', '%'.$search.'%')))
                    ->extraCellAttributes(['class' => 'min-w-[9rem] align-top']),
                TextColumn::make('title')
                    ->label(__('Issue'))
                    ->wrap()
                    ->searchable()
                    ->weight(fn (GoogleProfileHealthIssue $record): string => $record->issue_role === GoogleProfileHealthIssue::ROLE_FIX_FIRST ? 'semibold' : 'normal')
                    ->extraCellAttributes(['class' => 'min-w-0 align-top md:min-w-[13rem]']),
                TextColumn::make('why_it_matters')
                    ->label(__('Why it matters'))
                    ->wrap()
                    ->lineClamp(3)
                    ->searchable()
                    ->visibleFrom('md')
                    ->extraCellAttributes(['class' => 'min-w-0 align-top lg:min-w-[14rem]']),
                TextColumn::make('how_to_fix_summary')
                    ->label(__('How to fix'))
                    ->wrap()
                    ->lineClamp(2)
                    ->searchable()
                    ->visibleFrom('lg')
                    ->extraCellAttributes(['class' => 'min-w-0 align-top lg:min-w-[14rem]']),
                TextColumn::make('first_detected_at')
                    ->label(__('Detected'))
                    ->state(fn (GoogleProfileHealthIssue $record): string => self::detectedLabel($record))
                    ->tooltip(fn (GoogleProfileHealthIssue $record): string => self::timestampLabel($record->first_detected_at))
                    ->extraCellAttributes(['class' => 'whitespace-nowrap align-top']),
                TextColumn::make('status')
                    ->label(__('Status'))
                    ->badge()
                    ->state(fn (GoogleProfileHealthIssue $record): string => $record->statusLabel())
                    ->description(fn (GoogleProfileHealthIssue $record): ?string => $record->statusDetail())
                    ->color(fn (GoogleProfileHealthIssue $record): string => GoogleProfileHealthIssueStatus::tone((string) $record->status))
                    ->extraCellAttributes(['class' => 'whitespace-nowrap align-top']),
                TextColumn::make('action')
                    ->label(__('Action'))
                    ->badge()
                    ->color(fn (GoogleProfileHealthIssue $record): string => $record->action_capability === GoogleProfileManager::CAPABILITY_GREPLIO_CAN_DO ? 'success' : 'gray')
                    ->state(fn (GoogleProfileHealthIssue $record): string => $record->actionLabel())
                    ->extraCellAttributes(['class' => 'whitespace-nowrap align-top']),
            ])
            ->stackedOnMobile()
            ->paginationPageOptions([10, 25, 50])
            ->defaultPaginationPageOption(25)
            ->filters([
                SelectFilter::make('location_id')
                    ->label(__('Location'))
                    ->options(fn (): array => LocationScopedDashboardResource::locationOptions()),
                SelectFilter::make('status')
                    ->label(__('Status'))
                    ->options(fn (): array => [
                        GoogleProfileHealthIssueStatus::NEEDS_ACTION => __('Needs action'),
                        GoogleProfileHealthIssueStatus::RESOLVED => __('Resolved'),
                        GoogleProfileHealthIssueStatus::DISMISSED => __('Dismissed'),
                    ]),
                SelectFilter::make('priority')
                    ->label(__('Priority'))
                    ->options(fn (): array => [
                        GoogleProfileManager::PRIORITY_FIX_FIRST => __('Fix first'),
                        GoogleProfileManager::PRIORITY_IMPROVE => __('Improve'),
                        GoogleProfileManager::PRIORITY_KEEP_FRESH => __('Keep fresh'),
                    ]),
            ])
            ->recordAction('reviewIssue')
            ->recordActions([
                self::reviewIssueAction(),
                Action::make('openAction')
                    ->label(fn (GoogleProfileHealthIssue $record): string => $record->actionLabel())
                    ->icon('heroicon-o-arrow-top-right-on-square')
                    ->link()
                    ->url(fn (GoogleProfileHealthIssue $record): ?string => self::issueActionUrl($record))
                    ->visible(fn (GoogleProfileHealthIssue $record): bool => self::issueActionUrl($record) !== null),
            ])
            ->recordActionsAlignment('end')
            ->defaultSort('issue_role')
            ->emptyStateHeading(__('Nothing needs your attention here'))
            ->emptyStateDescription(__('Greplio lists a profile issue here when the current verified Google profile shows something worth fixing.'));
    }

    /**
     * The four simple tabs. Counts come from the same scoped query the table
     * uses, so a tab can never disagree with the rows it shows.
     *
     * @return array<string, Tab>
     */
    public function getTabs(): array
    {
        $counts = self::tabCounts();

        return [
            GoogleProfileHealthIssueStatus::NEEDS_ACTION => Tab::make(__('Needs action'))
                ->badge($counts[GoogleProfileHealthIssueStatus::NEEDS_ACTION])
                ->modifyQueryUsing(fn (Builder $query): Builder => self::scopeStatus($query, GoogleProfileHealthIssueStatus::NEEDS_ACTION)),
            GoogleProfileHealthIssueStatus::RESOLVED => Tab::make(__('Resolved'))
                ->badge($counts[GoogleProfileHealthIssueStatus::RESOLVED])
                ->modifyQueryUsing(fn (Builder $query): Builder => self::scopeStatus($query, GoogleProfileHealthIssueStatus::RESOLVED)),
            GoogleProfileHealthIssueStatus::DISMISSED => Tab::make(__('Dismissed'))
                ->badge($counts[GoogleProfileHealthIssueStatus::DISMISSED])
                ->modifyQueryUsing(fn (Builder $query): Builder => self::scopeStatus($query, GoogleProfileHealthIssueStatus::DISMISSED)),
            'all' => Tab::make(__('All'))
                ->badge($counts['all'])
                ->modifyQueryUsing(fn (Builder $query): Builder => self::scopeStatus($query, 'all')),
        ];
    }

    /**
     * @return array<string, int>
     */
    public static function tabCounts(): array
    {
        $base = fn (): Builder => LocationScopedDashboardResource::scope(GoogleProfileHealthIssue::query());

        return [
            GoogleProfileHealthIssueStatus::NEEDS_ACTION => self::scopeStatus($base(), GoogleProfileHealthIssueStatus::NEEDS_ACTION)->count(),
            GoogleProfileHealthIssueStatus::RESOLVED => self::scopeStatus($base(), GoogleProfileHealthIssueStatus::RESOLVED)->count(),
            GoogleProfileHealthIssueStatus::DISMISSED => self::scopeStatus($base(), GoogleProfileHealthIssueStatus::DISMISSED)->count(),
            'all' => $base()->count(),
        ];
    }

    /**
     * @param  Builder<GoogleProfileHealthIssue>  $query
     * @return Builder<GoogleProfileHealthIssue>
     */
    public static function scopeStatus(Builder $query, string $status): Builder
    {
        return match ($status) {
            'all' => $query,
            GoogleProfileHealthIssueStatus::RESOLVED => $query->where('status', GoogleProfileHealthIssueStatus::RESOLVED),
            GoogleProfileHealthIssueStatus::DISMISSED => $query->where('status', GoogleProfileHealthIssueStatus::DISMISSED),
            default => $query->where('status', GoogleProfileHealthIssueStatus::NEEDS_ACTION),
        };
    }

    /**
     * The right slide-over: the issue, why it matters, the steps, the truthful
     * action, what Greplio currently sees and the human lifecycle actions.
     */
    public static function reviewIssueAction(string $name = 'reviewIssue'): Action
    {
        return Action::make($name)
            ->label(__('Review issue'))
            ->icon('heroicon-o-wrench-screwdriver')
            ->slideOver()
            ->modalWidth('4xl')
            ->modalHeading(fn (GoogleProfileHealthIssue $record): string => (string) $record->title)
            ->modalDescription(fn (GoogleProfileHealthIssue $record): string => self::modalDescription($record))
            ->modalSubmitAction(false)
            ->modalCancelActionLabel(__('Close'))
            ->schema(fn (GoogleProfileHealthIssue $record): array => self::drawerSections($record))
            ->extraModalFooterActions(fn (GoogleProfileHealthIssue $record): array => self::drawerFooterActions($record));
    }

    /**
     * @return array<int, Section>
     */
    private static function drawerSections(GoogleProfileHealthIssue $issue): array
    {
        $steps = array_values(array_filter((array) ($issue->how_to_fix_steps ?? []), 'is_string'));
        $warning = self::locationDataWarning($issue);

        $sections = [
            Section::make(__('Issue'))
                ->schema([
                    Placeholder::make('issue_location')->label(__('Location'))->content((string) ($issue->location?->name ?? '')),
                    Placeholder::make('issue_priority')->label(__('Importance'))->content(self::priorityLabel((string) $issue->priority)),
                    Placeholder::make('issue_detected')->label(__('First detected'))->content(self::timestampLabel($issue->first_detected_at)),
                    Placeholder::make('issue_checked')->label(__('Last checked'))->content(self::timestampLabel($issue->last_verified_at)),
                ])
                ->columns(2),
            Section::make(__('Why it matters'))
                ->schema([
                    Placeholder::make('issue_why')->label('')->content((string) $issue->why_it_matters)->columnSpanFull(),
                ]),
            Section::make(__('How to fix'))
                ->schema([
                    Placeholder::make('issue_summary')->label('')->content((string) $issue->how_to_fix_summary)->columnSpanFull(),
                    Placeholder::make('issue_steps')
                        ->label('')
                        ->visible($steps !== [])
                        ->content(new HtmlString(
                            '<ol class="list-decimal space-y-1 pl-5 text-sm text-gray-950 dark:text-white">'
                            .implode('', array_map(fn (string $step): string => '<li>'.e($step).'</li>', $steps))
                            .'</ol>',
                        ))
                        ->columnSpanFull(),
                ]),
            Section::make(__('Action'))
                ->schema([
                    Placeholder::make('issue_capability')->label(__('Who can do it'))->content($issue->capabilityLabel()),
                    Placeholder::make('issue_state_detail')->label(__('Status'))->content((string) ($issue->statusDetail() ?? $issue->statusLabel())),
                ])
                ->columns(2),
            Section::make(__('Verification'))
                ->schema([
                    Placeholder::make('issue_verification')
                        ->label('')
                        ->content(self::verificationLabel($issue))
                        ->columnSpanFull(),
                ]),
        ];

        if (is_array($warning)) {
            $sections[] = Section::make(__('Data warning'))
                ->schema([
                    Placeholder::make('issue_data_warning')
                        ->label((string) $warning['title'])
                        ->content((string) $warning['message'])
                        ->columnSpanFull(),
                ]);
        }

        return $sections;
    }

    /**
     * A Greplio/provider data conflict is a location-level trust warning, never
     * a Profile Health task: it is shown with the issue but never materialized
     * as an action.
     *
     * @return array<string, string>|null
     */
    private static function locationDataWarning(GoogleProfileHealthIssue $issue): ?array
    {
        $location = $issue->location;

        if ($location === null) {
            return null;
        }

        $plan = app(GoogleProfileManagerProductionService::class)->planForLocation($location);

        return is_array($plan['data_warning'] ?? null) ? $plan['data_warning'] : null;
    }

    /**
     * @return array<int, Action>
     */
    private static function drawerFooterActions(GoogleProfileHealthIssue $issue): array
    {
        $actions = [];
        $url = self::issueActionUrl($issue);

        if ($url !== null) {
            $actions[] = Action::make('issuePrimaryAction')
                ->label($issue->actionLabel())
                ->icon($issue->action_capability === GoogleProfileManager::CAPABILITY_GREPLIO_CAN_DO
                    ? 'heroicon-o-paper-airplane'
                    : 'heroicon-o-arrow-top-right-on-square')
                ->button()
                ->url($url)
                ->openUrlInNewTab()
                ->extraAttributes(['rel' => 'noopener noreferrer']);
        }

        if ($issue->isOpen()) {
            $actions[] = Action::make('markResolved')
                ->label(__('Mark resolved'))
                ->icon('heroicon-o-check-circle')
                ->color('gray')
                ->button()
                ->action(function (GoogleProfileHealthIssue $record): void {
                    app(GoogleProfileHealthIssueWorkflowService::class)->resolve($record, auth()->user());

                    Notification::make()
                        ->title(__('Marked as resolved.'))
                        ->body(__('Greplio will confirm it from the next Google profile check.'))
                        ->success()
                        ->send();
                });

            $actions[] = Action::make('dismiss')
                ->label(__('Dismiss'))
                ->icon('heroicon-o-x-circle')
                ->color('gray')
                ->button()
                ->schema([
                    Select::make('reason')
                        ->label(__('Reason'))
                        ->options(GoogleProfileHealthDismissalReason::options())
                        ->default(GoogleProfileHealthDismissalReason::NOT_APPLICABLE)
                        ->required(),
                    Textarea::make('note')
                        ->label(__('Note (optional)'))
                        ->rows(2)
                        ->maxLength(300),
                ])
                ->action(function (array $data, GoogleProfileHealthIssue $record): void {
                    app(GoogleProfileHealthIssueWorkflowService::class)->dismiss(
                        $record,
                        auth()->user(),
                        $data['reason'] ?? null,
                        $data['note'] ?? null,
                    );

                    Notification::make()
                        ->title(__('Dismissed.'))
                        ->body(__('This recommendation stays out of your queue unless the situation changes.'))
                        ->success()
                        ->send();
                });
        }

        if (! $issue->isOpen()) {
            $actions[] = Action::make('reopenIssue')
                ->label(__('Reopen'))
                ->icon('heroicon-o-arrow-path')
                ->color('gray')
                ->button()
                ->action(function (GoogleProfileHealthIssue $record): void {
                    app(GoogleProfileHealthIssueWorkflowService::class)->reopen($record, auth()->user());

                    Notification::make()
                        ->title(__('Reopened.'))
                        ->success()
                        ->send();
                });
        }

        return $actions;
    }

    public static function issueActionUrl(GoogleProfileHealthIssue $issue): ?string
    {
        if ($issue->action_capability === GoogleProfileManager::CAPABILITY_NEEDS_CUSTOMER_INFO) {
            return null;
        }

        if ($issue->action_capability === GoogleProfileManager::CAPABILITY_GREPLIO_CAN_DO
            && str_contains((string) $issue->issue_key, 'post')) {
            return GooglePostResource::getUrl('create', panel: 'dashboard');
        }

        $location = $issue->location;

        if ($location === null) {
            return null;
        }

        if (filled($location->google_maps_url)) {
            return (string) $location->google_maps_url;
        }

        return 'https://www.google.com/maps/search/?api=1&query='.urlencode(trim((string) $location->name.' '.(string) $location->formatted_address));
    }

    private static function verificationLabel(GoogleProfileHealthIssue $issue): string
    {
        if ($issue->isVerifiedFixed()) {
            return __('Greplio confirmed from your current Google profile that this is fixed.');
        }

        if ($issue->isResolved()) {
            return __('You marked this resolved. Greplio will confirm it from the next Google profile check.');
        }

        if ($issue->isDismissed()) {
            return __('You dismissed this recommendation.');
        }

        return __('Still visible in your current Google profile.');
    }

    private static function modalDescription(GoogleProfileHealthIssue $issue): string
    {
        $parts = array_values(array_filter([
            (string) ($issue->location?->name ?? ''),
            self::priorityLabel((string) $issue->priority),
        ]));

        return implode(' · ', $parts);
    }

    private static function priorityLabel(string $priority): string
    {
        return match ($priority) {
            GoogleProfileManager::PRIORITY_FIX_FIRST => __('Fix first'),
            GoogleProfileManager::PRIORITY_KEEP_FRESH => __('Keep fresh'),
            default => __('Improve'),
        };
    }

    private static function detectedLabel(GoogleProfileHealthIssue $issue): string
    {
        $detected = $issue->first_detected_at;

        if (! $detected instanceof \DateTimeInterface) {
            return '';
        }

        return $detected->diffForHumans(short: true);
    }

    private static function timestampLabel(mixed $value): string
    {
        if ($value instanceof \DateTimeInterface) {
            return $value->format('j M Y, H:i');
        }

        return is_string($value) && $value !== '' ? $value : '—';
    }

    public static function canAccess(): bool
    {
        /** @var TenantPermissionService $tenantPermissionService */
        $tenantPermissionService = app(TenantPermissionService::class);

        return Filament::getTenant() !== null
            && auth()->user() !== null
            && $tenantPermissionService->tenantUserHasPermissionTo(Filament::getTenant(), auth()->user(), TenancyPermissionConstants::PERMISSION_VIEW_LOCATIONS);
    }
}
