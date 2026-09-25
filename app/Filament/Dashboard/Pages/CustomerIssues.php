<?php

namespace App\Filament\Dashboard\Pages;

use App\Constants\CustomerIssueStatus;
use App\Filament\Dashboard\Resources\CustomerIssues\CustomerIssueResource;
use App\Filament\Dashboard\Resources\Locations\LocationResource;
use App\Filament\Dashboard\Resources\Reviews\ReviewResource;
use App\Filament\Dashboard\Support\HasPageHelp;
use App\Models\CustomerIssue;
use App\Models\Location;
use App\Models\Tenant;
use App\Services\Greplio\CustomerIssues\CustomerIssueProblemBoard;
use App\Services\Greplio\CustomerIssues\CustomerIssueWorkflowService;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Facades\Filament;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Collection;
use Livewire\Attributes\Url;

/**
 * Step 38A — Customer Issues as a business-problem manager.
 *
 * One row per location + canonical problem, built from the existing Customer
 * Issues intelligence and workflow state. Underlying review-level rows stay
 * untouched and reachable through Reviews.
 */
class CustomerIssues extends Page implements HasTable
{
    use HasPageHelp;
    use InteractsWithTable;

    protected string $pageHelpKey = 'customer_issues';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedLifebuoy;

    protected static string|\UnitEnum|null $navigationGroup = 'Reputation';

    protected static ?int $navigationSort = 30;

    protected string $view = 'filament.dashboard.pages.customer-issues';

    #[Url]
    public string $state = 'needs_attention';

    public static function getNavigationLabel(): string
    {
        return __('Customer Issues');
    }

    public function getTitle(): string
    {
        return __('Customer Issues');
    }

    public function getSubheading(): string|Htmlable|null
    {
        return $this->subheadingWithHelp(__('The business problems behind your reviews — grouped by location and theme, with the evidence and one next step.'));
    }

    public static function shouldRegisterNavigation(): bool
    {
        return (bool) config('services.greplio.customer_issues.enabled', true);
    }

    /**
     * Step 38A — the sidebar badge counts business problems, not review-level
     * rows, so it matches the "Needs attention" tab on this page. The
     * review-level count stays available on the history resource.
     */
    public static function getNavigationBadge(): ?string
    {
        $tenant = Filament::getTenant();

        if (! $tenant instanceof Tenant) {
            return null;
        }

        $count = app(CustomerIssueProblemBoard::class)->counts($tenant, auth()->user())['needs_attention'];

        return $count > 0 ? (string) $count : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'warning';
    }

    /**
     * Step 38A — the primary sections. Deterministic state selector over the
     * grouped board (array records), with real counts.
     *
     * @return array<string, array{label: string, count: int}>
     */
    public function sections(): array
    {
        $counts = $this->board()->counts($this->tenant());

        return [
            'needs_attention' => ['label' => __('Needs attention'), 'count' => $counts['needs_attention']],
            'watching' => ['label' => __('Watching'), 'count' => $counts['watching']],
            'resolved' => ['label' => __('Resolved'), 'count' => $counts['resolved']],
            'all' => ['label' => __('All problems'), 'count' => $counts['all']],
        ];
    }

    public function setState(string $state): void
    {
        $this->state = in_array($state, ['needs_attention', 'watching', 'resolved', 'all'], true) ? $state : 'needs_attention';
        $this->resetTable();
    }

