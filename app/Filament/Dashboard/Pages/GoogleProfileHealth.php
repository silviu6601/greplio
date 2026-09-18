<?php

namespace App\Filament\Dashboard\Pages;

use App\Constants\GoogleProfileManager;
use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\GooglePosts\GooglePostResource;
use App\Filament\Dashboard\Support\HasPageHelp;
use App\Filament\Dashboard\Support\LocationScopedDashboardResource;
use App\Models\Location;
use App\Models\Tenant;
use App\Services\Greplio\GoogleProfileHealthService;
use App\Services\Greplio\ProfileManager\GoogleProfileManagerProductionService;
use App\Services\TenantPermissionService;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Placeholder;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\HtmlString;
use UnitEnum;

/**
 * Step 28B — Google Profile Health, the canonical Profile Manager view.
 *
 * One row per location (never one row per missing field): what to fix first,
 * why it matters, the next few useful improvements and what Greplio can do.
 * The page only reads stored plans — analysis runs asynchronously.
 *
 * With `google_profile_manager_canonical_enabled` off the page renders the
 * legacy flat checklist, so the switch is a safe rollback.
 */
class GoogleProfileHealth extends Page implements HasTable
{
    use HasPageHelp;
    use InteractsWithTable;

    protected string $pageHelpKey = 'google_profile_health';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedHeart;

    protected static string|UnitEnum|null $navigationGroup = 'Reputation';

    protected static ?int $navigationSort = 20;

    protected string $view = 'filament.dashboard.pages.google-profile-health';

