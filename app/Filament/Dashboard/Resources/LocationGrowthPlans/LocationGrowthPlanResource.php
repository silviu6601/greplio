<?php

namespace App\Filament\Dashboard\Resources\LocationGrowthPlans;

use App\Constants\TenancyPermissionConstants;
use App\Filament\Dashboard\Resources\LocationGrowthPlans\Pages\CreateLocationGrowthPlan;
use App\Filament\Dashboard\Resources\LocationGrowthPlans\Pages\EditLocationGrowthPlan;
use App\Filament\Dashboard\Resources\LocationGrowthPlans\Pages\ListLocationGrowthPlans;
use App\Filament\Dashboard\Support\LocationScopedDashboardResource;
use App\Models\Location;
use App\Models\LocationGrowthPlan;
use App\Models\LocationSeoEventOpportunity;
use App\Models\LocationSeoSuggestion;
use App\Services\TenantPermissionService;
use BackedEnum;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\Textarea;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\HtmlString;

class LocationGrowthPlanResource extends Resource
{
    protected static ?string $model = LocationGrowthPlan::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedRocketLaunch;

    protected static ?int $navigationSort = 22;

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make(__('Business facts / approved topics'))
                ->description(__('Tell Greplio what this location is really allowed to promote. Greplio uses these approved facts so it does not invent services, products, offers, or events.'))
                ->schema([
                    Select::make('location_id')
                        ->label(__('Location'))
                        ->options(fn (): array => LocationScopedDashboardResource::locationOptions())
                        ->default(fn (): ?int => request()->integer('location_id') ?: null)
                        ->required()
                        ->live(onBlur: true)
                        ->columnSpanFull(),
                    TagsInput::make('planned_services')
                        ->label(__('Approved services'))
                        ->placeholder(__('Private events, rooftop dining, birthday reservations'))
                        ->helperText(__('Real services the business offers.')),
                    TagsInput::make('planned_products')
                        ->label(__('Approved products'))
                        ->placeholder(__('Cocktails, brunch menu, craft beer, tasting menu'))
                        ->helperText(__('Real products the business sells.')),
                    TagsInput::make('planned_offers')
                        ->label(__('Approved offers'))
                        ->placeholder(__('Weekday lunch special, birthday package'))
                        ->helperText(__('Real approved promotions.')),
                    TagsInput::make('planned_events')
                        ->label(__('Approved events'))
                        ->placeholder(__('Live music Fridays, trivia night, DJ nights'))
                        ->helperText(__('Real approved recurring activities.')),
                    Textarea::make('notes')->label(__('Notes'))->maxLength(2000)->columnSpanFull(),
                    DatePicker::make('active_from')->label(__('Active from')),
                    DatePicker::make('active_until')->label(__('Active until')),
                ]),
            Section::make(__('Starter ideas'))
                ->description(__('Suggestions from existing Greplio data. Review before adding. Only add items that are real and approved.'))
                ->schema([
                    Placeholder::make('starter_ideas_content')
                        ->label('')
                        ->content(fn (?LocationGrowthPlan $record): HtmlString => new HtmlString(self::starterIdeasHtml($record)))
                        ->columnSpanFull(),
                ])
                ->collapsed(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('location.name')->label(__('Location'))->searchable()->sortable(),
                TextColumn::make('services_count')
                    ->label(__('Services'))
                    ->state(fn (LocationGrowthPlan $record): int => count($record->planned_services ?? []))
                    ->sortable(query: fn (Builder $query, string $direction): Builder => $query->orderByRaw('json_length(planned_services) '.$direction)),
                TextColumn::make('products_count')
                    ->label(__('Products'))
                    ->state(fn (LocationGrowthPlan $record): int => count($record->planned_products ?? []))
                    ->sortable(query: fn (Builder $query, string $direction): Builder => $query->orderByRaw('json_length(planned_products) '.$direction)),
                TextColumn::make('offers_count')
                    ->label(__('Offers'))
                    ->state(fn (LocationGrowthPlan $record): int => count($record->planned_offers ?? []))
                    ->sortable(query: fn (Builder $query, string $direction): Builder => $query->orderByRaw('json_length(planned_offers) '.$direction)),
                TextColumn::make('events_count')
                    ->label(__('Events'))
                    ->state(fn (LocationGrowthPlan $record): int => count($record->planned_events ?? []))
                    ->sortable(query: fn (Builder $query, string $direction): Builder => $query->orderByRaw('json_length(planned_events) '.$direction)),
                TextColumn::make('plan_status')
                    ->label(__('Status'))
                    ->badge()
                    ->state(fn (LocationGrowthPlan $record): string => self::planStatus($record))
                    ->color(fn (string $state): string => match ($state) {
                        'empty' => 'gray',
                        'needs_details' => 'warning',
                        'ready' => 'success',
                        'expired' => 'danger',
                        default => 'gray',
                    })
                    ->formatStateUsing(fn (string $state): string => match ($state) {
                        'empty' => __('Empty'),
                        'needs_details' => __('Needs details'),
                        'ready' => __('Ready'),
                        'expired' => __('Expired'),
                        default => $state,
                    }),
                TextColumn::make('active_from')->label(__('Active from'))->date()->sortable()->toggleable(),
                TextColumn::make('active_until')->label(__('Active until'))->date()->sortable()->toggleable(),
            ])
            ->defaultSort('updated_at', 'desc')
            ->recordActions([
                EditAction::make(),
                DeleteAction::make()
                    ->visible(fn (LocationGrowthPlan $record): bool => static::canDelete($record)),
            ])
            ->bulkActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make()
                        ->modalHeading(__('Delete selected records?')),
                ]),
            ])
            ->emptyStateHeading(__('No growth plan yet'))
            ->emptyStateDescription(__('Create a growth plan to give Greplio approved guardrails for service, product, offer, and event suggestions.'));
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->with('location')
            ->tap(fn (Builder $query): Builder => LocationScopedDashboardResource::scope($query));
    }

    public static function mutateFormDataBeforeCreate(array $data): array
    {
        $data['tenant_id'] = Filament::getTenant()->id;

        return $data;
    }

    public static function getPages(): array
    {
        return [
            'index' => ListLocationGrowthPlans::route('/'),
            'create' => CreateLocationGrowthPlan::route('/create'),
            'edit' => EditLocationGrowthPlan::route('/{record}/edit'),
        ];
    }

    public static function shouldRegisterNavigation(): bool
    {
        return false;
    }

    public static function canAccess(): bool
    {
        return Filament::getTenant() !== null
            && auth()->user() !== null
            && app(TenantPermissionService::class)->tenantUserHasPermissionTo(Filament::getTenant(), auth()->user(), TenancyPermissionConstants::PERMISSION_VIEW_LOCATIONS);
    }

    public static function canDelete(Model $record): bool
    {
        return $record->tenant_id === Filament::getTenant()?->id && self::canManageGrowthPlans();
    }

    public static function canDeleteAny(): bool
    {
        return self::canManageGrowthPlans();
    }

    private static function canManageGrowthPlans(): bool
    {
        return Filament::getTenant() !== null
            && auth()->user() !== null
            && app(TenantPermissionService::class)->tenantUserHasPermissionTo(Filament::getTenant(), auth()->user(), TenancyPermissionConstants::PERMISSION_MANAGE_REVIEWS);
    }

    public static function getNavigationGroup(): ?string
    {
        return __('Growth Assets');
    }

    public static function getNavigationLabel(): string
    {
        return __('Business Facts');
    }

    public static function getModelLabel(): string
    {
        return __('Business Facts');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Business Facts');
    }

    // ── Status helper ───────────────────────────────────────

    public static function planStatus(LocationGrowthPlan $plan): string
    {
        if ($plan->active_until !== null && $plan->active_until->isPast()) {
            return 'expired';
        }

        $services = count($plan->planned_services ?? []);
        $products = count($plan->planned_products ?? []);
        $offers = count($plan->planned_offers ?? []);
        $events = count($plan->planned_events ?? []);

        $filledCategories = 0;
        if ($services > 0) {
            $filledCategories++;
        }
        if ($products > 0) {
            $filledCategories++;
        }
        if ($offers > 0) {
            $filledCategories++;
        }
        if ($events > 0) {
            $filledCategories++;
        }

        if ($filledCategories === 0) {
            return 'empty';
        }

        if ($filledCategories >= 2) {
            return 'ready';
        }

        return 'needs_details';
    }

    // ── Starter ideas ───────────────────────────────────────

    private static function starterIdeasHtml(?LocationGrowthPlan $record): string
    {
        $tenantId = Filament::getTenant()?->id;
        $locationId = $record?->location_id;

        if (! $tenantId || ! $locationId) {
            $locationId = old('location_id') ?? request()->input('location_id');
        }

        if (! $tenantId || ! $locationId) {
            return '<p class="text-sm text-gray-500 dark:text-gray-400">'.__('Select a location first to see starter ideas from existing Greplio data.').'</p>';
        }

        $location = Location::query()->find($locationId);
        if (! $location) {
            return '<p class="text-sm text-gray-500 dark:text-gray-400">'.__('No starter ideas available yet. Add approved services, products, offers, or events manually.').'</p>';
        }

        $lines = [];

        // Business category hint
        if (filled($location->primary_category)) {
            $lines[] = '<p class="text-xs text-gray-500 dark:text-gray-400">'.__('Business category').': <span class="font-medium text-gray-700 dark:text-gray-300">'.e($location->primary_category).'</span></p>';
        }

        // Recent SEO suggestion topics
        $suggestionTitles = LocationSeoSuggestion::query()
            ->where('tenant_id', $tenantId)
            ->where('location_id', $locationId)
            ->whereNotNull('title')
            ->latest('generated_at')
            ->limit(5)
            ->pluck('title')
            ->toArray();

        if ($suggestionTitles !== []) {
            $lines[] = '<p class="mt-1 text-xs font-medium text-gray-700 dark:text-gray-300">'.__('Recent SEO suggestion topics').'</p>';
            $items = array_map(fn (string $t): string => '<span class="inline-flex items-center rounded-md bg-gray-100 px-2 py-0.5 text-xs text-gray-600 dark:bg-white/10 dark:text-gray-400">'.e(str($t)->limit(50, '…')->toString()).'</span>', $suggestionTitles);
            $lines[] = '<div class="mt-1 flex flex-wrap gap-1">'.implode('', $items).'</div>';
        }

        // Recent event opportunities
        $eventTitles = LocationSeoEventOpportunity::query()
            ->where('tenant_id', $tenantId)
            ->where('location_id', $locationId)
            ->where('is_duplicate_canonical', true)
            ->whereNotIn('owner_action_v2', ['skip', 'historical'])
            ->latest('discovered_at')
            ->limit(3)
            ->pluck('title')
            ->toArray();

        if ($eventTitles !== []) {
            $lines[] = '<p class="mt-2 text-xs font-medium text-gray-700 dark:text-gray-300">'.__('Recent event opportunities').'</p>';
            $items = array_map(fn (string $t): string => '<span class="inline-flex items-center rounded-md bg-amber-50 px-2 py-0.5 text-xs text-amber-700 dark:bg-amber-500/10 dark:text-amber-400">'.e(str($t)->limit(50, '…')->toString()).'</span>', $eventTitles);
            $lines[] = '<div class="mt-1 flex flex-wrap gap-1">'.implode('', $items).'</div>';
        }

        if ($lines === []) {
            return '<p class="text-sm text-gray-500 dark:text-gray-400">'.__('No starter ideas available yet. Add approved services, products, offers, or events manually.').'</p>';
        }

        $lines[] = '<p class="mt-2 text-xs text-gray-400 dark:text-gray-500">'.__('Review before adding — not automatically approved.').'</p>';

        return implode("\n", $lines);
    }
}
