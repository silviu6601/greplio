<?php

namespace App\Filament\Dashboard\Pages;

use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Support\HasPageHelp;
use App\Services\Greplio\LocalVisibility\LocalVisibilityPortfolioService;
use App\Services\Greplio\LocalVisibility\LocalVisibilitySummaryService;
use App\Services\TenantPermissionService;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Placeholder;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\HtmlString;
use UnitEnum;

/**
 * Step 4A.2 — read-only Local Visibility page.
 *
 * Shows measured local-search observations from BOTH canonical origins
 * (near your location and market reference), never "exact ranking" and
 * never a combined visibility score. Pure database reads: zero provider
 * calls, zero AI calls, zero writes on render.
 */
class LocalVisibility extends Page
{
    use HasPageHelp;

    protected string $pageHelpKey = 'local_visibility';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedChartBar;

    protected static string|UnitEnum|null $navigationGroup = 'Growth';

    protected static ?int $navigationSort = 20;

    protected string $view = 'filament.dashboard.pages.local-visibility';

    /**
     * Step 31B.2 — the location detail uses the same Filament right slide-over
     * pattern as Google Profile Health. The action is mounted from the portfolio
     * row with the location id as an argument.
     */
    public ?int $selectedLocationId = null;

    /**
     * @return array<int, Action>
     */
    protected function getHeaderActions(): array
    {
        return [
            /* Registered for the portfolio rows; never shown as a header button. */
            self::reviewLocationAction()->extraAttributes(['class' => 'hidden']),
        ];
    }

    public static function reviewLocationAction(string $name = 'reviewLocation'): Action
    {
        return Action::make($name)
            ->label(__('Review details'))
            ->icon('heroicon-o-chart-bar')
            ->slideOver()
            ->modalWidth('4xl')
            ->modalHeading(fn (array $arguments): string => (string) (self::rowFromArguments($arguments)['location'] ?? __('Location')))
            ->modalDescription(fn (array $arguments): string => self::drawerSubline($arguments))
            ->modalSubmitAction(false)
            ->modalCancelActionLabel(__('Close'))
            ->schema(fn (array $arguments): array => self::drawerSections($arguments))
            ->extraModalFooterActions(fn (array $arguments): array => self::drawerFooterActions($arguments));
    }