    /**
     * One plan per location per request; the tables asks for several states per
     * row and each build reads verified facts.
     *
     * @var array<int, array<string, mixed>>
     */
    private array $planCache = [];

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
        return $this->subheadingWithHelp(__('What to fix first on each Google Business Profile, and what Greplio can do for you.'));
    }

    public function canonicalEnabled(): bool
    {
        return app(GoogleProfileManagerProductionService::class)->enabled();
    }

    /**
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
        return GooglePostResource::getUrl('create');
    }

    /**
     * The location whose plan drawer is open, resolved from the table record.
     *
     * @return array<string, mixed>
     */
    public function planFor(Location $location): array
    {
        if (! isset($this->planCache[$location->id])) {
            $this->planCache[$location->id] = app(GoogleProfileManagerProductionService::class)->planForLocation($location);
        }

        return $this->planCache[$location->id];
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(function (): Builder {
                return LocationScopedDashboardResource::locations();
            })
            ->columns([
                TextColumn::make('name')
                    ->label(__('Location'))
                    ->weight('semibold')
                    ->searchable()
                    ->state(fn (Location $record): string => $this->planFor($record)['location_name'])
                    ->description(fn (Location $record): string => (string) $this->planFor($record)['location_city'])
                    ->extraCellAttributes(['class' => 'min-w-[9rem] align-top']),
                TextColumn::make('profile_state')
                    ->label(__('Profile state'))
                    ->badge()
                    ->state(fn (Location $record): string => $this->planFor($record)['state_label'])
                    ->color(fn (Location $record): string => $this->planFor($record)['state_tone'])
                    ->extraCellAttributes(['class' => 'whitespace-nowrap align-top']),
                TextColumn::make('fix_first')
                    ->label(__('Fix first'))
                    ->weight('semibold')
                    ->wrap()
                    ->state(fn (Location $record): string => (string) ($this->planFor($record)['fix_first']['title']
                        ?? $this->planFor($record)['next_actions'][0]['title']
                        ?? __('Nothing to fix right now')))
                    ->extraCellAttributes(['class' => 'min-w-0 align-top md:min-w-[12rem]']),
                TextColumn::make('why')
                    ->label(__('Why'))
                    ->wrap()
                    ->lineClamp(3)
                    ->state(fn (Location $record): string => (string) ($this->planFor($record)['fix_first']['why'] ?? ''))
                    ->visibleFrom('md')
                    ->extraCellAttributes(['class' => 'min-w-0 align-top lg:min-w-[14rem]']),
                TextColumn::make('action')
                    ->label(__('Action'))
                    ->badge()
                    ->color(fn (Location $record): string => ($this->planFor($record)['fix_first']['capability'] ?? '') === GoogleProfileManager::CAPABILITY_GREPLIO_CAN_DO
                        ? 'success'
                        : 'gray')
                    ->state(fn (Location $record): string => (string) ($this->planFor($record)['fix_first']['button_label'] ?? __('Review the plan')))
                    ->extraCellAttributes(['class' => 'whitespace-nowrap align-top']),
                TextColumn::make('other_improvements')
                    ->label(__('Other improvements'))
                    ->alignCenter()
                    ->state(fn (Location $record): string => (string) $this->planFor($record)['other_improvements_count'])
                    ->visibleFrom('lg')
                    ->extraCellAttributes(['class' => 'whitespace-nowrap align-top']),
            ])
            ->stackedOnMobile()
            ->paginationPageOptions([10, 25, 50])
            ->defaultPaginationPageOption(25)
            ->recordAction('reviewProfile')
            ->recordActions([
                self::reviewProfileAction(),
            ])
            ->recordActionsAlignment('end')
            ->emptyStateHeading(__('No locations to review yet'))
            ->emptyStateDescription(__('Greplio prepares a profile plan for each location as soon as its verified Google profile data is available.'))
            ->defaultSort('name');
    }

    /**
     * The right slide-over: profile summary, fix first, next improvements,
     * what looks good, other Greplio work and a real data warning when one
     * exists. Empty sections are hidden.
     */
    public static function reviewProfileAction(string $name = 'reviewProfile'): Action
    {
        return Action::make($name)
            ->label(__('Review plan'))
            ->icon('heroicon-o-wrench-screwdriver')
            ->slideOver()
            ->modalWidth('4xl')
            ->modalHeading(fn (Location $record): string => (string) $record->name)
            ->modalDescription(function (Location $record): string {
                $plan = app(GoogleProfileManagerProductionService::class)->planForLocation($record);
                $parts = array_values(array_filter([(string) $plan['category'], (string) $plan['location_city']]));

                return implode(' · ', $parts);
            })
            ->modalSubmitAction(false)
            ->modalCancelActionLabel(__('Close'))
            ->schema(fn (Location $record): array => self::drawerSections(
                app(GoogleProfileManagerProductionService::class)->planForLocation($record),
            ))
            ->extraModalFooterActions(fn (Location $record): array => self::drawerFooterActions(
                app(GoogleProfileManagerProductionService::class)->planForLocation($record),
            ));
    }

    /**
     * The one clear capability button for the fix-first action. Greplio never
     * shows a button for work it cannot perform.
     *
     * @param  array<string, mixed>  $plan
     * @return array<int, Action>
     */
    private static function drawerFooterActions(array $plan): array
    {
        $fixFirst = $plan['fix_first'] ?? null;

        if (! is_array($fixFirst) || blank($fixFirst['url'] ?? null)) {
            return [];
        }

        $greplioCanDo = ($fixFirst['capability'] ?? null) === GoogleProfileManager::CAPABILITY_GREPLIO_CAN_DO;

        return [
            Action::make('planFixFirst')
                ->label((string) $fixFirst['button_label'])
                ->icon($greplioCanDo ? 'heroicon-o-paper-airplane' : 'heroicon-o-arrow-top-right-on-square')
                ->button()
                ->url((string) $fixFirst['url'])
                ->openUrlInNewTab()
                ->extraAttributes(['rel' => 'noopener noreferrer']),
        ];
    }

    /**
     * @param  array<string, mixed>  $plan
     * @return array<int, Section>
     */
    private static function drawerSections(array $plan): array
    {
        $fixFirst = $plan['fix_first'] ?? null;
        $nextActions = (array) $plan['next_actions'];
        $strengths = (array) $plan['what_looks_good'];
        $signals = (array) $plan['signals'];
        $warning = $plan['data_warning'] ?? null;

        $sections = [
            Section::make(__('Profile summary'))
                ->schema([
                    Placeholder::make('plan_location')
                        ->label(__('Location'))
                        ->content(fn (): string => (string) $plan['location_name']),
                    Placeholder::make('plan_state')
                        ->label(__('Profile state'))
                        ->content(fn (): string => (string) $plan['state_label']),
                    ...array_map(
                        fn (array $row): Placeholder => Placeholder::make('summary_'.str()->slug((string) $row['label']))
                            ->label((string) $row['label'])
                            ->content((string) $row['value']),
                        (array) $plan['profile_summary'],
                    ),
                ])
                ->columns(2),
        ];

        if (is_array($fixFirst)) {
            $sections[] = Section::make(__('Fix first'))
                ->schema([
                    Placeholder::make('fix_first_title')
                        ->label(__('Action'))
                        ->content((string) $fixFirst['title'])
                        ->columnSpanFull(),
                    Placeholder::make('fix_first_why')
                        ->label(__('Why it matters'))
                        ->content((string) $fixFirst['why'])
                        ->columnSpanFull(),
                    Placeholder::make('fix_first_action')
                        ->label(__('What to do'))
                        ->content((string) $fixFirst['action'])
                        ->columnSpanFull(),
                    Placeholder::make('fix_first_capability')
                        ->label(__('Who can do it'))
                        ->content((string) $fixFirst['capability_label']),
                ])
                ->columns(2);
        }

        if ($nextActions !== []) {
            $sections[] = Section::make(__('Next improvements'))
                ->schema([
                    Placeholder::make('next_improvements')
                        ->label('')
                        ->content(fn (): HtmlString => self::improvementsHtml($nextActions))
                        ->columnSpanFull(),
                ]);
        }

        if ($strengths !== []) {
            $sections[] = Section::make(__('What looks good'))
                ->schema([
                    Placeholder::make('what_looks_good')
                        ->label('')
                        ->content(fn (): HtmlString => new HtmlString(
                            '<ul class="list-disc space-y-1 pl-5 text-sm text-gray-950 dark:text-white">'
                            .implode('', array_map(fn (string $item): string => '<li>'.e($item).'</li>', $strengths))
                            .'</ul>',
                        ))
                        ->columnSpanFull(),
                ]);
        }

        if ($signals !== []) {
            $sections[] = Section::make(__('Other Greplio work'))
                ->schema([
                    Placeholder::make('other_work')
                        ->label('')
                        ->content(fn (): HtmlString => self::signalsHtml($signals))
                        ->columnSpanFull(),
                ]);
        }

        if (is_array($warning)) {
            $sections[] = Section::make(__('Data warning'))
                ->schema([
                    Placeholder::make('data_warning')
                        ->label((string) $warning['title'])
                        ->content((string) $warning['message'])
                        ->columnSpanFull(),
                ]);
        }

        return $sections;
    }

    /**
     * @param  array<int, array<string, mixed>>  $actions
     */
    private static function improvementsHtml(array $actions): HtmlString
    {
        $html = '';

        foreach ($actions as $action) {
            $html .= '<li class="space-y-0.5"><div class="font-medium text-gray-950 dark:text-white">'.e((string) $action['title']).'</div>'
                .'<div class="text-sm text-gray-600 dark:text-gray-300">'.e((string) $action['why']).'</div>'
                .'<div class="text-sm text-gray-500 dark:text-gray-400">'.e((string) $action['action']).'</div></li>';
        }

        return new HtmlString('<ul class="space-y-3 text-sm">'.$html.'</ul>');
    }

    /**
     * @param  array<int, array<string, mixed>>  $signals
     */
    private static function signalsHtml(array $signals): HtmlString
    {
        $html = '';

        foreach ($signals as $signal) {
            if (blank($signal['message'] ?? null) || blank($signal['url'] ?? null)) {
                continue;
            }

            $html .= '<li class="text-sm text-gray-950 dark:text-white">'.e((string) $signal['message']).' '
                .'<a href="'.e((string) $signal['url']).'" class="fi-color-primary text-custom-600 dark:text-custom-400 font-medium hover:underline">'
                .e((string) $signal['label']).'</a></li>';
        }

        return new HtmlString($html === '' ? '' : '<ul class="space-y-1">'.$html.'</ul>');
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