    public function table(Table $table): Table
    {
        return $table
            ->records(fn (): array => $this->rows())
            ->columns([
                TextColumn::make('problem')->label(__('Problem'))->weight('medium')->searchable(),
                TextColumn::make('location_name')->label(__('Location'))->searchable(),
                TextColumn::make('pattern_label')
                    ->label(__('Pattern'))
                    ->state(fn (array $record): string => $record['pattern_label'].' · '.$record['pattern_detail'])
                    ->wrap(),
                TextColumn::make('what_greplio_found')
                    ->label(__('What Greplio found'))
                    ->wrap()
                    ->lineClamp(2),
                TextColumn::make('recommendation')
                    ->label(__('Next step'))
                    ->wrap()
                    ->lineClamp(2),
                TextColumn::make('state_label')
                    ->label(__('Status'))
                    ->badge()
                    ->color(fn (array $record): string => match ($record['state']) {
                        CustomerIssueStatus::NEEDS_ATTENTION => 'warning',
                        CustomerIssueStatus::WATCHING => 'info',
                        default => 'success',
                    }),
            ])
            ->recordActions([
                self::reviewIssueAction(),
                ActionGroup::make([
                    self::resolveProblemAction(),
                    self::watchAction(),
                ])->label(__('More'))->icon(Heroicon::EllipsisVertical)->iconButton(),
            ])
            ->recordActionsAlignment('end')
            ->paginated([10, 25, 50])
            ->defaultPaginationPageOption(25)
            ->emptyStateHeading(__('No customer problem needs attention right now'))
            ->emptyStateDescription(__('Greplio groups recurring customer problems once enough review evidence is available. It is continuing to watch new feedback for recurring issues.'))
            ->emptyStateActions([
                Action::make('openReviews')
                    ->label(__('Open reviews'))
                    ->icon('heroicon-o-chat-bubble-left-right')
                    ->url(fn (): string => ReviewResource::getUrl('index', [], true, 'dashboard', tenant: Filament::getTenant())),
                Action::make('openLocations')
                    ->label(__('Open locations'))
                    ->color('gray')
                    ->icon('heroicon-o-map-pin')
                    ->url(fn (): string => LocationResource::getUrl('index', [], true, 'dashboard', tenant: Filament::getTenant())),
            ]);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function rows(): array
    {
        return $this->board()->groups($this->tenant(), auth()->user(), $this->state === 'all' ? null : $this->state);
    }

    public static function reviewIssueAction(string $name = 'reviewIssue'): Action
    {
        return Action::make($name)
            ->label(__('Review issue'))
            ->modalHeading(fn (array $record): string => $record['problem'].' — '.$record['location_name'])
            ->modalSubmitAction(false)
            ->modalCancelActionLabel(__('Close'))
            ->schema(fn (array $record): array => [
                TextEntry::make('what_happened')
                    ->label(__('What happened'))
                    ->state($record['what_greplio_found']),
                TextEntry::make('pattern')
                    ->label(__('Pattern'))
                    ->state($record['pattern_label'].' · '.$record['pattern_detail']),
                TextEntry::make('recommendation')
                    ->label(__('What Greplio recommends'))
                    ->state($record['recommendation']),
                Section::make(__('Evidence'))
                    ->schema(self::evidenceEntries($record))
                    ->columnSpanFull(),
            ]);
    }

    /**
     * Evidence lines stay a plain list of the underlying reviews, and each one
     * links to the canonical Reviews item so the customer can respond to the
     * individual customer there instead of replying inside Customer Issues.
     *
     * @param  array<string, mixed>  $record
     * @return array<int, TextEntry>
     */
    private static function evidenceEntries(array $record): array
    {
        return collect($record['evidence'] ?? [])
            ->values()
            ->map(function (array $row, int $index): TextEntry {
                $entry = TextEntry::make('evidence_'.$index)
                    ->hiddenLabel()
                    ->state(trim(
                        ($row['date'] ?? '').' · '.($row['rating'] !== null ? $row['rating'].'★' : '').' · '.($row['excerpt'] ?? ''),
                        ' ·',
                    ));

                $url = self::reviewUrl($row['review_id'] ?? null);

                if ($url !== null) {
                    $entry->url($url)->openUrlInNewTab()
                        ->icon(Heroicon::OutlinedArrowTopRightOnSquare);
                }

                return $entry;
            })
            ->all();
    }

    /**
     * Deep link to the canonical Reviews item for one supporting review, so the
     * customer responds to the individual customer in Reviews rather than
     * inside Customer Issues.
     */
    public static function reviewUrl(mixed $reviewId): ?string
    {
        $tenant = Filament::getTenant();

        if ($reviewId === null || ! $tenant instanceof Tenant) {
            return null;
        }

        return ReviewResource::getUrl('view', ['record' => $reviewId], true, 'dashboard', tenant: $tenant);
    }

    private static function resolveProblemAction(string $name = 'resolveProblem'): Action
    {
        return Action::make($name)
            ->label(__('Mark resolved'))
            ->requiresConfirmation()
            ->visible(fn (): bool => self::canManage())
            ->action(function (array $record): void {
                $service = app(CustomerIssueWorkflowService::class);

                foreach (self::issues($record) as $issue) {
                    $service->resolve($issue, auth()->user());
                }

                Notification::make()->title(__('Problem marked resolved.'))->success()->send();
            });
    }

    private static function watchAction(string $name = 'watchProblem'): Action
    {
        return Action::make($name)
            ->label(__('Watch'))
            ->visible(fn (): bool => self::canManage())
            ->action(function (array $record): void {
                $service = app(CustomerIssueWorkflowService::class);

                foreach (self::issues($record) as $issue) {
                    $service->watch($issue, auth()->user());
                }

                Notification::make()->title(__('Greplio will keep watching this problem.'))->success()->send();
            });
    }

    /**
     * @param  array<string, mixed>  $record
     * @return Collection<int, CustomerIssue>
     */
    private static function issues(array $record): Collection
    {
        $tenant = Filament::getTenant();

        if ($tenant === null) {
            return collect();
        }

        return CustomerIssue::query()
            ->where('tenant_id', $tenant->id)
            ->whereIn('id', (array) ($record['issue_ids'] ?? []))
            ->get();
    }

    private function board(): CustomerIssueProblemBoard
    {
        return app(CustomerIssueProblemBoard::class);
    }

    private function tenant(): Tenant
    {
        $tenant = Filament::getTenant();

        if (! $tenant instanceof Tenant) {
            abort(403);
        }

        return $tenant;
    }

    private static function canManage(): bool
    {
        $tenant = Filament::getTenant();

        return $tenant !== null && auth()->user()?->canAccessTenant($tenant) === true;
    }

    public static function canAccess(): bool
    {
        return Filament::getTenant() !== null
            && auth()->user()?->canAccessTenant(Filament::getTenant()) === true;
    }

    /**
     * Deep link to the underlying review-level records (kept for history).
     */
    public static function allRecordsUrl(): string
    {
        return CustomerIssueResource::getUrl('index', [], true, 'dashboard', tenant: Filament::getTenant());
    }

    public function locationOptions(): array
    {
        return Location::query()
            ->where('tenant_id', $this->tenant()->id)
            ->orderBy('name')
            ->pluck('name', 'id')
            ->all();
    }
}