    /**
     * Resolve the portfolio row the drawer is showing.
     *
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>|null
     */
    public static function rowFromArguments(array $arguments): ?array
    {
        $locationId = (int) ($arguments['locationId'] ?? 0);

        if ($locationId <= 0) {
            return null;
        }

        $tenant = Filament::getTenant();
        $user = auth()->user();

        if ($tenant === null || $user === null) {
            return null;
        }

        /* Resolve straight from the service: never instantiate the page here. */
        $portfolio = app(LocalVisibilityPortfolioService::class)->portfolio($tenant, $user);

        foreach ($portfolio['rows'] as $row) {
            if ((int) $row['location_id'] === $locationId) {
                return $row;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    private static function drawerSubline(array $arguments): string
    {
        $row = self::rowFromArguments($arguments);

        if ($row === null) {
            return '';
        }

        $parts = array_filter([
            $row['city'] !== '' ? (string) $row['city'] : null,
            __('Last checked').': '.$row['last_checked_label'],
            __('Measured every :days days', ['days' => (int) config('services.greplio.local_visibility.refresh_cadence_days', 7)]),
        ]);

        return implode(' · ', $parts);
    }

    /**
     * The drawer body: the same approved information, presented with the same
     * hierarchy as Google Profile Health and without repeating one sentence in
     * several sections.
     *
     * Step 31B.3 — content blocks use hiddenLabel() because the section heading
     * already explains them. An empty label would fall back to the schema key
     * ("lv_found" → "Lv found"), which is internal wording, so every key is
     * customer-safe as well.
     *
     * @param  array<string, mixed>  $arguments
     * @return array<int, Section>
     */
    private static function drawerSections(array $arguments): array
    {
        $row = self::rowFromArguments($arguments);

        if ($row === null) {
            return [];
        }

        $found = array_values(array_filter((array) ($row['what_i_found'] ?? []), 'is_string'));
        $searches = array_values((array) ($row['searches'] ?? []));
        $competitors = array_values((array) ($row['competitors'] ?? []));
        $step = $row['next_step'];

        $sections = [
            Section::make(__('Visibility summary'))
                ->schema([
                    Placeholder::make('near_your_business')->label(__('Near your business'))->content((string) $row['near_label']),
                    Placeholder::make('across_your_area')->label(__('Across your area'))->content((string) $row['area_label']),
                    Placeholder::make('visibility_trend')->label(__('Trend'))->content((string) $row['trend_label']),
                ])
                ->columns(3),
        ];

        if ($row['location_truth_message'] !== null) {
            $sections[] = Section::make(__('Location needs review'))
                ->schema([
                    Placeholder::make('location_review_notice')
                        ->hiddenLabel()
                        ->content((string) $row['location_truth_message'].' — '.__('Greplio pauses measurements here until the market is confirmed.'))
                        ->columnSpanFull(),
                ]);
        }

        $sections[] = Section::make(__('What Greplio found'))
            ->schema(array_values(array_filter([
                $found === [] ? Placeholder::make('what_greplio_found_empty')
                    ->hiddenLabel()
                    ->content(__('Not enough data yet — Greplio keeps measuring this location each week.'))
                    ->columnSpanFull() : null,
                $found === [] ? null : Placeholder::make('what_greplio_found')
                    ->hiddenLabel()
                    ->content(new HtmlString(
                        '<ul class="list-disc space-y-1 pl-5 text-sm text-gray-950 dark:text-white">'
                        .implode('', array_map(fn (string $fact): string => '<li>'.e($fact).'</li>', array_slice($found, 0, 3)))
                        .'</ul>',
                    ))
                    ->columnSpanFull(),
                /* Only shown when it genuinely adds meaning beyond the bullets. */
                filled($row['what_it_means'] ?? null) && $found !== [] ? Placeholder::make('what_this_means')
                    ->hiddenLabel()
                    ->content((string) $row['what_it_means'])
                    ->columnSpanFull() : null,
            ])));

        $sections[] = Section::make(__('Biggest opportunity'))
            ->schema([
                Placeholder::make('biggest_opportunity')
                    ->hiddenLabel()
                    ->content((string) ($row['biggest_opportunity'] ?? $row['opportunity_unavailable']))
                    ->columnSpanFull(),
            ]);

        $sections[] = Section::make(__('What to do next'))
            ->schema(array_values(array_filter([
                Placeholder::make('next_step')->hiddenLabel()->content((string) $step['title'])->columnSpanFull(),
                filled($step['why'] ?? null) ? Placeholder::make('next_step_explanation')->hiddenLabel()->content((string) $step['why'])->columnSpanFull() : null,
                filled($step['note'] ?? null) ? Placeholder::make('next_step_monitoring_note')->hiddenLabel()->content((string) $step['note'])->columnSpanFull() : null,
            ])));

        /*
         * Step 31D — close the loop: a verified outcome is shown as a small,
         * plain-language section, never as a causal ranking claim.
         */
        $verification = $row['verification_result'] ?? null;

        if (is_array($verification) && filled($verification['message'] ?? null)) {
            $sections[] = Section::make(__('Since the last action'))
                ->schema([
                    Placeholder::make('action_result')
                        ->hiddenLabel()
                        ->content((string) $verification['message'])
                        ->columnSpanFull(),
                ]);
        }

        $sections[] = Section::make(__('Searches to watch'))
            ->schema([
                Placeholder::make('searches_to_watch')
                    ->hiddenLabel()
                    ->visible($searches !== [])
                    ->content(new HtmlString(self::searchesHtml($searches)))
                    ->columnSpanFull(),
                Placeholder::make('searches_to_watch_empty')
                    ->hiddenLabel()
                    ->visible($searches === [])
                    ->content(__('Greplio has no tracked searches for this location yet.'))
                    ->columnSpanFull(),
            ]);

        $sections[] = Section::make(__('Competitors to watch'))
            ->schema([
                Placeholder::make('competitors_to_watch')
                    ->hiddenLabel()
                    ->visible($competitors !== [])
                    ->content(new HtmlString(self::competitorsHtml($competitors, (int) $row['competitor_window_days'])))
                    ->columnSpanFull(),
                Placeholder::make('competitors_to_watch_empty')
                    ->hiddenLabel()
                    ->visible($competitors === [])
                    ->content(__('No recurring competitor in the recent sample.'))
                    ->columnSpanFull(),
            ]);

        $sections[] = Section::make(__('Measurement details'))
            ->collapsed()
            ->schema([
                Placeholder::make('measurement_details')
                    ->hiddenLabel()
                    ->content(new HtmlString(self::detailsHtml($row)))
                    ->columnSpanFull(),
            ]);

        return $sections;
    }

    /**
     * Compact search rows: the search phrase plus the observed near/area result
     * and trend. No prose repetition, no coordinates, no internal taxonomy.
     *
     * @param  array<int, array<string, mixed>>  $searches
     */
    private static function searchesHtml(array $searches): string
    {
        $rows = [];

        foreach ($searches as $search) {
            $near = self::cellLabel($search['near'] ?? []);
            $area = self::cellLabel($search['area'] ?? []);

            $rows[] = '<div class="rounded-lg border border-gray-200 px-3 py-2 text-sm dark:border-white/10">'
                .'<p class="font-medium text-gray-950 dark:text-white">'.e((string) $search['term']).'</p>'
                .'<p class="mt-1 text-xs text-gray-500 dark:text-gray-400">'
                .e(__('Near')).': '.e($near).' · '.e(__('Across area')).': '.e($area).' · '.e(__('Trend')).': '.e((string) $search['trend'])
                .'</p></div>';
        }

        return implode('', $rows);
    }

    /**
     * @param  array<string, mixed>  $cell
     */
    private static function cellLabel(array $cell): string
    {
        $observed = (int) ($cell['observed'] ?? 0);
        $found = (int) ($cell['found'] ?? 0);
        $best = $cell['best'] ?? null;

        if ($observed === 0) {
            return __('Not measured');
        }

        if ($found === 0 || $best === null) {
            return __('Not seen');
        }

        return '#'.(int) $best;
    }

    /**
     * @param  array<int, array<string, mixed>>  $competitors
     */
    private static function competitorsHtml(array $competitors, int $windowDays): string
    {
        $rows = ['<p class="text-xs text-gray-500 dark:text-gray-400">'.e(__('Businesses that repeatedly appeared in recent sampled searches (last :days days).', ['days' => $windowDays])).'</p>'];

        foreach ($competitors as $competitor) {
            $meta = [__('Appeared in :count sampled searches', ['count' => (int) ($competitor['occurrences'] ?? 0)])];

            if (($competitor['rating'] ?? null) !== null) {
                $meta[] = '⭐ '.number_format((float) $competitor['rating'], 1);
            }

            if (($competitor['review_count'] ?? null) !== null) {
                $meta[] = trans_choice('{1} :count review|[2,*] :count reviews', (int) $competitor['review_count'], ['count' => (int) $competitor['review_count']]);
            }

            $rows[] = '<div class="mt-2 rounded-lg border border-gray-200 px-3 py-2 text-sm dark:border-white/10">'
                .'<p class="font-medium text-gray-950 dark:text-white">'.e((string) $competitor['name']).'</p>'
                .'<p class="text-xs text-gray-500 dark:text-gray-400">'.e(implode(' · ', $meta)).'</p></div>';
        }

        return implode('', $rows);
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private static function detailsHtml(array $row): string
    {
        $items = [
            __('Observations stored').': '.(int) $row['observations'],
            __('Tracked searches').': '.count((array) $row['searches']),
        ];

        if (filled($row['strongest_search'] ?? null)) {
            $items[] = __('Strongest measured search').': '.(string) $row['strongest_search'];
        }

        if (filled($row['weakest_search'] ?? null)) {
            $items[] = __('Weakest measured search').': '.(string) $row['weakest_search'];
        }

        $items[] = __('Last intelligence update').': '.(string) ($row['last_intelligence_at'] ?? __('Not analysed yet'));

        return '<ul class="list-disc space-y-1 pl-5 text-sm text-gray-700 dark:text-gray-300">'
            .implode('', array_map(fn (string $item): string => '<li>'.e($item).'</li>', $items))
            .'</ul>';
    }

    /**
     * The sticky footer carries the one real action (or nothing when Greplio is
     * already monitoring the location).
     *
     * @param  array<string, mixed>  $arguments
     * @return array<int, Action>
     */
    private static function drawerFooterActions(array $arguments): array
    {
        $row = self::rowFromArguments($arguments);

        if ($row === null || ! filled($row['next_step']['url'] ?? null)) {
            return [];
        }

        return [
            Action::make('lvPrimaryAction')
                ->label((string) $row['next_step']['title'])
                ->icon('heroicon-o-arrow-top-right-on-square')
                ->button()
                ->url((string) $row['next_step']['url'])
                ->openUrlInNewTab()
                ->extraAttributes(['rel' => 'noopener noreferrer']),
        ];
    }

    public static function getNavigationLabel(): string
    {
        return __('Local Visibility');
    }

    public function getTitle(): string
    {
        return __('Local Visibility');
    }

    public function getSubheading(): string|Htmlable|null
    {
        return $this->subheadingWithHelp(self::vnextEnabled()
            ? __('See how customers find each location in sampled local Google searches and where visibility may need attention.')
            : __('Where your locations appear in sampled local Google searches near your business area.'));
    }

    /**
     * Step 31B — the canonical page is the all-location portfolio. Turning
     * services.greplio.local_visibility.vnext_enabled off restores the previous
     * dense report as the rollback path.
     */
    public static function vnextEnabled(): bool
    {
        return (bool) config('services.greplio.local_visibility.vnext_enabled', true);
    }

    /**
     * @return array<string, mixed>
     */
    public function portfolio(): array
    {
        $tenant = Filament::getTenant();
        $user = auth()->user();

        if ($tenant === null || $user === null) {
            return ['rows' => [], 'summary' => ['locations_total' => 0, 'with_enough_data' => 0, 'gathering_data' => 0, 'needing_refresh' => 0], 'cadence_days' => 7, 'competitor_window_days' => 0];
        }

        return app(LocalVisibilityPortfolioService::class)->portfolio($tenant, $user);
    }

    public function selectLocation(int $locationId): void
    {
        $this->selectedLocationId = $locationId;
    }

    public function closeLocation(): void
    {
        $this->selectedLocationId = null;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function selectedRow(): ?array
    {
        if ($this->selectedLocationId === null) {
            return null;
        }

        foreach ($this->portfolio()['rows'] as $row) {
            if ((int) $row['location_id'] === (int) $this->selectedLocationId) {
                return $row;
            }
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    public function summary(): array
    {
        $tenant = Filament::getTenant();

        if ($tenant === null || auth()->user() === null) {
            return [
                'measured' => false,
                'locations_measured' => 0,
                'locations_total' => 0,
                'tracked_searches' => 0,
                'found_searches' => 0,
                'average_observed_position' => null,
                'near_premises_tracked' => 0,
                'near_premises_found' => 0,
                'near_premises_avg_position' => null,
                'market_reference_tracked' => 0,
                'market_reference_found' => 0,
                'market_reference_avg_position' => null,
                'rows' => [],
                'competitors' => [],
                'tracked_terms_by_location' => [],
                'manager' => [
                    'decisions' => [],
                    'locations_with_sufficient_data' => 0,
                    'weekly_enabled' => false,
                    'empty' => true,
                ],
            ];
        }

        return app(LocalVisibilitySummaryService::class)->summary($tenant, auth()->user());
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
